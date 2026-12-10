<?php

namespace App\Services;

use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Quién está usando la página en este momento (círculo verde o rojo en Administración > Usuarios).
 *
 * Mientras la pestaña de MANTIA está visible, el frontend consulta /api/session cada minuto:
 * cada petición con sesión guarda users.last_seen_at (como mucho una vez cada 30 segundos).
 * Se considera "en línea" si se le vio en los últimos 2 minutos (config/mantia.php).
 * Se escribe con DB::table para no llenar el historial de cambios ni tocar updated_at.
 */
class Presencia
{
    public static function minutosEnLinea(): int
    {
        return max(1, (int) config('mantia.presencia.minutos_en_linea', 2));
    }

    public static function registrar(?User $usuario): void
    {
        if (! $usuario?->id) {
            return;
        }

        // Una escritura cada 30 s por usuario, aunque haga muchas peticiones
        if (! Cache::add("presencia:{$usuario->id}", true, 30)) {
            return;
        }

        DB::table('users')->where('id', $usuario->id)->update(['last_seen_at' => now()]);
    }

    /** Al cerrar sesión el círculo pasa a rojo en el acto. */
    public static function salir(?User $usuario): void
    {
        if (! $usuario?->id) {
            return;
        }

        Cache::forget("presencia:{$usuario->id}");
        DB::table('users')->where('id', $usuario->id)->update(['last_seen_at' => null]);
    }

    public static function enLinea(mixed $ultimaVez, bool $activo = true): bool
    {
        if (! $activo || ! $ultimaVez) {
            return false;
        }
        $fecha = $ultimaVez instanceof CarbonInterface ? $ultimaVez : \Illuminate\Support\Carbon::parse($ultimaVez);

        return $fecha->greaterThanOrEqualTo(now()->subMinutes(self::minutosEnLinea()));
    }
}
