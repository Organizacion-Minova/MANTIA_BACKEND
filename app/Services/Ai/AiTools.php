<?php

namespace App\Services\Ai;

use App\Http\Controllers\BackupController;
use App\Models\Recordatorio;
use App\Models\Tools;
use App\Models\User;
use App\Services\ManualService;
use App\Services\MantenimientoPredictivo;
use App\Services\Recordatorios;
use App\Support\Roles;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * Herramientas de SOLO LECTURA que la IA puede usar para consultar datos de MANTIA.
 * Ninguna escribe ni borra, y ninguna expone contraseñas, correos de usuarios ni firmas.
 * Cada una devuelve como máximo 20 registros para controlar el costo y el tamaño de la respuesta.
 *
 * Los administradores tienen además las herramientas de AiAdminTools, que solo PROPONEN
 * acciones: nada cambia hasta que el administrador pulsa "Confirmar" en el chat.
 */
class AiTools
{
    private const LIMITE_MAXIMO = 20;

    public function __construct(private AiAdminTools $admin)
    {
    }

    /** Acciones de administrador que la IA propuso en esta petición (las pide AiService). */
    public function accionesPropuestas(): array
    {
        return $this->admin->propuestas();
    }

    /** Preferencias visuales que el navegador debe aplicar (cambiar_preferencias_visuales). */
    private ?array $accionCliente = null;

    /** Recordatorios creados en esta petición (programar_recordatorio). */
    private array $recordatoriosCreados = [];

    public function accionCliente(): ?array
    {
        return $this->accionCliente;
    }

    public function recordatoriosCreados(): array
    {
        return $this->recordatoriosCreados;
    }

    /** Qué necesita el usuario para que la IA le consulte cada cosa (mismas reglas que la página). */
    private const ACCESO = [
        'gas_measurements'         => ['permiso' => 'gas-measurements.view'],
        'tools_inventory'          => ['permiso' => 'tool.view'],
        'machines_status'          => ['permiso' => 'machine.view'],
        'equipment_status'         => ['permiso' => 'equipment.view'],
        'recent_inspections'       => ['permiso' => 'inspection.view'],
        'daily_usage'              => ['permiso' => 'daily-use.view'],
        'general_summary'          => ['roles' => ['Superadministrador', 'Jefe de mina', 'SST']],
        'catalogs'                 => ['roles' => ['Superadministrador', 'Jefe de mina', 'SST']],
        'pending_account_requests' => ['roles' => ['Superadministrador', 'Jefe de mina']],
        'activos_sin_inspeccion'   => ['permiso' => 'inspection.view'],
        'buscar_activo'            => ['alguno' => ['machine.view', 'equipment.view', 'tool.view']],
        'mantenimiento_predictivo' => ['alguno' => ['machine.view', 'equipment.view']],
        // que_puedo_hacer, resumen_del_dia y mis_recordatorios: son del propio usuario, sin regla
        // alerts_summary: son las alertas del propio usuario, no necesita regla
    ];

    private function puede(?User $usuario, string $herramienta): bool
    {
        $regla = self::ACCESO[$herramienta] ?? null;
        if (! $regla) {
            return true;
        }
        if (! $usuario) {
            return false;
        }

        if (isset($regla['alguno'])) {
            return collect($regla['alguno'])->contains(fn ($permiso) => $usuario->can($permiso));
        }

        return isset($regla['permiso'])
            ? $usuario->can($regla['permiso'])
            : $usuario->hasAnyRole($regla['roles']);
    }

    /** Descripción de cada herramienta, tal como la ve el modelo. */
    public function definitions(?User $usuario = null): array
    {
        $sinParametros = ['type' => 'object', 'properties' => new \stdClass()];
        $limite = ['type' => 'integer', 'description' => 'Cantidad máxima de resultados (1 a 20).'];

        $definiciones = [
            [
                'name' => 'general_summary',
                'description' => 'Conteos generales de MANTIA: ubicaciones, herramientas, máquinas y equipos por estado, inspecciones y mediciones de gas. Úsala para preguntas generales como "¿cómo está todo?".',
                'input_schema' => $sinParametros,
            ],
            [
                'name' => 'alerts_summary',
                'description' => 'Alertas del sistema del usuario actual: cuántas hay sin atender, conteo por nivel y las más recientes. Niveles: danger (grave), warning (importante), info (informativa).',
                'input_schema' => [
                    'type' => 'object',
                    'properties' => [
                        'solo_sin_leer' => ['type' => 'boolean', 'description' => 'true para ver solo las alertas sin atender.'],
                        'nivel' => ['type' => 'string', 'enum' => ['danger', 'warning', 'info'], 'description' => 'Filtrar por nivel.'],
                        'limite' => $limite,
                    ],
                ],
            ],
            [
                'name' => 'gas_measurements',
                'description' => 'Últimas mediciones de gases por ubicación (oxígeno, metano, CO2, CO, H2S, NO2), con responsable, los límites permitidos y cuáles gases están fuera de rango.',
                'input_schema' => [
                    'type' => 'object',
                    'properties' => [
                        'ubicacion' => ['type' => 'string', 'description' => 'Texto para filtrar por ubicación (ej: "túnel 1").'],
                        'fecha' => ['type' => 'string', 'description' => 'Fecha exacta en formato AAAA-MM-DD.'],
                        'solo_fuera_de_rango' => ['type' => 'boolean', 'description' => 'true para mostrar solo mediciones con algún gas fuera de rango.'],
                        'limite' => $limite,
                    ],
                ],
            ],
            [
                'name' => 'tools_inventory',
                'description' => 'Inventario de herramientas: stock total y cantidad en estado bueno, regular y malo, con su categoría y ubicación. Indica cuáles tienen poco stock.',
                'input_schema' => [
                    'type' => 'object',
                    'properties' => [
                        'buscar' => ['type' => 'string', 'description' => 'Texto para buscar por nombre de herramienta.'],
                        'solo_stock_bajo' => ['type' => 'boolean', 'description' => 'true para mostrar solo las de poco stock.'],
                        'limite' => $limite,
                    ],
                ],
            ],
            [
                'name' => 'machines_status',
                'description' => 'Máquinas registradas con su estado (Activo, Inactivo, Mantenimiento), responsable, categoría y ubicación. Incluye el conteo por estado.',
                'input_schema' => [
                    'type' => 'object',
                    'properties' => [
                        'estado' => ['type' => 'string', 'enum' => ['Activo', 'Inactivo', 'Mantenimiento'], 'description' => 'Filtrar por estado.'],
                        'buscar' => ['type' => 'string', 'description' => 'Texto para buscar por nombre o código.'],
                        'limite' => $limite,
                    ],
                ],
            ],
            [
                'name' => 'equipment_status',
                'description' => 'Equipos registrados con su estado (Activo, Inactivo, Mantenimiento), tipo (Consumible o NoConsumible), responsable y ubicación. Incluye el conteo por estado.',
                'input_schema' => [
                    'type' => 'object',
                    'properties' => [
                        'estado' => ['type' => 'string', 'enum' => ['Activo', 'Inactivo', 'Mantenimiento'], 'description' => 'Filtrar por estado.'],
                        'buscar' => ['type' => 'string', 'description' => 'Texto para buscar por nombre o código.'],
                        'limite' => $limite,
                    ],
                ],
            ],
            [
                'name' => 'recent_inspections',
                'description' => 'Inspecciones y preoperacionales más recientes de máquinas y equipos: fecha, tipo, activo, área, inspector, quién revisó y observaciones.',
                'input_schema' => [
                    'type' => 'object',
                    'properties' => [
                        'equipo' => ['type' => 'string', 'description' => 'Texto para filtrar por nombre o código de la máquina o equipo inspeccionado.'],
                        'limite' => $limite,
                    ],
                ],
            ],
            [
                'name' => 'daily_usage',
                'description' => 'Registros de uso diario de las máquinas: fecha, si operó, hora de inicio y fin, responsable y observaciones. Úsala para "¿qué máquinas trabajaron hoy/ayer?" o el historial de uso de una máquina.',
                'input_schema' => [
                    'type' => 'object',
                    'properties' => [
                        'maquina' => ['type' => 'string', 'description' => 'Texto para filtrar por nombre o código de la máquina.'],
                        'fecha' => ['type' => 'string', 'description' => 'Fecha exacta en formato AAAA-MM-DD.'],
                        'limite' => $limite,
                    ],
                ],
            ],
            [
                'name' => 'catalogs',
                'description' => 'Catálogos de MANTIA: ubicaciones (con su categoría y cuántas máquinas, equipos y herramientas tiene cada una), categorías de ubicación, categorías de máquinas y categorías de herramientas (consumibles y no consumibles).',
                'input_schema' => [
                    'type' => 'object',
                    'properties' => [
                        'tipo' => [
                            'type' => 'string',
                            'enum' => ['ubicaciones', 'categorias_ubicacion', 'categorias_maquina', 'categorias_herramienta'],
                            'description' => 'Qué catálogo consultar.',
                        ],
                        'buscar' => ['type' => 'string', 'description' => 'Texto para filtrar por nombre.'],
                    ],
                ],
            ],
        ];

        // Para cualquier usuario con sesión: cambiar cómo se ve la página y programar recordatorios
        array_push($definiciones, ...$this->definicionesPersonales());
        array_push($definiciones, ...$this->definicionesExtra());

        // Solo los administradores pueden consultar solicitudes de cuenta
        if ($this->esAdmin($usuario)) {
            $definiciones[] = [
                'name' => 'pending_account_requests',
                'description' => 'Solicitudes de cuenta pendientes de aprobación: nombre, rol solicitado, tipo de técnico y fecha. Solo para administradores.',
                'input_schema' => $sinParametros,
            ];

            // Consultar usuarios y proponer acciones de administración (ver AiAdminTools)
            array_push($definiciones, ...$this->admin->definitions());
        }

        // La IA solo ofrece (y ejecuta) lo que el rol del usuario puede ver
        return array_values(array_filter(
            $definiciones,
            fn ($d) => $this->puede($usuario, $d['name'])
        ));
    }

    /** Ejecuta una herramienta y devuelve un arreglo listo para enviarle al modelo. */
    public function execute(string $nombre, array $entrada, ?User $usuario): array
    {
        if (! $this->puede($usuario, $nombre)) {
            return ['error' => 'Tu rol no tiene permiso para consultar esa información.'];
        }

        try {
            return match ($nombre) {
                'general_summary' => $this->resumenGeneral(),
                'alerts_summary' => $this->resumenAlertas($entrada, $usuario),
                'gas_measurements' => $this->medicionesGas($entrada),
                'tools_inventory' => $this->inventarioHerramientas($entrada),
                'machines_status' => $this->estadoMaquinas($entrada),
                'equipment_status' => $this->estadoEquipos($entrada),
                'recent_inspections' => $this->inspeccionesRecientes($entrada),
                'daily_usage' => $this->usoDiario($entrada),
                'catalogs' => $this->catalogos($entrada),
                'que_puedo_hacer' => $this->quePuedoHacer($usuario),
                'resumen_del_dia' => $this->resumenDelDia($usuario),
                'mis_recordatorios' => $this->misRecordatorios($usuario),
                'buscar_activo' => $this->buscarActivo($entrada, $usuario),
                'activos_sin_inspeccion' => $this->activosSinInspeccion($entrada),
                'mantenimiento_predictivo' => $this->mantenimientoPredictivo($entrada, $usuario),
                'manual_usuario' => $this->manualUsuario($entrada, $usuario),
                'pending_account_requests' => $this->esAdmin($usuario)
                    ? $this->solicitudesPendientes()
                    : ['error' => 'Esta información solo está disponible para administradores.'],
                'cambiar_preferencias_visuales' => $this->cambiarPreferenciasVisuales($entrada, $usuario),
                'programar_recordatorio' => $this->programarRecordatorio($entrada, $usuario),
                'admin_users', 'propose_admin_action' => $this->esAdmin($usuario)
                    ? $this->admin->execute($nombre, $entrada, $usuario)
                    : ['error' => 'Esta acción solo está disponible para administradores.'],
                default => ['error' => "Herramienta desconocida: {$nombre}"],
            };
        } catch (Throwable $e) {
            Log::warning('AI: a tool failed', ['herramienta' => $nombre, 'error' => $e->getMessage()]);
            return ['error' => 'No se pudo consultar esa información en este momento.'];
        }
    }

    // ------------------------------------------------------------------
    // Herramientas personales: preferencias visuales y recordatorios
    // ------------------------------------------------------------------

    /** Valores permitidos de cambiar_preferencias_visuales. Cualquier otro se ignora. */
    public const PREFERENCIAS_PERMITIDAS = [
        'tema' => ['claro', 'oscuro'],
        'tamano_letra' => ['normal', 'grande', 'muy_grande'],
        'alto_contraste' => 'bool',
        'reducir_animaciones' => 'bool',
        'restablecer' => 'bool',
    ];

    private function definicionesPersonales(): array
    {
        return [
            [
                'name' => 'cambiar_preferencias_visuales',
                'description' => 'Cambia cómo ve la página el usuario actual (no guarda nada en la base de datos): modo oscuro o claro, tamaño de letra, alto contraste, reducir animaciones o volver a lo normal. Úsala cuando pida "pon modo oscuro", "letra más grande", "alto contraste", "quita las animaciones" o "vuelve a lo normal". Envía solo lo que pidió.',
                'input_schema' => [
                    'type' => 'object',
                    'properties' => [
                        'tema' => ['type' => 'string', 'enum' => ['claro', 'oscuro'], 'description' => 'oscuro = modo oscuro; claro = modo claro.'],
                        'tamano_letra' => ['type' => 'string', 'enum' => ['normal', 'grande', 'muy_grande'], 'description' => 'Tamaño de la letra.'],
                        'alto_contraste' => ['type' => 'boolean', 'description' => 'true para activar el alto contraste, false para quitarlo.'],
                        'reducir_animaciones' => ['type' => 'boolean', 'description' => 'true para quitar las animaciones, false para volver a mostrarlas.'],
                        'restablecer' => ['type' => 'boolean', 'description' => 'true para volver a la apariencia normal (todo por defecto).'],
                    ],
                ],
            ],
            [
                'name' => 'programar_recordatorio',
                'description' => 'Programa un recordatorio para el usuario actual: a esa hora le llega una alerta en la campana. NO hace la acción, solo la recuerda. Calcula la fecha y hora a partir de la fecha y hora actual de Colombia (ej: "en 30 minutos", "a las 3 pm", "mañana a las 8").',
                'input_schema' => [
                    'type' => 'object',
                    'properties' => [
                        'titulo' => ['type' => 'string', 'description' => 'Qué recordar, corto (ej: "Hacer la medición de gas").'],
                        'tipo' => ['type' => 'string', 'enum' => array_keys(Recordatorios::TIPOS), 'description' => 'medicion_gas (mediciones de gases), registro_usuario (registrar o aprobar usuarios), inspeccion (inspecciones o preoperacionales), general (cualquier otra cosa).'],
                        'programado_para' => ['type' => 'string', 'description' => 'Fecha y hora en ISO 8601, hora de Colombia, ej: 2026-12-10T15:00:00-05:00.'],
                    ],
                ],
            ],
        ];
    }

    private function cambiarPreferenciasVisuales(array $in, ?User $usuario): array
    {
        $preferencias = [];

        foreach (self::PREFERENCIAS_PERMITIDAS as $clave => $permitidos) {
            if (! array_key_exists($clave, $in)) {
                continue;
            }

            if ($permitidos === 'bool') {
                // Algunos modelos mandan "true"/"false" como texto
                $valor = filter_var($in[$clave], FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
                if ($valor !== null) {
                    $preferencias[$clave] = $valor;
                }
                continue;
            }

            $valor = is_string($in[$clave]) ? mb_strtolower(trim($in[$clave])) : null;
            if (in_array($valor, $permitidos, true)) {
                $preferencias[$clave] = $valor;
            }
        }

        // "restablecer: false" no cambia nada: se quita para no confundir al navegador
        if (($preferencias['restablecer'] ?? null) === false) {
            unset($preferencias['restablecer']);
        }

        if (! $preferencias) {
            return ['error' => 'No entendí qué cambiar. Puedo poner el modo oscuro o claro, la letra normal, grande o muy grande, el alto contraste, quitar las animaciones o volver a lo normal.'];
        }

        $this->accionCliente = ['tipo' => 'preferencias_visuales', 'preferencias' => $preferencias];

        \App\Services\Auditoria::registrar(
            'preferencias_visuales',
            'MANTIA IA',
            'Cambió sus preferencias visuales con MANTIA IA: ' . $this->textoPreferencias($preferencias),
            despues: $preferencias,
            actor: $usuario,
        );

        return [
            'estado' => 'aplicado_en_el_navegador',
            'accion_cliente' => $this->accionCliente,
            'confirmacion' => 'Listo, ' . $this->textoPreferencias($preferencias) . '.',
            'nota' => 'Confirma en UNA frase corta lo que cambió, por ejemplo: "Listo, activé el modo oscuro."',
        ];
    }

    private function textoPreferencias(array $p): string
    {
        if (! empty($p['restablecer'])) {
            return 'volví a la apariencia normal';
        }

        $partes = [];
        if (isset($p['tema'])) {
            $partes[] = $p['tema'] === 'oscuro' ? 'activé el modo oscuro' : 'activé el modo claro';
        }
        if (isset($p['tamano_letra'])) {
            $partes[] = ['normal' => 'dejé la letra en tamaño normal', 'grande' => 'puse la letra más grande', 'muy_grande' => 'puse la letra muy grande'][$p['tamano_letra']];
        }
        if (isset($p['alto_contraste'])) {
            $partes[] = $p['alto_contraste'] ? 'activé el alto contraste' : 'quité el alto contraste';
        }
        if (isset($p['reducir_animaciones'])) {
            $partes[] = $p['reducir_animaciones'] ? 'quité las animaciones' : 'volví a activar las animaciones';
        }

        return implode(', ', $partes);
    }

    private function programarRecordatorio(array $in, ?User $usuario): array
    {
        if (! $usuario) {
            return ['error' => 'Debes iniciar sesión para programar recordatorios.'];
        }

        try {
            $recordatorio = Recordatorios::crear($usuario, [
                'titulo' => $in['titulo'] ?? null,
                'tipo' => $in['tipo'] ?? 'general',
                'programado_para' => $in['programado_para'] ?? null,
            ]);
        } catch (\Illuminate\Validation\ValidationException $e) {
            return ['error' => collect($e->errors())->flatten()->first()];
        }

        $datos = Recordatorios::aArreglo($recordatorio);
        $this->recordatoriosCreados[] = $datos;

        $titulo = mb_strtolower(mb_substr($recordatorio->titulo, 0, 1)) . mb_substr($recordatorio->titulo, 1);

        return [
            'estado' => 'programado',
            'titulo' => $recordatorio->titulo,
            'cuando' => $datos['hora_texto'],
            'confirmacion' => "Listo, te recordaré {$titulo} {$datos['hora_texto']}" . (str_ends_with($datos['hora_texto'], '.') ? '' : '.') . ' Lo puedes ver en Alertas.',
            'nota' => 'Confirma con una frase como la de "confirmacion". Tú no haces la acción: solo la recuerdas.',
        ];
    }

    // ------------------------------------------------------------------
    // Herramientas
    // ------------------------------------------------------------------

    private function resumenGeneral(): array
    {
        return [
            'ubicaciones' => $this->contar('location'),
            'herramientas' => $this->contar('tool'),
            'maquinas_por_estado' => $this->contarPorEstado('machine'),
            'equipos_por_estado' => $this->contarPorEstado('equipment'),
            'inspecciones_maquinas_registradas' => $this->contar('inspection_machine'),
            'preoperacionales_registrados' => $this->contar('preoperational_machine'),
            'inspecciones_equipos_registradas' => $this->contar('inspection_equipment'),
            'mediciones_gas_registradas' => $this->contar('gas_measurement'),
            'fecha_ultima_medicion_gas' => $this->seguro(fn () => DB::table('gas_measurement')->max('measurement_date')),
        ];
    }

    private function resumenAlertas(array $in, ?User $usuario): array
    {
        if (!$usuario) {
            return ['error' => 'No hay un usuario autenticado.'];
        }

        $limite = $this->limite($in['limite'] ?? null, 8);
        $todas = $usuario->notifications()->latest()->limit(200)->get(['id', 'data', 'read_at', 'created_at']);

        $porNivel = ['danger' => 0, 'warning' => 0, 'info' => 0];
        foreach ($todas as $n) {
            $nivel = $n->data['nivel'] ?? 'info';
            $porNivel[$nivel] = ($porNivel[$nivel] ?? 0) + 1;
        }

        $lista = $todas
            ->filter(function ($n) use ($in) {
                if (!empty($in['solo_sin_leer']) && $n->read_at !== null) {
                    return false;
                }
                if (!empty($in['nivel']) && ($n->data['nivel'] ?? 'info') !== $in['nivel']) {
                    return false;
                }
                return true;
            })
            ->take($limite)
            ->map(fn ($n) => [
                'nivel' => $n->data['nivel'] ?? 'info',
                'categoria' => $n->data['tipo'] ?? null,
                'mensaje' => Str::limit((string) ($n->data['mensaje'] ?? ''), 200),
                'atendida' => $n->read_at !== null,
                'fecha' => $n->created_at?->timezone('America/Bogota')->format('Y-m-d H:i'),
            ])
            ->values()
            ->all();

        return [
            'sin_atender' => $usuario->unreadNotifications()->count(),
            'conteo_por_nivel_en_las_ultimas_200' => $porNivel,
            'alertas' => $lista,
        ];
    }

    private function medicionesGas(array $in): array
    {
        $limite = $this->limite($in['limite'] ?? null, 5);
        $limites = config('alertas.gas');
        $soloFuera = !empty($in['solo_fuera_de_rango']);

        // Cada medición (gas_measurement) tiene un detalle por ubicación (gas_measurement_detail)
        $consulta = DB::table('gas_measurement_detail as d')
            ->join('gas_measurement as g', 'g.id', '=', 'd.gas_measurement_id')
            ->leftJoin('location as l', 'l.id', '=', 'd.location_id')
            ->select('g.id as medicion', 'g.measurement_date', 'g.measurement_time', 'l.name as ubicacion', 'd.*')
            ->orderByDesc('g.measurement_date')
            ->orderByDesc('g.measurement_time')
            ->orderByDesc('d.id');

        if (!empty($in['ubicacion'])) {
            $consulta->whereRaw('LOWER(l.name) LIKE ?', ['%' . mb_strtolower((string) $in['ubicacion']) . '%']);
        }
        if (!empty($in['fecha'])) {
            $consulta->whereDate('g.measurement_date', (string) $in['fecha']);
        }
        // Si se filtra por riesgo, se revisan más filas y luego se recorta
        $filas = $consulta->limit($soloFuera ? 200 : $limite)->get();

        $mediciones = [];
        foreach ($filas as $f) {
            $problemas = $this->gasesFueraDeRango($f, $limites);
            if ($soloFuera && empty($problemas)) {
                continue;
            }
            $mediciones[] = [
                'medicion_numero' => $f->medicion,
                'fecha' => $f->measurement_date,
                'hora' => $f->measurement_time,
                'ubicacion' => $f->ubicacion,
                'responsable' => $f->responsible_name,
                'oxigeno' => $this->numero($f->oxygen),
                'metano' => $this->numero($f->methane),
                'dioxido_de_carbono' => $this->numero($f->carbon_dioxide),
                'monoxido_de_carbono' => $this->numero($f->carbon_monoxide),
                'acido_sulfhidrico' => $this->numero($f->hydrogen_sulfide),
                'dioxido_de_nitrogeno' => $this->numero($f->nitrogen_dioxide),
                'observacion' => Str::limit((string) $f->observation, 150),
                'gases_fuera_de_rango' => $problemas,
                'enlace' => "/gases/gas_format/{$f->medicion}",
            ];
            if (count($mediciones) >= $limite) {
                break;
            }
        }

        return [
            'limites_permitidos' => $limites,
            'mediciones' => $mediciones,
        ];
    }

    private function inventarioHerramientas(array $in): array
    {
        $limite = $this->limite($in['limite'] ?? null, 10);
        $minimo = (int) config('alertas.stock_minimo_herramienta');

        $consulta = Tools::with(['ubicacion:id,name', 'categoria:id,name,category_group_id', 'condiciones'])->orderBy('name');
        if (!empty($in['buscar'])) {
            $consulta->whereRaw('LOWER(name) LIKE ?', ['%' . mb_strtolower((string) $in['buscar']) . '%']);
        }

        $lista = $consulta->limit(200)->get()->map(function ($h) use ($minimo) {
            $stock = $h->condiciones->pluck('stock', 'condition');
            $total = (int) $stock->sum();
            return [
                'nombre' => $h->name,
                'categoria' => $h->categoria?->name,
                'ubicacion' => $h->ubicacion?->name,
                'stock_total' => $total,
                'bueno' => (int) ($stock['bueno'] ?? 0),
                'regular' => (int) ($stock['regular'] ?? 0),
                'malo' => (int) ($stock['malo'] ?? 0),
                'stock_bajo' => $total <= $minimo,
                'enlace' => $this->enlaceCategoriaHerramienta($h->categoria),
            ];
        });

        if (!empty($in['solo_stock_bajo'])) {
            $lista = $lista->filter(fn ($h) => $h['stock_bajo']);
        }

        return [
            'stock_minimo_configurado' => $minimo,
            'total_encontradas' => $lista->count(),
            'herramientas' => $lista->take($limite)->values()->all(),
        ];
    }

    private function estadoMaquinas(array $in): array
    {
        $limite = $this->limite($in['limite'] ?? null, 10);

        $consulta = DB::table('machine as m')
            ->leftJoin('location as l', 'l.id', '=', 'm.location_id')
            ->leftJoin('machine_category as c', 'c.id', '=', 'm.machine_category_id')
            ->select('m.id', 'm.code', 'm.name', 'm.model', 'm.status', 'm.responsible', 'l.name as ubicacion', 'c.name as categoria')
            ->orderBy('m.name');

        if (!empty($in['estado'])) {
            $consulta->where('m.status', $in['estado']);
        }
        if (!empty($in['buscar'])) {
            $texto = '%' . mb_strtolower((string) $in['buscar']) . '%';
            $consulta->where(fn ($q) => $q->whereRaw('LOWER(m.name) LIKE ?', [$texto])->orWhereRaw('LOWER(m.code) LIKE ?', [$texto]));
        }

        $maquinas = $consulta->limit($limite)->get()->map(fn ($m) => [
            'codigo' => $m->code,
            'nombre' => $m->name,
            'modelo' => $m->model,
            'estado' => $m->status,
            'responsable' => $m->responsible,
            'categoria' => $m->categoria,
            'ubicacion' => $m->ubicacion,
            'enlace' => "/machines/cardMachine/{$m->id}",
        ])->all();

        return [
            'conteo_por_estado' => $this->contarPorEstado('machine'),
            'maquinas' => $maquinas,
        ];
    }

    private function estadoEquipos(array $in): array
    {
        $limite = $this->limite($in['limite'] ?? null, 10);

        $consulta = DB::table('equipment as e')
            ->leftJoin('location as l', 'l.id', '=', 'e.location_id')
            ->select('e.id', 'e.code', 'e.name', 'e.model', 'e.status', 'e.category', 'e.responsible', 'l.name as ubicacion')
            ->orderBy('e.name');

        if (!empty($in['estado'])) {
            $consulta->where('e.status', $in['estado']);
        }
        if (!empty($in['buscar'])) {
            $texto = '%' . mb_strtolower((string) $in['buscar']) . '%';
            $consulta->where(fn ($q) => $q->whereRaw('LOWER(e.name) LIKE ?', [$texto])->orWhereRaw('LOWER(e.code) LIKE ?', [$texto]));
        }

        $equipos = $consulta->limit($limite)->get()->map(fn ($e) => [
            'codigo' => $e->code,
            'nombre' => $e->name,
            'modelo' => $e->model,
            'estado' => $e->status,
            'tipo' => $e->category,
            'responsable' => $e->responsible,
            'ubicacion' => $e->ubicacion,
            'enlace' => "/equipment/cardequipment/{$e->id}",
        ])->all();

        return [
            'conteo_por_estado' => $this->contarPorEstado('equipment'),
            'equipos' => $equipos,
        ];
    }

    private function inspeccionesRecientes(array $in): array
    {
        $limite = $this->limite($in['limite'] ?? null, 5);
        $texto = !empty($in['equipo']) ? '%' . mb_strtolower((string) $in['equipo']) . '%' : null;
        $filtrar = fn ($q, string $t) => $texto
            ? $q->where(fn ($w) => $w->whereRaw("LOWER({$t}.name) LIKE ?", [$texto])->orWhereRaw("LOWER({$t}.code) LIKE ?", [$texto]))
            : $q;

        // Inspecciones y preoperacionales de máquinas (misma forma en las dos tablas)
        $deMaquina = function (string $tabla, string $tipo, string $fecha) use ($filtrar, $limite) {
            return $filtrar(DB::table("{$tabla} as r")->join('machine as m', 'm.id', '=', 'r.machine_id'), 'm')
                ->orderByDesc("r.{$fecha}")->limit($limite)
                ->get(["r.{$fecha} as fecha", 'r.area', 'r.inspector', 'r.reviewed_by', 'r.general_observations', 'm.id', 'm.code', 'm.name'])
                ->map(fn ($r) => [
                    'tipo' => $tipo,
                    'fecha' => $r->fecha,
                    'activo' => "{$r->name} ({$r->code})",
                    'area' => $r->area,
                    'inspector' => $r->inspector,
                    'revisado_por' => $r->reviewed_by,
                    'observaciones' => Str::limit((string) $r->general_observations, 300),
                    'enlace' => "/machines/cardMachine/{$r->id}",
                ]);
        };

        $inspecciones = $deMaquina('inspection_machine', 'Inspección de máquina', 'inspection_date')
            ->concat($deMaquina('preoperational_machine', 'Preoperacional de máquina', 'week_start'))
            ->concat($filtrar(DB::table('inspection_equipment as r')
                    ->join('inspection_format_equipment as f', 'f.id', '=', 'r.format_id')
                    ->join('equipment as e', 'e.id', '=', 'f.equipment_id'), 'e')
                ->orderByDesc('r.week_start')->limit($limite)
                ->get(['r.week_start', 'r.week_end', 'r.general_observations', 'e.id', 'e.code', 'e.name'])
                ->map(fn ($r) => [
                    'tipo' => 'Inspección semanal de equipo',
                    'fecha' => $r->week_start,
                    'semana_hasta' => $r->week_end,
                    'activo' => "{$r->name} ({$r->code})",
                    'observaciones' => Str::limit((string) $r->general_observations, 300),
                    'enlace' => "/equipment/cardequipment/{$r->id}",
                ]))
            ->sortByDesc('fecha')
            ->take($limite)
            ->values()
            ->all();

        return ['inspecciones' => $inspecciones];
    }

    private function usoDiario(array $in): array
    {
        $limite = $this->limite($in['limite'] ?? null, 10);

        $consulta = DB::table('daily_use as u')
            ->join('machine as m', 'm.id', '=', 'u.machine_id')
            ->select('u.date', 'u.operating_status', 'u.operation_start', 'u.operation_end', 'u.responsible', 'u.observations', 'm.id', 'm.code', 'm.name')
            ->orderByDesc('u.date');

        if (!empty($in['maquina'])) {
            $texto = '%' . mb_strtolower((string) $in['maquina']) . '%';
            $consulta->where(fn ($q) => $q->whereRaw('LOWER(m.name) LIKE ?', [$texto])->orWhereRaw('LOWER(m.code) LIKE ?', [$texto]));
        }
        if (!empty($in['fecha'])) {
            $consulta->whereDate('u.date', (string) $in['fecha']);
        }

        $registros = $consulta->limit($limite)->get()->map(fn ($u) => [
            'fecha' => $u->date,
            'maquina' => $u->name,
            'codigo' => $u->code,
            'opero' => $u->operating_status,
            'inicio' => $u->operation_start,
            'fin' => $u->operation_end,
            'responsable' => $u->responsible,
            'observaciones' => Str::limit((string) $u->observations, 150),
            'enlace' => "/machines/cardMachine/{$u->id}",
        ])->all();

        return ['registros' => $registros];
    }

    private function catalogos(array $in): array
    {
        $tipo = $in['tipo'] ?? 'ubicaciones';
        $buscar = !empty($in['buscar']) ? '%' . mb_strtolower((string) $in['buscar']) . '%' : null;
        $filtrar = fn ($q, string $columna) => $buscar ? $q->whereRaw("LOWER({$columna}) LIKE ?", [$buscar]) : $q;

        return match ($tipo) {
            'categorias_ubicacion' => ['categorias_ubicacion' => $filtrar(DB::table('location_category'), 'name')
                ->orderBy('name')->limit(self::LIMITE_MAXIMO)
                ->get(['name as nombre', 'description as descripcion'])->all()],

            'categorias_maquina' => ['categorias_maquina' => $filtrar(DB::table('machine_category'), 'name')
                ->orderBy('name')->limit(self::LIMITE_MAXIMO)
                ->get(['name as nombre', 'description as descripcion', 'status as estado'])->all()],

            'categorias_herramienta' => ['categorias_herramienta' => $filtrar(
                DB::table('category as c')->leftJoin('category_group as g', 'g.id', '=', 'c.category_group_id'), 'c.name')
                ->orderBy('g.name')->orderBy('c.name')->limit(self::LIMITE_MAXIMO)
                ->get(['c.id', 'c.category_group_id', 'c.name as nombre', 'g.name as grupo', 'c.status as estado'])
                ->map(fn ($c) => [
                    'nombre' => $c->nombre,
                    'grupo' => $c->grupo,
                    'estado' => $c->estado,
                    'enlace' => $this->enlaceCategoriaHerramienta($c),
                ])->all()],

            default => ['ubicaciones' => $filtrar(
                DB::table('location as l')->leftJoin('location_category as c', 'c.id', '=', 'l.location_category_id'), 'l.name')
                ->select('l.name as nombre', 'l.status as estado', 'c.name as categoria')
                ->selectSub(DB::table('machine')->selectRaw('count(*)')->whereColumn('location_id', 'l.id'), 'maquinas')
                ->selectSub(DB::table('equipment')->selectRaw('count(*)')->whereColumn('location_id', 'l.id'), 'equipos')
                ->selectSub(DB::table('tool')->selectRaw('count(*)')->whereColumn('location_id', 'l.id'), 'herramientas')
                ->orderBy('l.name')->limit(self::LIMITE_MAXIMO)
                ->get()->all()],
        };
    }

    private function solicitudesPendientes(): array
    {
        $pendientes = User::where('status', 'pending')->latest()->limit(self::LIMITE_MAXIMO)
            ->get(['name', 'last_name', 'requested_role', 'technician_type', 'created_at']);

        return [
            'total_pendientes' => User::where('status', 'pending')->count(),
            'solicitudes' => $pendientes->map(fn ($u) => [
                'nombre' => trim($u->name . ' ' . $u->last_name),
                'rol_solicitado' => $u->requested_role,
                'tipo_tecnico' => $u->technician_type,
                'fecha' => $u->created_at?->timezone('America/Bogota')->format('Y-m-d H:i'),
            ])->all(),
        ];
    }

    // ------------------------------------------------------------------
    // Herramientas que se adaptan al rol: qué puedo hacer, resumen del día,
    // mis recordatorios, buscar un activo y activos sin inspección
    // ------------------------------------------------------------------

    private function definicionesExtra(): array
    {
        $sinParametros = ['type' => 'object', 'properties' => new \stdClass()];

        return [
            [
                'name' => 'que_puedo_hacer',
                'description' => 'Rol del usuario y lo que puede hacer en cada módulo (ver, crear, editar, eliminar), con las pantallas a las que puede entrar. Úsala para "¿qué puedo hacer?", "¿por qué no puedo...?" o "¿qué permisos tengo?".',
                'input_schema' => $sinParametros,
            ],
            [
                'name' => 'resumen_del_dia',
                'description' => 'Resumen de hoy hecho a la medida del rol del usuario: sus alertas y recordatorios, y solo lo que su rol puede ver (gases fuera de rango, herramientas con poco stock, máquinas y equipos fuera de servicio, activos sin inspección, solicitudes de cuenta, backups vencidos). Úsala para "¿cómo está todo?", "¿qué hay para hoy?" o "¿qué me recomiendas revisar?".',
                'input_schema' => $sinParametros,
            ],
            [
                'name' => 'mis_recordatorios',
                'description' => 'Recordatorios pendientes del usuario, con su hora y cuánto falta.',
                'input_schema' => $sinParametros,
            ],
            [
                'name' => 'buscar_activo',
                'description' => 'Busca por nombre o código en máquinas, equipos y herramientas a la vez (solo en lo que el rol puede ver). Úsala cuando el usuario nombra algo sin decir si es máquina, equipo o herramienta, por ejemplo "¿dónde está la electrobomba?".',
                'input_schema' => [
                    'type' => 'object',
                    'properties' => [
                        'texto' => ['type' => 'string', 'description' => 'Nombre o código a buscar.'],
                    ],
                ],
            ],
            [
                'name' => 'mantenimiento_predictivo',
                'description' => 'Mantenimiento predictivo: qué máquinas y equipos tienen más riesgo de fallar (puntaje 0 a 100, nivel alto, medio o bajo) y por qué: días sin inspección, respuestas "NO" en sus revisiones, uso intenso y observaciones que hablan de fallas. Úsala para "¿qué podría fallar pronto?", "¿qué debo revisar primero?" o "riesgo de la electrobomba".',
                'input_schema' => [
                    'type' => 'object',
                    'properties' => [
                        'nivel' => ['type' => 'string', 'enum' => ['alto', 'medio', 'bajo'], 'description' => 'Solo los de este nivel de riesgo.'],
                        'buscar' => ['type' => 'string', 'description' => 'Nombre o código de una máquina o equipo concreto.'],
                        'limite' => ['type' => 'integer', 'description' => 'Cantidad máxima de resultados (1 a 20).'],
                    ],
                ],
            ],
            [
                'name' => 'manual_usuario',
                'description' => 'Manual de usuario de MANTIA, solo con lo que el rol del usuario puede ver. Con "tema" devuelve las secciones del manual que explican ese tema (pasos, campos, validaciones) y el enlace a cada sección; sin "tema" devuelve el índice. Siempre trae el enlace para descargar el manual en PDF. Úsala para "¿cómo hago...?", "¿dónde está...?", "¿qué dice el manual de...?" y cuando pidan el manual o el PDF.',
                'input_schema' => [
                    'type' => 'object',
                    'properties' => [
                        'tema' => ['type' => 'string', 'description' => 'Lo que el usuario quiere saber, en pocas palabras (por ejemplo "registrar uso diario" o "firmar medición de gases"). Vacío para el índice.'],
                    ],
                ],
            ],
            [
                'name' => 'activos_sin_inspeccion',
                'description' => 'Máquinas y equipos activos que no tienen inspección en los últimos N días (o nunca). Úsala para "¿qué falta por inspeccionar?".',
                'input_schema' => [
                    'type' => 'object',
                    'properties' => [
                        'dias' => ['type' => 'integer', 'description' => 'Días hacia atrás (1 a 180). Por defecto 30.'],
                    ],
                ],
            ],
        ];
    }

    private function quePuedoHacer(?User $usuario): array
    {
        if (! $usuario) {
            return ['error' => 'No hay un usuario autenticado.'];
        }

        return [
            'rol' => PerfilRol::rol($usuario),
            'solo_consulta' => PerfilRol::soloLectura($usuario),
            'es_administrador' => Roles::esAdministrador($usuario),
            'permisos_por_modulo' => PerfilRol::capacidades($usuario),
            'pantallas' => ContextoPantalla::pantallasPermitidas($usuario),
            'quien_da_permisos' => 'El Jefe de mina o el Superadministrador, desde el panel de administración.',
        ];
    }

    private function resumenDelDia(?User $usuario): array
    {
        if (! $usuario) {
            return ['error' => 'No hay un usuario autenticado.'];
        }

        $hoy = now(Recordatorios::zona())->toDateString();
        $resumen = [
            'rol' => PerfilRol::rol($usuario),
            'fecha' => $hoy,
            'enfoque_para_este_rol' => PerfilRol::enfoque($usuario),
            'alertas_sin_atender' => $usuario->unreadNotifications()->count(),
            'alertas_graves_sin_atender' => $usuario->unreadNotifications()->get()
                ->filter(fn ($n) => ($n->data['nivel'] ?? null) === 'danger')->count(),
            'recordatorios_pendientes' => Recordatorio::where('user_id', $usuario->id)->where('estado', 'pendiente')->count(),
        ];

        if ($usuario->can('gas-measurements.view')) {
            $fuera = $this->medicionesGas(['fecha' => $hoy, 'solo_fuera_de_rango' => true, 'limite' => 5])['mediciones'];
            $resumen['gases'] = [
                'mediciones_hoy' => $this->seguro(fn () => DB::table('gas_measurement')->whereDate('measurement_date', $hoy)->count()),
                'fuera_de_rango_hoy' => collect($fuera)->map(fn ($m) => [
                    'ubicacion' => $m['ubicacion'],
                    'gases' => $m['gases_fuera_de_rango'],
                    'enlace' => $m['enlace'],
                ])->all(),
            ];
        }

        if ($usuario->can('tool.view')) {
            $bajo = $this->inventarioHerramientas(['solo_stock_bajo' => true, 'limite' => 5]);
            $resumen['herramientas_poco_stock'] = [
                'total' => $bajo['total_encontradas'],
                'ejemplos' => collect($bajo['herramientas'])->map(fn ($h) => "{$h['nombre']} ({$h['stock_total']})")->all(),
            ];
        }

        if ($usuario->can('machine.view')) {
            $resumen['maquinas_fuera_de_servicio'] = $this->fueraDeServicio('machine', '/machines/cardMachine/');
        }

        if ($usuario->can('equipment.view')) {
            $resumen['equipos_fuera_de_servicio'] = $this->fueraDeServicio('equipment', '/equipment/cardequipment/');
        }

        if ($usuario->can('inspection.view')) {
            $sin = $this->activosSinInspeccion(['dias' => 30]);
            $resumen['activos_sin_inspeccion_30_dias'] = count($sin['maquinas']) + count($sin['equipos']);
        }

        if ($usuario->can('daily-use.view')) {
            $resumen['usos_diarios_registrados_hoy'] = $this->seguro(fn () => DB::table('daily_use')->whereDate('date', $hoy)->count());
        }

        if (Roles::esAdministrador($usuario)) {
            $resumen['solicitudes_de_cuenta_pendientes'] = User::where('status', 'pending')->count();
        }

        if ($usuario->hasRole(Roles::SUPERADMIN)) {
            $resumen['backups_vencidos'] = $this->seguro(fn () => count(BackupController::vencidos()));
        }

        return $resumen;
    }

    private function misRecordatorios(?User $usuario): array
    {
        if (! $usuario) {
            return ['error' => 'No hay un usuario autenticado.'];
        }

        $lista = Recordatorio::where('user_id', $usuario->id)
            ->where('estado', 'pendiente')
            ->orderBy('programado_para')
            ->limit(self::LIMITE_MAXIMO)
            ->get()
            ->map(fn ($r) => collect(Recordatorios::aArreglo($r))->only(['titulo', 'hora_texto', 'segundos_restantes'])->all())
            ->all();

        return ['total' => count($lista), 'recordatorios' => $lista, 'enlace' => '/alerts'];
    }

    private function buscarActivo(array $in, ?User $usuario): array
    {
        $texto = trim((string) ($in['texto'] ?? ''));
        if (mb_strlen($texto) < 2) {
            return ['error' => 'Escribe al menos 2 letras del nombre o código.'];
        }
        $like = '%' . mb_strtolower($texto) . '%';
        $coincide = fn ($q, string $t) => $q->where(fn ($w) => $w->whereRaw("LOWER({$t}.name) LIKE ?", [$like])->orWhereRaw("LOWER({$t}.code) LIKE ?", [$like]));
        $resultados = [];

        if ($usuario?->can('machine.view')) {
            $resultados['maquinas'] = $coincide(DB::table('machine as m')->leftJoin('location as l', 'l.id', '=', 'm.location_id'), 'm')
                ->limit(5)->get(['m.id', 'm.code', 'm.name', 'm.status', 'l.name as ubicacion'])
                ->map(fn ($m) => ['codigo' => $m->code, 'nombre' => $m->name, 'estado' => $m->status, 'ubicacion' => $m->ubicacion, 'enlace' => "/machines/cardMachine/{$m->id}"])
                ->all();
        }

        if ($usuario?->can('equipment.view')) {
            $resultados['equipos'] = $coincide(DB::table('equipment as e')->leftJoin('location as l', 'l.id', '=', 'e.location_id'), 'e')
                ->limit(5)->get(['e.id', 'e.code', 'e.name', 'e.status', 'e.category', 'l.name as ubicacion'])
                ->map(fn ($e) => ['codigo' => $e->code, 'nombre' => $e->name, 'estado' => $e->status, 'tipo' => $e->category, 'ubicacion' => $e->ubicacion, 'enlace' => "/equipment/cardequipment/{$e->id}"])
                ->all();
        }

        if ($usuario?->can('tool.view')) {
            $resultados['herramientas'] = $coincide(Tools::query()->with(['ubicacion:id,name', 'categoria:id,name,category_group_id', 'condiciones']), 'tool')
                ->limit(5)->get()
                ->map(fn ($h) => [
                    'codigo' => $h->code,
                    'nombre' => $h->name,
                    'stock_total' => (int) $h->condiciones->sum('stock'),
                    'ubicacion' => $h->ubicacion?->name,
                    'enlace' => $this->enlaceCategoriaHerramienta($h->categoria),
                ])->all();
        }

        $total = array_sum(array_map('count', $resultados));

        return ['buscado' => $texto, 'total' => $total] + $resultados;
    }

    private function activosSinInspeccion(array $in): array
    {
        $dias = max(1, min(180, (int) ($in['dias'] ?? 30) ?: 30));
        $desde = now(Recordatorios::zona())->subDays($dias)->toDateString();

        $maquinas = DB::table('machine as m')
            ->where('m.status', 'Activo')
            ->whereNotExists(fn ($q) => $q->from('inspection_machine as i')->whereColumn('i.machine_id', 'm.id')->whereDate('i.inspection_date', '>=', $desde))
            ->whereNotExists(fn ($q) => $q->from('preoperational_machine as p')->whereColumn('p.machine_id', 'm.id')->whereDate('p.week_end', '>=', $desde))
            ->orderBy('m.name')->limit(self::LIMITE_MAXIMO)
            ->get(['m.id', 'm.code', 'm.name'])
            ->map(fn ($m) => ['codigo' => $m->code, 'nombre' => $m->name, 'enlace' => "/machines/cardMachine/{$m->id}"])
            ->all();

        $equipos = DB::table('equipment as e')
            ->where('e.status', 'Activo')
            ->whereNotExists(fn ($q) => $q->from('inspection_equipment as i')
                ->join('inspection_format_equipment as f', 'f.id', '=', 'i.format_id')
                ->whereColumn('f.equipment_id', 'e.id')
                ->whereDate('i.week_end', '>=', $desde))
            ->orderBy('e.name')->limit(self::LIMITE_MAXIMO)
            ->get(['e.id', 'e.code', 'e.name'])
            ->map(fn ($e) => ['codigo' => $e->code, 'nombre' => $e->name, 'enlace' => "/equipment/cardequipment/{$e->id}"])
            ->all();

        return ['dias' => $dias, 'desde' => $desde, 'maquinas' => $maquinas, 'equipos' => $equipos];
    }

    private function mantenimientoPredictivo(array $in, ?User $usuario): array
    {
        $lista = collect(MantenimientoPredictivo::calcular(
            maquinas: (bool) $usuario?->can('machine.view'),
            equipos: (bool) $usuario?->can('equipment.view'),
            limite: 500,
        ));
        $conteo = $lista->countBy('nivel')->all();

        if (! empty($in['nivel'])) {
            $lista = $lista->where('nivel', $in['nivel']);
        }
        if (! empty($in['buscar'])) {
            $texto = mb_strtolower((string) $in['buscar']);
            $lista = $lista->filter(fn ($a) => str_contains(mb_strtolower($a['nombre'] . ' ' . $a['codigo']), $texto));
        }

        return [
            'aviso' => 'Es una estimación con los datos registrados en MANTIA, no una certeza. Explícalo así.',
            'conteo_por_nivel' => $conteo,
            'activos' => $lista->take($this->limite($in['limite'] ?? null, 5))->values()->all(),
        ];
    }

    /** Máquinas o equipos que no están "Activo" (en mantenimiento o inactivos). */
    private function fueraDeServicio(string $tabla, string $enlace): array
    {
        $filas = DB::table($tabla)->where('status', '!=', 'Activo')->orderBy('name')->limit(5)->get(['id', 'name', 'status']);

        return [
            'total' => DB::table($tabla)->where('status', '!=', 'Activo')->count(),
            'ejemplos' => $filas->map(fn ($f) => ['nombre' => $f->name, 'estado' => $f->status, 'enlace' => $enlace . $f->id])->all(),
        ];
    }

    // ------------------------------------------------------------------
    // Ayudas
    // ------------------------------------------------------------------

    /** Mismos criterios que GasMeasurementObserver (config/alertas.php). */
    private function gasesFueraDeRango(object $f, array $limites): array
    {
        $problemas = [];

        if ($f->oxygen !== null && ($f->oxygen < $limites['oxygen']['min'] || $f->oxygen > $limites['oxygen']['max'])) {
            $problemas[] = 'oxígeno';
        }

        $nombres = [
            'methane' => 'metano',
            'carbon_dioxide' => 'dióxido de carbono',
            'carbon_monoxide' => 'monóxido de carbono',
            'hydrogen_sulfide' => 'ácido sulfhídrico',
            'nitrogen_dioxide' => 'dióxido de nitrógeno',
        ];
        foreach ($nombres as $columna => $nombre) {
            $max = $limites[$columna]['max'] ?? null;
            if ($f->$columna !== null && $max !== null && $f->$columna > $max) {
                $problemas[] = $nombre;
            }
        }

        return $problemas;
    }

    /** Grupo 1 = consumibles, grupo 2 = no consumibles (igual que pages/Tools/types.jsx). */
    private function enlaceCategoriaHerramienta(?object $categoria): ?string
    {
        if (!$categoria?->id) {
            return null;
        }
        $grupo = (int) $categoria->category_group_id === 2 ? 'noconsumables' : 'consumables';
        // ANTES
        return "/types/{$grupo}/tools/{$categoria->id}";

        // DESPUÉS
        return "/{$grupo}/tools";
    }

    private function esAdmin(?User $usuario): bool
    {
        return \App\Support\Roles::esAdministrador($usuario);
    }

    private function limite(mixed $valor, int $defecto): int
    {
        $n = (int) $valor;
        return $n > 0 ? min($n, self::LIMITE_MAXIMO) : $defecto;
    }

    private function numero(mixed $valor): ?float
    {
        return $valor === null ? null : (float) $valor;
    }

    private function contar(string $tabla): ?int
    {
        return $this->seguro(fn () => DB::table($tabla)->count());
    }

    private function contarPorEstado(string $tabla): ?array
    {
        return $this->seguro(fn () => DB::table($tabla)
            ->select('status', DB::raw('count(*) as total'))
            ->groupBy('status')
            ->pluck('total', 'status')
            ->all());
    }

    // ------------------------------------------------------------------
    // Manual de usuario (resources/manual/manual.json, filtrado por rol)
    // ------------------------------------------------------------------

    public const ENLACE_MANUAL = '/help/manual';
    public const ENLACE_MANUAL_PDF = '/manual/pdf';

    private const MAX_SECCIONES_MANUAL = 3;

    private function manualUsuario(array $entrada, ?User $usuario): array
    {
        $manual = app(ManualService::class)->paraUsuario($usuario);

        $paginas = [];
        foreach ($manual['capitulos'] as $capitulo) {
            if ($capitulo['bloques'] !== []) {
                $paginas[] = ['capitulo' => $capitulo['titulo']] + $capitulo;
            }
            foreach ($capitulo['secciones'] as $seccion) {
                $paginas[] = ['capitulo' => $capitulo['titulo']] + $seccion;
            }
        }

        $base = [
            'rol' => $manual['rol'],
            'ver_manual' => self::ENLACE_MANUAL,
            'descargar_pdf' => $usuario ? self::ENLACE_MANUAL_PDF : null,
            'nota' => 'El PDF trae solo las secciones que este rol puede ver.',
        ];

        $tema = trim((string) ($entrada['tema'] ?? ''));
        $terminos = $this->terminosManual($tema);

        if ($terminos === []) {
            return $base + [
                'indice' => array_map(fn ($c) => [
                    'capitulo' => $c['titulo'],
                    'secciones' => array_map(fn ($s) => $s['titulo'], $c['secciones']),
                ], $manual['capitulos']),
            ];
        }

        $puntuadas = [];
        foreach ($paginas as $pagina) {
            $titulo = $this->normalizarManual($pagina['capitulo'] . ' ' . $pagina['titulo']);
            $cuerpo = $this->normalizarManual($this->textoSeccion($pagina));
            $puntaje = 0;
            foreach ($terminos as $termino) {
                $puntaje += substr_count($titulo, $termino) * 5 + min(substr_count($cuerpo, $termino), 5);
            }
            if ($puntaje > 0) {
                $puntuadas[] = [$puntaje, $pagina];
            }
        }
        usort($puntuadas, fn ($a, $b) => $b[0] <=> $a[0]);

        $secciones = array_map(fn ($p) => [
            'seccion' => $p[1]['id'] . ' ' . $p[1]['titulo'],
            'capitulo' => $p[1]['capitulo'],
            'pantalla' => $p[1]['ruta'],
            'enlace' => self::ENLACE_MANUAL . '?seccion=' . $p[1]['id'],
            'contenido' => mb_substr($this->textoSeccion($p[1]), 0, 3500),
            'incompleta_para_este_rol' => $p[1]['parcial'],
        ], array_slice($puntuadas, 0, self::MAX_SECCIONES_MANUAL));

        return $base + [
            'tema' => $tema,
            'secciones' => $secciones,
            'sin_resultados' => $secciones === []
                ? 'El manual de este rol no trata ese tema. Puede ser que su rol no tenga acceso a ese módulo.'
                : null,
        ];
    }

    /** Texto plano de una sección del manual (sin imágenes). */
    private function textoSeccion(array $seccion): string
    {
        $lineas = [];
        foreach ($seccion['bloques'] as $bloque) {
            switch ($bloque['tipo']) {
                case 'parrafo':
                    $lineas[] = $bloque['texto'];
                    break;
                case 'subtitulo':
                    $lineas[] = "## {$bloque['texto']}";
                    break;
                case 'pasos':
                    foreach (array_values($bloque['items']) as $i => $item) {
                        $lineas[] = ($i + 1) . '. ' . $item;
                    }
                    break;
                case 'lista':
                    foreach ($bloque['items'] as $item) {
                        $lineas[] = '- ' . $item;
                    }
                    break;
                case 'tabla':
                    $lineas[] = implode(' | ', $bloque['encabezado']);
                    foreach ($bloque['filas'] as $fila) {
                        $lineas[] = implode(' | ', $fila);
                    }
                    break;
            }
        }

        return implode("\n", $lineas);
    }

    private function terminosManual(string $tema): array
    {
        $vacias = ['como', 'hago', 'para', 'que', 'una', 'uno', 'los', 'las', 'del', 'con', 'por', 'donde', 'esta',
            'manual', 'usuario', 'pdf', 'descargar', 'dice', 'sobre', 'puedo', 'quiero', 'mantia', 'cual', 'cuales'];

        $palabras = preg_split('/[^a-z0-9ñ]+/u', $this->normalizarManual($tema), -1, PREG_SPLIT_NO_EMPTY);

        return array_values(array_unique(array_filter(
            $palabras,
            fn ($p) => mb_strlen($p) >= 3 && ! in_array($p, $vacias, true)
        )));
    }

    private function normalizarManual(string $texto): string
    {
        return Str::lower(Str::ascii(str_replace(['ñ', 'Ñ'], 'n', $texto)));
    }

    /** Si una tabla no existe o falla, devuelve null en vez de romper todo el resumen. */
    private function seguro(callable $consulta): mixed
    {
        try {
            return $consulta();
        } catch (Throwable) {
            return null;
        }
    }
}