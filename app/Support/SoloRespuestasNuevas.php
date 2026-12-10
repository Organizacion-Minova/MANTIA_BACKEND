<?php

namespace App\Support;

use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

/**
 * Roles que solo pueden "ver y crear" registros (Operario de mantenimiento: tiene inspection.create
 * pero no inspection.update). Pueden llenar las respuestas que faltan (por ejemplo el día de hoy en
 * un preoperacional semanal), pero no cambiar ni borrar las que ya están guardadas.
 */
class SoloRespuestasNuevas
{
    public const MENSAJE = 'Tu rol puede agregar respuestas nuevas, pero no cambiar ni borrar las que ya están guardadas. Pide a Mantenimiento o al Jefe de mina que las corrija.';

    /**
     * @param  Collection  $guardadas  respuestas ya guardadas (question_id, day?, value, observation?)
     * @param  array  $nuevas  respuestas enviadas, indexadas por "pregunta-día"
     */
    public static function exigir(Collection $guardadas, array $nuevas): void
    {
        if (auth()->user()?->can('inspection.update')) {
            return;
        }

        foreach ($guardadas as $r) {
            $valor = $r->value ?? null;
            $obs = self::texto($r->observation ?? null);
            if ($valor === null && $obs === null) {
                continue;
            }

            $nueva = $nuevas[$r->question_id . '-' . ((int) ($r->day ?? 0))] ?? null;
            if ($nueva === null
                || ($nueva['value'] ?? null) !== $valor
                || self::texto($nueva['observation'] ?? null) !== $obs) {
                throw ValidationException::withMessages(['answers' => [self::MENSAJE]]);
            }
        }
    }

    private static function texto(?string $valor): ?string
    {
        $valor = $valor === null ? null : trim($valor);

        return $valor === '' ? null : $valor;
    }
}
