<?php

namespace App\Services;

use App\Models\User;
use App\Support\Roles;

/**
 * Alertas de cuentas, solicitudes y roles. Llegan a los administradores.
 *
 * Si la acción la hizo un Superadministrador, o es sobre su cuenta, solo llega a los
 * Superadministradores: el Jefe de mina tampoco la ve en el historial de cambios.
 */
class AlertaUsuarios
{
    public static function solicitud(User $nuevo): void
    {
        AlertaService::porRol(
            Roles::ADMINISTRADORES,
            'usuario',
            'Nueva solicitud de cuenta: ' . self::nombre($nuevo),
            'warning',
            '/admin'
        );
    }

    public static function administradores(string $mensaje, string $nivel = 'info', ?User $afectado = null): void
    {
        $actor = auth()->user();
        $reservada = Roles::esSuperadmin($actor) || ($afectado && $afectado->hasRole(Roles::SUPERADMIN));

        AlertaService::porRol($reservada ? Roles::SUPERADMIN : Roles::ADMINISTRADORES, 'usuario', $mensaje, $nivel, '/admin');
    }

    public static function rolCambiado(User $usuario, string $antes, string $rol): void
    {
        // El rol ya cambió: se revisa también el anterior
        $eraSuper = str_contains($antes, Roles::SUPERADMIN);
        $mensaje = 'Cambió el rol de ' . self::nombre($usuario) . ": {$antes} → {$rol}";

        $eraSuper
            ? AlertaService::porRol(Roles::SUPERADMIN, 'usuario', $mensaje, 'info', '/admin')
            : self::administradores($mensaje, 'info', $usuario);

        AlertaService::usuario($usuario, 'usuario', "Tu rol ahora es {$rol}", 'info', '/dashboard');
    }

    public static function nombre(User $usuario): string
    {
        return trim("{$usuario->name} {$usuario->last_name}");
    }
}
