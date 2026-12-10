<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Control de concurrencia optimista con prioridad por rol.
 *
 * El frontend envía en "version_cargada" el updated_at que tenía el registro al abrirlo.
 * Si al guardar el registro ya lo modificó otra persona después de esa marca:
 *  - quien guarda tiene igual o mayor prioridad que el último que lo modificó → se guarda;
 *  - tiene menor prioridad y la otra modificación es de hace menos de 2 minutos → 409, no se guarda;
 *  - la otra modificación tiene más de 2 minutos → se guarda normalmente.
 *
 * La prioridad de roles está en config/mantia.php (prioridad_roles).
 * Se aplica con el middleware "prioridad.edicion" (VerificarPrioridadEdicion) en las rutas de actualización.
 */
class PrioridadEdicion
{
    /** Registros que usan este control, por el nombre corto que va en la ruta. */
    public const MODELOS = [
        'formato-equipo' => \App\Models\InspectionFormatEquipment::class,
        'formato-maquina' => \App\Models\InspectionFormatMachine::class,
    ];

    /** Número de prioridad del usuario: más alto = más prioridad. Cuenta su rol activo más alto. */
    public static function nivel(?User $usuario): int
    {
        if (! $usuario) {
            return 0;
        }

        $roles = $usuario->roles()->where('is_active', true)->pluck('name');

        return (int) $roles->map(fn ($rol) => self::nivelDeRol($rol))->max();
    }

    public static function nivelDeRol(string $rol): int
    {
        $lista = array_values(config('mantia.prioridad_roles', []));
        $posicion = array_search($rol, $lista, true);

        if ($posicion === false) {
            $posicion = array_search(config('mantia.prioridad_rol_no_listado', 'Técnico'), $lista, true);
        }

        // El primero de la lista tiene el número más alto
        return $posicion === false ? 1 : count($lista) - $posicion;
    }

    /** Rol con más prioridad del usuario (el que se muestra en el mensaje). */
    public static function rolPrincipal(?User $usuario): string
    {
        if (! $usuario) {
            return 'otro usuario';
        }

        return $usuario->roles()->where('is_active', true)->pluck('name')
            ->sortByDesc(fn ($rol) => self::nivelDeRol($rol))
            ->first() ?? 'otro usuario';
    }

    /**
     * Devuelve el mensaje de conflicto si el cambio NO se debe aplicar, o null si se puede guardar.
     */
    public static function conflicto(Model $registro, ?string $versionCargada, User $usuario): ?string
    {
        if ($versionCargada === null || $versionCargada === '') {
            return null;
        }

        $actual = $registro->getRawOriginal('updated_at');
        if (! $actual) {
            return null;
        }

        $modificado = Carbon::parse($actual);
        $cargada = Carbon::parse($versionCargada);

        // Se compara al segundo: la base de datos guarda la hora sin milisegundos
        if ($modificado->copy()->startOfSecond()->lte($cargada->copy()->startOfSecond())) {
            return null;
        }

        $ultimoId = $registro->getRawOriginal('updated_by');
        if (! $ultimoId || (int) $ultimoId === (int) $usuario->id) {
            return null;
        }

        $ultimo = User::find($ultimoId);
        if (self::nivel($usuario) >= self::nivel($ultimo)) {
            return null;
        }

        $minutos = (int) config('mantia.minutos_edicion_simultanea', 2);
        if ($modificado->lt(now()->subMinutes($minutos))) {
            return null; // ya no es "al mismo tiempo"
        }

        $rol = self::rolPrincipal($ultimo);

        return "Este registro fue modificado al mismo tiempo por un usuario con mayor prioridad ({$rol}). Recarga para ver la versión actual.";
    }

    /** Deja constancia de quién y cuándo modificó el registro (sin pasar por el historial de cambios). */
    public static function marcar(Model $registro, User $usuario): void
    {
        DB::table($registro->getTable())
            ->where($registro->getKeyName(), $registro->getKey())
            ->update(['updated_at' => now(), 'updated_by' => $usuario->id]);
    }
}
