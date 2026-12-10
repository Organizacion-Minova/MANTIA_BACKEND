<?php

namespace App\Services;

use App\Models\Recordatorio;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;

/**
 * Recordatorios que programa MANTIA IA ("recuérdame medir gases a las 3 pm").
 *
 * La IA solo RECUERDA: no ejecuta la acción. Cuando llega la hora, el comando
 * recordatorios:enviar (cada minuto) le manda una alerta normal al dueño, que lleva a la pantalla del tipo.
 */
class Recordatorios
{
    /** Tipos permitidos y la pantalla a la que lleva cada uno. */
    public const TIPOS = [
        'medicion_gas' => '/gases',
        'registro_usuario' => '/admin/usuarios',
        'inspeccion' => '/inspections/equipment',
        'general' => '/alerts',
    ];

    public static function zona(): string
    {
        return (string) config('mantia.zona_horaria', 'America/Bogota');
    }

    /**
     * Crea un recordatorio. La hora se interpreta en hora de Colombia si no trae zona.
     * Lanza ValidationException con mensajes en español si algo no es válido.
     */
    public static function crear(User $usuario, array $datos): Recordatorio
    {
        $titulo = trim(strip_tags((string) ($datos['titulo'] ?? '')));
        $tipo = (string) ($datos['tipo'] ?? 'general');
        $descripcion = isset($datos['descripcion']) ? trim(strip_tags((string) $datos['descripcion'])) : null;

        if ($titulo === '') {
            self::fallar('titulo', 'Escribe qué quieres que te recuerde.');
        }
        if (mb_strlen($titulo) > 120) {
            self::fallar('titulo', 'El recordatorio es muy largo: usa máximo 120 caracteres.');
        }
        if (! array_key_exists($tipo, self::TIPOS)) {
            $tipo = 'general';
        }

        $hora = self::interpretarHora($datos['programado_para'] ?? null);
        $maxDias = (int) config('mantia.recordatorios.max_dias', 30);

        if ($hora->lte(now())) {
            self::fallar('programado_para', 'Esa hora ya pasó. Dime una hora que todavía no haya llegado.');
        }
        if ($hora->gt(now()->addDays($maxDias))) {
            self::fallar('programado_para', "Solo puedo programar recordatorios para los próximos {$maxDias} días.");
        }

        $max = (int) config('mantia.recordatorios.max_pendientes', 20);
        $pendientes = Recordatorio::where('user_id', $usuario->id)->where('estado', 'pendiente')->count();
        if ($pendientes >= $max) {
            self::fallar('programado_para', "Ya tienes {$max} recordatorios pendientes. Cancela alguno en Alertas para crear otro.");
        }

        return Recordatorio::create([
            'user_id' => $usuario->id,
            'titulo' => $titulo,
            'descripcion' => $descripcion ?: null,
            'tipo' => $tipo,
            'enlace' => self::TIPOS[$tipo],
            'programado_para' => $hora->copy()->setTimezone(config('app.timezone')),
            'estado' => 'pendiente',
        ]);
    }

    public static function interpretarHora(mixed $valor): Carbon
    {
        if (! is_string($valor) || trim($valor) === '') {
            self::fallar('programado_para', 'Dime a qué hora quieres el recordatorio.');
        }

        try {
            // Si el texto trae zona (Z, -05:00) se respeta; si no, es hora de Colombia
            return Carbon::parse(trim($valor), self::zona());
        } catch (\Throwable) {
            self::fallar('programado_para', 'No entendí la hora del recordatorio. Prueba con algo como "hoy a las 3 pm".');
        }
    }

    /** "hoy a las 3:00 p. m.", "mañana a las 8:00 a. m." o "el viernes 12 de diciembre a las 10:30 a. m." */
    public static function textoHora(Carbon $fecha): string
    {
        $local = $fecha->copy()->setTimezone(self::zona());
        $hoy = now(self::zona())->startOfDay();

        $dia = match (true) {
            $local->isSameDay($hoy) => 'hoy',
            $local->isSameDay($hoy->copy()->addDay()) => 'mañana',
            default => 'el ' . $local->locale('es')->isoFormat('dddd D [de] MMMM'),
        };

        $hora = (int) $local->format('g') . ':' . $local->format('i') . ($local->hour < 12 ? ' a. m.' : ' p. m.');

        return "{$dia} a las {$hora}";
    }

    /**
     * Envía los recordatorios que ya llegaron a su hora. Con $usuario solo los de esa persona
     * (se usa al pedir la lista, para que el aviso salga apenas el temporizador llega a cero).
     * Devuelve cuántos se enviaron.
     */
    public static function enviarVencidos(?User $usuario = null): int
    {
        $consulta = Recordatorio::with('usuario')
            ->where('estado', 'pendiente')
            ->where('programado_para', '<=', now())
            ->orderBy('programado_para');

        if ($usuario) {
            $consulta->where('user_id', $usuario->id);
        }

        $enviados = 0;

        foreach ($consulta->limit(500)->get() as $recordatorio) {
            // Cambio atómico: aunque el comando y la pantalla lo pidan a la vez, se envía una sola vez
            $tomado = Recordatorio::whereKey($recordatorio->id)
                ->where('estado', 'pendiente')
                ->toBase()
                ->update(['estado' => 'enviado', 'updated_at' => now()]);

            if (! $tomado || ! $recordatorio->usuario) {
                continue;
            }

            AlertaService::usuario(
                $recordatorio->usuario,
                'recordatorio',
                'Recordatorio: ' . $recordatorio->titulo,
                'info',
                $recordatorio->enlace ?: self::TIPOS['general'],
            );

            Auditoria::registrar(
                'recordatorio_enviado',
                'Recordatorios',
                "Se envió el recordatorio «{$recordatorio->titulo}» a " . trim($recordatorio->usuario->name . ' ' . $recordatorio->usuario->last_name),
            );

            $enviados++;
        }

        return $enviados;
    }

    /** Datos que ve el frontend (lista "Programados"). */
    public static function aArreglo(Recordatorio $r): array
    {
        return [
            'id' => $r->id,
            'titulo' => $r->titulo,
            'descripcion' => $r->descripcion,
            'tipo' => $r->tipo,
            'enlace' => $r->enlace,
            'programado_para' => $r->programado_para?->toISOString(),
            'hora_texto' => $r->programado_para ? self::textoHora($r->programado_para) : null,
            'segundos_restantes' => $r->programado_para ? max(0, now()->diffInSeconds($r->programado_para, false)) : 0,
            'estado' => $r->estado,
        ];
    }

    private static function fallar(string $campo, string $mensaje): never
    {
        throw ValidationException::withMessages([$campo => $mensaje]);
    }
}
