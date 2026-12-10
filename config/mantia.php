<?php

/*
|--------------------------------------------------------------------------
| Reglas propias de MANTIA
|--------------------------------------------------------------------------
| Valores que antes estaban fijos en el código. Se pueden cambiar desde el .env.
*/

return [

    // Zona horaria con la que se cuentan "hoy", "las 7:00 a. m.", etc.
    'zona_horaria' => env('MANTIA_ZONA_HORARIA', 'America/Bogota'),

    // Copias de seguridad: pasados estos días la copia vence y ya no se puede restaurar
    'backups' => [
        'dias_vigencia' => (int) env('BACKUP_DIAS_VIGENCIA', 15),
    ],

    // Ediciones simultáneas: de mayor a menor prioridad.
    // Si dos personas guardan el mismo registro "al mismo tiempo", gana la de mayor prioridad.
    'prioridad_roles' => [
        'Superadministrador',
        'Jefe de mina',
        'Administrador',
        'SST',
        'Técnico',
        'Visitante',
    ],

    // Roles que no están en la lista anterior (Mantenimiento, Operario gases, Almacenista...)
    // cuentan con la misma prioridad que este rol.
    'prioridad_rol_no_listado' => env('PRIORIDAD_ROL_NO_LISTADO', 'Técnico'),

    // Minutos en los que dos guardados se consideran "al mismo tiempo"
    'minutos_edicion_simultanea' => 2,

    // Solicitudes de creación de cuenta
    'solicitudes' => [
        'max_pendientes' => (int) env('SOLICITUDES_MAX_PENDIENTES', 10),
        'max_diarias' => (int) env('SOLICITUDES_MAX_DIARIAS', 100),
    ],

    // Recordatorios que programa MANTIA IA
    // Círculo verde en Administración > Usuarios: visto en los últimos N minutos
    // MANTIA Verifica (casilla "no soy un robot" propia). Dificultad en bits de la prueba de trabajo:
    // cada bit más duplica el trabajo del navegador (18 ≈ medio segundo en un celular).
    'verifica' => [
        'dificultad' => (int) env('VERIFICA_DIFICULTAD', 18),
        'segundos_desafio' => 300,
        'segundos_token' => 120,
        // Días que un navegador queda "de confianza" después de iniciar sesión bien
        'dias_dispositivo' => (int) env('VERIFICA_DIAS_DISPOSITIVO', 90),
    ],

    'presencia' => [
        'minutos_en_linea' => (int) env('PRESENCIA_MINUTOS_EN_LINEA', 2),
    ],

    'recordatorios' => [
        'max_pendientes' => 20,
        'max_dias' => 30,
    ],

    // Dirección de los correos automáticos (no se pueden responder)
    'correo_sin_respuesta' => env('MAIL_FROM_ADDRESS', 'no-reply@mantia.local'),
];
