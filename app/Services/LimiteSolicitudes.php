<?php

namespace App\Services;

use App\Models\User;
use App\Support\Roles;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Límites de las solicitudes de creación de cuenta (config/mantia.php → solicitudes):
 *
 *  - Máximo N solicitudes pendientes (10). Si llega una más, se elimina la pendiente más antigua.
 *  - Máximo M solicitudes por día (100, hora de Colombia). La siguiente se rechaza con 429 y se avisa
 *    a los Superadministradores. El contador vive en caché con la clave del día y lo puede
 *    reiniciar un Superadministrador desde el panel ("Reactivar registros").
 */
class LimiteSolicitudes
{
    public static function maxPendientes(): int
    {
        return max(1, (int) config('mantia.solicitudes.max_pendientes', 10));
    }

    public static function maxDiarias(): int
    {
        return max(1, (int) config('mantia.solicitudes.max_diarias', 100));
    }

    public static function claveDelDia(): string
    {
        return 'solicitudes:hoy:' . now(config('mantia.zona_horaria', 'America/Bogota'))->toDateString();
    }

    public static function conteoHoy(): int
    {
        return min((int) Cache::get(self::claveDelDia(), 0), self::maxDiarias());
    }

    public static function bloqueado(): bool
    {
        return (int) Cache::get(self::claveDelDia(), 0) >= self::maxDiarias();
    }

    public static function resumen(): array
    {
        return [
            'hoy' => self::conteoHoy(),
            'maximo' => self::maxDiarias(),
            'bloqueado' => self::bloqueado(),
        ];
    }

    /**
     * Cuenta una solicitud nueva. Devuelve false si ya se llegó al tope del día (no se debe guardar).
     * increment() es atómico: dos registros al mismo tiempo no pueden pasar ambos del tope.
     */
    public static function contar(): bool
    {
        $clave = self::claveDelDia();
        $maximo = self::maxDiarias();

        Cache::add($clave, 0, now()->addDays(2));
        $numero = (int) Cache::increment($clave);

        if ($numero > $maximo) {
            Cache::put($clave, $maximo, now()->addDays(2));

            return false;
        }

        if ($numero === $maximo) {
            $mensaje = "Se bloquearon los registros: {$maximo} solicitudes hoy.";
            AlertaService::porRol(Roles::SUPERADMIN, 'usuario', $mensaje, 'danger', '/admin/solicitudes');
            Auditoria::registrar('solicitudes_bloqueadas', 'Solicitudes de cuenta', $mensaje);
        }

        return true;
    }

    /**
     * Guarda la solicitud dejando como máximo N pendientes. Todo pasa dentro de una transacción
     * con bloqueo: dos registros simultáneos no pueden dejar N + 1 solicitudes.
     */
    public static function guardar(callable $crear): User
    {
        return DB::transaction(function () use ($crear) {
            // En PostgreSQL un candado de la transacción ordena los registros que llegan a la vez
            if (DB::getDriverName() === 'pgsql') {
                DB::statement('select pg_advisory_xact_lock(?)', [771001]);
            }

            $pendientes = User::where('status', 'pending')
                ->orderBy('created_at')
                ->orderBy('id')
                ->lockForUpdate()
                ->get(['id', 'name', 'last_name', 'email', 'created_at']);

            $sobran = $pendientes->count() - self::maxPendientes() + 1;

            foreach ($pendientes->take(max(0, $sobran)) as $viejo) {
                $nombre = trim("{$viejo->name} {$viejo->last_name}");
                $correo = $viejo->email;

                User::find($viejo->id)?->delete();

                Auditoria::registrar(
                    'solicitud_eliminada_limite',
                    'Solicitudes de cuenta',
                    'Solicitud eliminada automáticamente por límite (' . self::maxPendientes() . "): {$nombre} ({$correo})",
                    antes: ['nombre' => $nombre, 'correo' => $correo],
                );
            }

            return $crear();
        });
    }

    public static function reactivar(User $admin): void
    {
        $antes = (int) Cache::get(self::claveDelDia(), 0);
        Cache::forget(self::claveDelDia());

        Auditoria::registrar(
            'solicitudes_reactivadas',
            'Solicitudes de cuenta',
            "Reactivó los registros de cuentas (el contador de hoy estaba en {$antes})",
            antes: ['solicitudes_hoy' => $antes],
            despues: ['solicitudes_hoy' => 0],
            actor: $admin,
        );
    }
}
