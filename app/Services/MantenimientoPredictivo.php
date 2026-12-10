<?php

namespace App\Services;

use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Mantenimiento predictivo: calcula qué máquinas y equipos tienen más riesgo de fallar
 * con los datos que ya guarda MANTIA (inspecciones, preoperacionales, uso diario y observaciones).
 *
 * Es un puntaje de 0 a 100 con sus razones, NO una certeza: la IA lo usa para explicar
 * y recomendar (herramienta mantenimiento_predictivo).
 *
 * Señales (cada una suma puntos):
 *  - Estado actual: en mantenimiento.
 *  - Días sin inspección o preoperacional (o nunca inspeccionado).
 *  - Respuestas "NO" / "NC" (no cumple) en las últimas inspecciones.
 *  - Uso intenso en los últimos 30 días (días trabajados y horas).
 *  - Observaciones recientes que hablan de fallas (fuga, ruido, vibración...).
 */
class MantenimientoPredictivo
{
    /** Palabras en observaciones que suelen anticipar una falla. */
    public const PALABRAS_DE_FALLA = [
        'falla', 'falló', 'daño', 'dañad', 'fuga', 'ruido', 'vibra', 'recalient', 'temperatura',
        'humo', 'desgast', 'roto', 'rota', 'fisura', 'grieta', 'oxid', 'corros', 'golpe', 'suelt',
        'no enciende', 'no arranca', 'pierde', 'goteo', 'chispa', 'olor',
    ];

    private const RESPUESTAS_MALAS = ['NO', 'NC'];

    /** Riesgo de máquinas y equipos, de mayor a menor. */
    public static function calcular(bool $maquinas = true, bool $equipos = true, int $limite = 50): array
    {
        $hoy = now(config('mantia.zona_horaria', 'America/Bogota'))->startOfDay();
        $lista = collect();

        if ($maquinas) {
            $lista = $lista->concat(self::maquinas($hoy));
        }
        if ($equipos) {
            $lista = $lista->concat(self::equipos($hoy));
        }

        return $lista->sortByDesc('riesgo')->take($limite)->values()->all();
    }

    public static function nivel(int $riesgo): string
    {
        return $riesgo >= 60 ? 'alto' : ($riesgo >= 30 ? 'medio' : 'bajo');
    }

    private static function maquinas(Carbon $hoy): Collection
    {
        $maquinas = DB::table('machine as m')
            ->leftJoin('location as l', 'l.id', '=', 'm.location_id')
            ->where('m.status', '!=', 'Inactivo')
            ->get(['m.id', 'm.code', 'm.name', 'm.status', 'l.name as ubicacion']);

        $ultimaInspeccion = DB::table('inspection_machine')->select('machine_id', DB::raw('max(inspection_date) as fecha'))
            ->groupBy('machine_id')->pluck('fecha', 'machine_id');
        $ultimoPreoperacional = DB::table('preoperational_machine')->select('machine_id', DB::raw('max(week_end) as fecha'))
            ->groupBy('machine_id')->pluck('fecha', 'machine_id');

        $desde = $hoy->copy()->subDays(30)->toDateString();
        $usos = DB::table('daily_use')->where('date', '>=', $desde)
            ->get(['machine_id', 'operating_status', 'operation_start', 'operation_end', 'observations'])
            ->groupBy('machine_id');

        return $maquinas->map(function ($m) use ($hoy, $ultimaInspeccion, $ultimoPreoperacional, $usos) {
            $razones = [];
            $puntos = 0;

            if ($m->status === 'Mantenimiento') {
                $puntos += 25;
                $razones[] = 'Está en mantenimiento.';
            }

            $fechas = array_filter([$ultimaInspeccion[$m->id] ?? null, $ultimoPreoperacional[$m->id] ?? null]);
            [$p, $r] = self::puntosPorDias($fechas ? max($fechas) : null, $hoy);
            $puntos += $p;
            $razones[] = $r;

            // Respuestas "NO" en las 3 últimas inspecciones y preoperacionales
            $malas = self::respuestasMalas('inspection_machine', 'inspection_answer_machine', 'machine_id', $m->id, 'inspection_date')
                + self::respuestasMalas('preoperational_machine', 'preoperational_answer_machine', 'machine_id', $m->id, 'week_end');
            if ($malas > 0) {
                $puntos += min(30, $malas * 8);
                $razones[] = "{$malas} respuesta(s) \"NO\" en sus últimas revisiones.";
            }

            // Uso de los últimos 30 días
            $registros = $usos->get($m->id, collect());
            $diasTrabajados = $registros->filter(fn ($u) => Str::lower((string) $u->operating_status) === 'si')->count();
            $horas = $registros->sum(fn ($u) => self::horas($u->operation_start, $u->operation_end));
            if ($diasTrabajados >= 20 || $horas >= 160) {
                $puntos += 15;
                $razones[] = "Uso intenso: {$diasTrabajados} días y " . round($horas) . ' horas en los últimos 30 días.';
            } elseif ($diasTrabajados >= 10 || $horas >= 80) {
                $puntos += 8;
                $razones[] = "Uso medio: {$diasTrabajados} días y " . round($horas) . ' horas en los últimos 30 días.';
            }

            $observaciones = $registros->pluck('observations')
                ->concat(self::observacionesRecientes('inspection_machine', 'machine_id', $m->id, 'inspection_date'));
            $palabra = self::palabraDeFalla($observaciones);
            if ($palabra) {
                $puntos += 15;
                $razones[] = "Las observaciones recientes mencionan \"{$palabra}\".";
            }

            return self::resultado('Máquina', $m, $puntos, $razones, "/machines/cardMachine/{$m->id}");
        });
    }

    private static function equipos(Carbon $hoy): Collection
    {
        $equipos = DB::table('equipment as e')
            ->leftJoin('location as l', 'l.id', '=', 'e.location_id')
            ->where('e.status', '!=', 'Inactivo')
            ->get(['e.id', 'e.code', 'e.name', 'e.status', 'l.name as ubicacion']);

        $ultima = DB::table('inspection_equipment as i')
            ->join('inspection_format_equipment as f', 'f.id', '=', 'i.format_id')
            ->select('f.equipment_id', DB::raw('max(i.week_end) as fecha'))
            ->groupBy('f.equipment_id')->pluck('fecha', 'equipment_id');

        return $equipos->map(function ($e) use ($hoy, $ultima) {
            $razones = [];
            $puntos = 0;

            if ($e->status === 'Mantenimiento') {
                $puntos += 25;
                $razones[] = 'Está en mantenimiento.';
            }

            [$p, $r] = self::puntosPorDias($ultima[$e->id] ?? null, $hoy);
            $puntos += $p;
            $razones[] = $r;

            $ultimas = DB::table('inspection_equipment as i')
                ->join('inspection_format_equipment as f', 'f.id', '=', 'i.format_id')
                ->where('f.equipment_id', $e->id)
                ->orderByDesc('i.week_end')->limit(3)->pluck('i.id');

            $malas = $ultimas->isEmpty() ? 0 : DB::table('inspection_answer_equipment')
                ->whereIn('inspection_id', $ultimas)->whereIn(DB::raw('upper(value)'), self::RESPUESTAS_MALAS)->count();
            if ($malas > 0) {
                $puntos += min(30, $malas * 8);
                $razones[] = "{$malas} respuesta(s) \"no cumple\" en sus últimas inspecciones.";
            }

            $observaciones = $ultimas->isEmpty() ? collect() : DB::table('inspection_answer_equipment')
                ->whereIn('inspection_id', $ultimas)->whereNotNull('observation')->pluck('observation')
                ->concat(DB::table('inspection_equipment')->whereIn('id', $ultimas)->pluck('general_observations'));
            $palabra = self::palabraDeFalla($observaciones);
            if ($palabra) {
                $puntos += 15;
                $razones[] = "Las observaciones recientes mencionan \"{$palabra}\".";
            }

            return self::resultado('Equipo', $e, $puntos, $razones, "/equipment/cardequipment/{$e->id}");
        });
    }

    /** @return array{0:int,1:string} */
    private static function puntosPorDias(?string $fecha, Carbon $hoy): array
    {
        if (! $fecha) {
            return [30, 'Nunca se ha inspeccionado.'];
        }

        $dias = (int) Carbon::parse($fecha)->startOfDay()->diffInDays($hoy, false);
        if ($dias > 30) {
            return [25, "Lleva {$dias} días sin inspección."];
        }
        if ($dias > 14) {
            return [10, "Lleva {$dias} días sin inspección."];
        }

        return [0, $dias <= 0 ? 'Se inspeccionó hoy.' : "Se inspeccionó hace {$dias} día(s)."];
    }

    private static function respuestasMalas(string $tabla, string $respuestas, string $columna, int $id, string $fecha): int
    {
        $ultimas = DB::table($tabla)->where($columna, $id)->orderByDesc($fecha)->limit(3)->pluck('id');

        return $ultimas->isEmpty() ? 0 : DB::table($respuestas)
            ->whereIn('inspection_id', $ultimas)
            ->whereIn(DB::raw('upper(value)'), self::RESPUESTAS_MALAS)
            ->count();
    }

    private static function observacionesRecientes(string $tabla, string $columna, int $id, string $fecha): Collection
    {
        $ultimas = DB::table($tabla)->where($columna, $id)->orderByDesc($fecha)->limit(3)->pluck('id');

        return DB::table($tabla)->whereIn('id', $ultimas)->pluck('general_observations')
            ->concat(DB::table('inspection_answer_machine')->whereIn('inspection_id', $ultimas)->whereNotNull('observation')->pluck('observation'));
    }

    private static function palabraDeFalla(Collection $textos): ?string
    {
        $todo = Str::lower(Str::ascii($textos->filter()->implode(' ')));
        foreach (self::PALABRAS_DE_FALLA as $palabra) {
            if (str_contains($todo, Str::lower(Str::ascii($palabra)))) {
                return $palabra;
            }
        }

        return null;
    }

    private static function horas(?string $inicio, ?string $fin): float
    {
        if (! $inicio || ! $fin || ! preg_match('/^\d{1,2}:\d{2}/', $inicio) || ! preg_match('/^\d{1,2}:\d{2}/', $fin)) {
            return 0;
        }
        [$hi, $mi] = array_map('intval', explode(':', $inicio));
        [$hf, $mf] = array_map('intval', explode(':', $fin));
        $minutos = ($hf * 60 + $mf) - ($hi * 60 + $mi);

        return $minutos > 0 ? $minutos / 60 : 0;
    }

    private static function resultado(string $tipo, object $activo, int $puntos, array $razones, string $enlace): array
    {
        $riesgo = min(100, $puntos);
        $nivel = self::nivel($riesgo);

        return [
            'tipo' => $tipo,
            'codigo' => $activo->code,
            'nombre' => $activo->name,
            'estado' => $activo->status,
            'ubicacion' => $activo->ubicacion,
            'riesgo' => $riesgo,
            'nivel' => $nivel,
            'razones' => array_values($razones),
            'recomendacion' => match ($nivel) {
                'alto' => 'Programar revisión esta semana y revisar las respuestas "NO" de su última inspección.',
                'medio' => 'Incluirla en la próxima ronda de inspecciones.',
                default => 'Seguir con el plan normal de inspecciones.',
            },
            'enlace' => $enlace,
        ];
    }
}
