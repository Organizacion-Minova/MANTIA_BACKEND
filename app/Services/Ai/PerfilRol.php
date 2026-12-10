<?php

namespace App\Services\Ai;

use App\Models\User;
use App\Support\Roles;

/**
 * Hace que MANTIA IA responda distinto según quién pregunta:
 *  - qué puede hacer el usuario en cada módulo (sale de sus permisos de Spatie),
 *  - en qué debe fijarse la IA para su rol y con qué tono responder.
 *
 * Los roles que no están en ENFOQUE (roles creados desde el panel) usan el enfoque
 * "por defecto" y sus permisos reales.
 */
class PerfilRol
{
    /** Módulos de permisos (RoleAndAdminSeeder) con un nombre que entiende cualquier persona. */
    public const MODULOS = [
        'machine' => 'Máquinas',
        'machine-category' => 'Categorías de máquinas',
        'equipment' => 'Equipos',
        'tool' => 'Herramientas',
        'category-tools' => 'Categorías de herramientas',
        'location' => 'Ubicaciones',
        'location-category' => 'Categorías de ubicación',
        'gas-measurements' => 'Mediciones de gases',
        'daily-use' => 'Uso diario',
        'inspection' => 'Inspecciones y preoperacionales',
    ];

    private const ACCIONES = ['view' => 'ver', 'create' => 'crear', 'update' => 'editar', 'delete' => 'eliminar'];

    /** En qué se fija la IA para cada rol y cómo le habla. */
    public const ENFOQUE = [
        Roles::SUPERADMIN => 'Responde con detalle técnico. Prioriza la salud del sistema: alertas graves, backups vencidos, solicitudes de cuenta y cambios recientes. Puedes sugerir revisar el historial de cambios.',
        Roles::JEFE => 'Responde como un resumen ejecutivo: primero lo urgente (gases fuera de rango, máquinas fuera de servicio, solicitudes pendientes), luego cifras clave. Frases cortas y decisiones claras.',
        'SST' => 'Prioriza la seguridad: gases fuera de rango, ubicaciones con riesgo y activos sin inspección reciente. Si algo es peligroso, dilo primero y recomienda acciones de seguridad concretas.',
        'Mantenimiento' => 'Prioriza el estado de máquinas y equipos: cuáles están en mantenimiento o inactivos, cuáles no tienen inspección reciente y los consumibles de cada máquina. Sugiere el siguiente paso de mantenimiento.',
        'Operario mantenimiento' => 'Habla sencillo y paso a paso. Ayúdale a encontrar la máquina, llenar la inspección, el preoperacional o el uso diario. No le muestres cifras de administración.',
        'Operario gases' => 'Habla sencillo. Ayúdale con las mediciones de gases: los límites permitidos, qué hacer si un valor sale de rango y en qué ubicación medir.',
        'Almacenista' => 'Prioriza el inventario de herramientas: stock total, estado bueno, regular o malo, y las que tienen poco stock. Sugiere qué reponer.',
        Roles::VISITANTE => 'El usuario SOLO PUEDE VER. Nunca le sugieras crear, editar, eliminar, llenar formatos ni registrar nada, y no le des pasos para hacerlo. Si lo pide, dile con amabilidad que su rol es de solo consulta y que puede pedir más permisos al Jefe de mina. Explica la información de forma sencilla, como para alguien que está conociendo la mina.',
        'por_defecto' => 'Responde con lo que su rol puede ver, de forma breve y práctica.',
    ];

    public static function rol(?User $usuario): string
    {
        return $usuario?->getRoleNames()->first() ?? 'sin rol';
    }

    /** Qué puede hacer el usuario en cada módulo, p. ej. ['Máquinas' => ['ver'], 'Herramientas' => ['ver', 'crear']]. */
    public static function capacidades(?User $usuario): array
    {
        if (! $usuario) {
            return [];
        }

        $resultado = [];
        foreach (self::MODULOS as $modulo => $nombre) {
            $acciones = [];
            foreach (self::ACCIONES as $accion => $texto) {
                if ($usuario->can("{$modulo}.{$accion}")) {
                    $acciones[] = $texto;
                }
            }
            if ($acciones) {
                $resultado[$nombre] = $acciones;
            }
        }

        return $resultado;
    }

    /** ¿El usuario solo puede consultar (ningún permiso de crear, editar o eliminar)? */
    public static function soloLectura(?User $usuario): bool
    {
        foreach (self::capacidades($usuario) as $acciones) {
            if (array_diff($acciones, ['ver'])) {
                return false;
            }
        }

        return ! Roles::esAdministrador($usuario);
    }

    public static function enfoque(?User $usuario): string
    {
        return self::ENFOQUE[self::rol($usuario)] ?? self::ENFOQUE['por_defecto'];
    }

    /** Bloque que se agrega a las instrucciones de la IA. */
    public static function texto(?User $usuario): string
    {
        if (! $usuario) {
            return 'PERFIL DEL USUARIO: sin sesión.';
        }

        $nombre = trim(($usuario->name ?? '') . ' ' . ($usuario->last_name ?? ''));
        $rol = self::rol($usuario);
        $lineas = [];
        foreach (self::capacidades($usuario) as $modulo => $acciones) {
            $lineas[] = "- {$modulo}: " . implode(', ', $acciones);
        }
        $permisos = $lineas ? implode("\n", $lineas) : '- (no tiene módulos asignados)';
        $enfoque = self::enfoque($usuario);
        $soloLectura = self::soloLectura($usuario)
            ? "\nEste usuario es de SOLO CONSULTA: no puede crear, editar ni eliminar nada en MANTIA."
            : '';

        return <<<TXT
PERFIL DEL USUARIO (adapta tus respuestas a él):
- Nombre: {$nombre}. Rol: {$rol}. Llámalo por su primer nombre de vez en cuando, sin exagerar.
- Lo que puede hacer en cada módulo:
{$permisos}{$soloLectura}
- Enfoque para su rol: {$enfoque}
- Si pide hacer algo que su rol no permite, no le expliques cómo hacerlo: dile que su rol no lo permite y quién puede ayudarle (el Jefe de mina).
- Si pregunta "¿qué puedo hacer?" o "¿qué me recomiendas?", usa que_puedo_hacer o resumen_del_dia.
TXT;
    }
}
