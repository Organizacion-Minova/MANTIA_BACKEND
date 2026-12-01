<?php

namespace App\Services;

use App\Models\InspectionEquipment;
use App\Models\InspectionMachine;
use App\Models\PreoperationalMachine;
use Illuminate\Support\Collection;

/**
 * Alertas de inspecciones y preoperacionales.
 *
 * Las respuestas se guardan después del registro, por eso se llama desde los controladores
 * cuando ya está todo guardado. Al crear siempre avisa; al corregir (el preoperacional se
 * llena día por día) solo avisa si aparecen respuestas desfavorables nuevas.
 */
class AlertaInspeccion
{
    /** Respuestas que indican que algo no está bien: No, Malo y No cumple. */
    private const DESFAVORABLES = ['NO', 'M', 'NC'];

    /** Claves pregunta-día con respuesta desfavorable. */
    public static function desfavorables(Collection $respuestas): array
    {
        return $respuestas
            ->filter(fn ($r) => in_array($r->value, self::DESFAVORABLES, true))
            ->map(fn ($r) => $r->question_id . '-' . ($r->day ?? 0))
            ->values()
            ->all();
    }

    public static function maquina(InspectionMachine|PreoperationalMachine $registro, string $kind, bool $nuevo, array $antes = []): void
    {
        $nombre = $kind === 'preoperational' ? 'Preoperacional' : 'Inspección';
        $fecha = $kind === 'preoperational' ? "semana del {$registro->week_start}" : $registro->inspection_date;
        $maquina = $registro->machine?->name ?? "máquina #{$registro->machine_id}";

        self::avisar(
            "{$nombre} de {$maquina} ({$fecha})",
            "/machines/cardMachine/{$registro->machine_id}/{$kind}/records/{$registro->id}",
            self::desfavorables($registro->answers),
            $nuevo,
            $antes
        );
    }

    public static function equipo(InspectionEquipment $inspeccion, bool $nueva, array $antes = []): void
    {
        $equipo = $inspeccion->format?->equipment;

        self::avisar(
            'Inspección de ' . ($equipo?->name ?? 'equipo') . " (semana del {$inspeccion->week_start})",
            $equipo ? "/equipment/cardequipment/{$equipo->id}/inspection/records/{$inspeccion->id}" : '/inspections/equipment',
            self::desfavorables($inspeccion->answers),
            $nueva,
            $antes
        );
    }

    /** Crear o editar el diseño de un formato de inspección. */
    public static function formato(string $accion, string $de, string $enlace): void
    {
        AlertaService::porPermiso('inspection.view', 'inspeccion', "Se {$accion} el formato de inspección de {$de}", 'info', $enlace);
    }

    private static function avisar(string $etiqueta, string $enlace, array $ahora, bool $nuevo, array $antes): void
    {
        $recientes = count(array_diff($ahora, $antes));

        if (! $nuevo && $recientes === 0) {
            return;
        }

        if ($recientes > 0) {
            $total = count($ahora);
            $texto = $total === 1 ? '1 respuesta desfavorable' : "{$total} respuestas desfavorables";
            $mensaje = "{$etiqueta}: {$texto} por revisar";
        } else {
            $mensaje = "Se registró: {$etiqueta}";
        }

        AlertaService::porPermiso('inspection.view', 'inspeccion', $mensaje, $recientes > 0 ? 'warning' : 'info', $enlace);
    }
}
