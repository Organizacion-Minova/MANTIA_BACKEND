<?php

namespace Tests\Feature;

use App\Models\Equipment;
use App\Models\Machine;
use App\Models\User;
use Database\Seeders\RoleAndAdminSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

/**
 * Pruebas del sistema de alertas (notificaciones de la campana).
 *
 * Cada prueba hace una acción y revisa que se guardó la notificación
 * correcta en la tabla `notifications` (tipo, nivel y a quién le llegó).
 *
 * Correr solo estas pruebas:  php artisan test --filter=AlertasTest
 */
class AlertasTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;
    private User $tecnico;
    private array $ref;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RoleAndAdminSeeder::class);

        $this->admin = User::factory()->create(['email' => 'admin@mantia.test', 'password' => Hash::make('secreto123'), 'status' => 'approved']);
        $this->admin->assignRole('Jefe de mina');

        $this->tecnico = User::factory()->create(['email' => 'tecnico@mantia.test', 'status' => 'approved']);
        $this->tecnico->assignRole('Mantenimiento');

        $this->ref = $this->crearReferencias();
        DB::table('notifications')->delete(); // empezar limpio
    }

    // ───────────────────────── Ayudantes ─────────────────────────

    private function crearReferencias(): array
    {
        $machineCategory = DB::table('machine_category')->insertGetId([
            'name' => 'Bombas', 'description' => 'Bombeo', 'status' => 'active',
        ]);
        $mina = DB::table('location_category')->insertGetId(['name' => 'Mina', 'description' => 'Interior mina']);
        $location = DB::table('location')->insertGetId([
            'name' => 'Frente 1', 'description' => 'Frente principal',
            'status' => 'active', 'location_category_id' => $mina,
        ]);
        $group = DB::table('category_group')->insertGetId(['name' => 'Herramientas manuales']);
        $category = DB::table('category')->insertGetId([
            'name' => 'Llaves', 'description' => 'Llaves fijas', 'status' => 'active', 'category_group_id' => $group,
        ]);

        return compact('machineCategory', 'location', 'group', 'category');
    }

    /** Notificaciones guardadas para un usuario, como arreglo simple. */
    private function alertasDe(User $u): array
    {
        return $u->fresh()->notifications()->get()->pluck('data')->all();
    }

    private function asignarPermisosDeHerramientas(): void
    {
        $this->admin->givePermissionTo(
            Permission::firstOrCreate(['name' => 'tool.create']),
            Permission::firstOrCreate(['name' => 'tool.update'])
        );
    }

    private function assertAlerta(User $u, string $tipo, ?string $nivel = null, ?string $contiene = null): void
    {
        $ok = collect($this->alertasDe($u))->contains(fn ($d) => $d['tipo'] === $tipo
            && ($nivel === null || $d['nivel'] === $nivel)
            && ($contiene === null || str_contains($d['mensaje'], $contiene)));

        $this->assertTrue($ok, "No llegó la alerta [$tipo" . ($nivel ? "/$nivel" : '') . "]"
            . ($contiene ? " con texto «{$contiene}»" : '')
            . " a {$u->email}. Recibió: " . json_encode($this->alertasDe($u), JSON_UNESCAPED_UNICODE));
    }

    private function datosMaquina(array $extra = []): array
    {
        return array_merge([
            'code' => 'M-001', 'name' => 'Bomba principal', 'model' => 'X1', 'serial_number' => 'SER-1',
            'status' => 'Activo', 'brand' => 'Minova', 'plate' => 'P-1', 'responsible' => 'Jefe de mina',
            'location_id' => $this->ref['location'], 'machine_category_id' => $this->ref['machineCategory'],
            'characteristics' => 'Bomba sumergible',
        ], $extra);
    }

    private function crearMaquina(array $extra = []): Machine
    {
        return Machine::create($this->datosMaquina(array_merge(['code' => 'M-010', 'name' => 'Compresor'], $extra)));
    }

    private function crearEquipo(): Equipment
    {
        return Equipment::create([
            'code' => 'EQ-1', 'name' => 'Detector', 'description' => 'Multigas', 'serial_number' => 'SN-1',
            'responsible' => 'Ana', 'status' => 'Activo', 'brand' => 'Minova', 'plate' => 'P-2',
            'location_id' => $this->ref['location'], 'model' => 'D1', 'category' => 'NoConsumible',
        ]);
    }

    private function conRol(string $rol, array $datos = []): User
    {
        $usuario = User::factory()->create(array_merge(['status' => 'approved'], $datos));
        $usuario->assignRole($rol);

        return $usuario;
    }

    private function limpiar(): void
    {
        DB::table('notifications')->delete();
        Cache::flush();
    }

    private function assertSinAlertas(User $u, string $tipo): void
    {
        $this->assertCount(0, collect($this->alertasDe($u))->where('tipo', $tipo), "{$u->email} no debía recibir alertas de {$tipo}");
    }

    // ───────────────────── 1. Sesión ─────────────────────

    public function test_01_login_genera_alerta(): void
    {
        $this->withHeader('Origin', 'http://localhost:5173')
            ->postJson('/api/login', ['email' => 'admin@mantia.test', 'password' => 'secreto123'])
            ->assertOk();

        $this->assertAlerta($this->admin, 'login', 'info');
    }

    public function test_02_logout_genera_alerta(): void
    {
        $this->withHeader('Origin', 'http://localhost:5173')
            ->postJson('/api/login', ['email' => 'admin@mantia.test', 'password' => 'secreto123'])
            ->assertOk();
        $this->withHeader('Origin', 'http://localhost:5173')->postJson('/api/logout')->assertOk();

        $this->assertAlerta($this->admin, 'logout', 'info');
    }

    // ───────────────────── 2. Máquinas ─────────────────────

    public function test_03_crear_maquina_por_api_responde_201_y_alerta(): void
    {
        $this->actingAs($this->admin);

        $this->postJson('/api/machines', $this->datosMaquina())->assertCreated();

        $this->assertAlerta($this->admin, 'maquina', 'info', 'Se registró');
        $this->assertAlerta($this->tecnico, 'maquina', 'info'); // llega a todos
    }

    public function test_04_maquina_a_mantenimiento_es_warning(): void
    {
        $m = $this->crearMaquina();
        $m->update(['status' => 'Mantenimiento']);
        $this->assertAlerta($this->admin, 'maquina', 'warning', 'En mantenimiento');
    }

    public function test_05_maquina_inactiva_es_danger(): void
    {
        $m = $this->crearMaquina();
        $m->update(['status' => 'Inactivo']);
        $this->assertAlerta($this->admin, 'maquina', 'danger', 'Inactivo');
    }

    public function test_07_eliminar_maquina_alerta(): void
    {
        $m = $this->crearMaquina();
        $m->delete();
        $this->assertAlerta($this->admin, 'maquina', 'warning', 'Se eliminó');
    }

    // ───────────────────── 3. Equipos ─────────────────────

    public function test_08_equipo_creado_y_cambio_de_estado(): void
    {
        $e = $this->crearEquipo();
        $this->assertAlerta($this->admin, 'equipo', 'info', 'Se registró');

        $e->update(['status' => 'Mantenimiento']);
        $this->assertAlerta($this->admin, 'equipo', 'warning');
    }

    // ───────────────────── 4. Catálogos ─────────────────────

    public function test_10_categoria_de_ubicacion_por_api(): void
    {
        $this->actingAs($this->admin);
        $this->postJson('/api/location-category', ['nombre' => 'Superficie', 'descripcion' => 'Exterior'])
            ->assertSuccessful();
        $this->assertAlerta($this->admin, 'categoria', 'info');
    }

    public function test_11_ubicacion_por_api(): void
    {
        $this->actingAs($this->admin);
        $catId = DB::table('location_category')->value('id');
        $this->postJson('/api/location', ['nombre' => 'Frente 2', 'descripcion' => 'Nuevo', 'categoria' => $catId])
            ->assertSuccessful();
        $this->assertAlerta($this->admin, 'ubicacion', 'info');
    }

    public function test_12_categoria_de_maquina_por_api(): void
    {
        $this->actingAs($this->admin);
        $this->postJson('/api/machine-categories', ['name' => 'Compresores', 'description' => 'Aire comprimido'])->assertSuccessful();
        $this->assertAlerta($this->admin, 'categoria', 'info');
    }

    public function test_13_categoria_de_herramienta_por_api(): void
    {
        $this->actingAs($this->admin);
        $this->postJson('/api/category-tools', [
            'name' => 'Destornilladores', 'description' => 'Planos y estrella', 'status' => 'active', 'category_group_id' => $this->ref['group'],
        ])->assertSuccessful();
        $this->assertAlerta($this->admin, 'categoria', 'info');
    }

    // ───────────────────── 5. Herramientas ─────────────────────

    private function crearHerramienta(int $bueno, int $regular, int $malo)
    {
        return $this->postJson('/api/tools', [
            'name' => 'Llave 10mm', 'location_id' => $this->ref['location'],
            'category_id' => $this->ref['category'],
            'condiciones' => ['bueno' => $bueno, 'regular' => $regular, 'malo' => $malo],
        ]);
    }

    public function test_14_herramienta_creada_alerta(): void
    {
        $this->actingAs($this->admin);
        $this->crearHerramienta(10, 0, 0)->assertSuccessful();
        $this->assertAlerta($this->admin, 'herramienta', 'info', 'Se registró');
    }

    public function test_codigo_de_herramienta_se_guarda_al_crear_y_actualizar(): void
    {
        $this->asignarPermisosDeHerramientas();
        $this->actingAs($this->admin);

        $creada = $this->postJson('/api/tools', [
            'code' => 'LL-001',
            'name' => 'Llave con código',
            'location_id' => $this->ref['location'],
            'category_id' => $this->ref['category'],
            'condiciones' => ['bueno' => 10, 'regular' => 0, 'malo' => 0],
        ])->assertCreated()->assertJsonPath('code', 'LL-001');

        $id = $creada->json('id');

        $this->putJson("/api/tools/{$id}", [
            'code' => 'LL-002',
            'name' => 'Llave con código',
            'location_id' => $this->ref['location'],
            'category_id' => $this->ref['category'],
            'condiciones' => ['bueno' => 10, 'regular' => 0, 'malo' => 0],
        ])->assertOk()->assertJsonPath('code', 'LL-002');

        $this->assertSame('LL-002', DB::table('tool')->where('id', $id)->value('code'));
    }

    public function test_actualizar_herramienta_sin_codigo_conserva_el_codigo_existente(): void
    {
        $this->asignarPermisosDeHerramientas();
        $this->actingAs($this->admin);
        $id = $this->postJson('/api/tools', [
            'code' => 'LL-003',
            'name' => 'Llave existente',
            'location_id' => $this->ref['location'],
            'category_id' => $this->ref['category'],
            'condiciones' => ['bueno' => 10, 'regular' => 0, 'malo' => 0],
        ])->assertCreated()->json('id');

        $this->putJson("/api/tools/{$id}", [
            'name' => 'Llave existente',
            'location_id' => $this->ref['location'],
            'category_id' => $this->ref['category'],
            'condiciones' => ['bueno' => 9, 'regular' => 1, 'malo' => 0],
        ])->assertOk()->assertJsonPath('code', 'LL-003');

        $this->assertSame('LL-003', DB::table('tool')->where('id', $id)->value('code'));
    }

    public function test_15_stock_bajo_de_herramienta_alerta(): void
    {
        $this->actingAs($this->admin);
        $id = $this->crearHerramienta(10, 0, 0)->assertSuccessful()->json('id');

        $this->putJson("/api/tools/{$id}", [
            'name' => 'Llave 10mm', 'location_id' => $this->ref['location'],
            'category_id' => $this->ref['category'],
            'condiciones' => ['bueno' => 1, 'regular' => 0, 'malo' => 0],
        ])->assertOk();

        $this->assertAlerta($this->admin, 'herramienta', 'warning', 'Stock bajo');
    }

    public function test_16_no_se_puede_dejar_una_herramienta_sin_unidades(): void
    {
        $this->actingAs($this->admin);
        $id = $this->crearHerramienta(5, 0, 0)->assertSuccessful()->json('id');

        $this->putJson("/api/tools/{$id}", [
            'name' => 'Llave 10mm', 'location_id' => $this->ref['location'],
            'category_id' => $this->ref['category'],
            'condiciones' => ['bueno' => 0, 'regular' => 0, 'malo' => 0],
        ])->assertUnprocessable();
    }

    public function test_17_herramientas_en_mal_estado_alerta(): void
    {
        $this->actingAs($this->admin);
        $id = $this->crearHerramienta(10, 0, 0)->assertSuccessful()->json('id');

        $this->putJson("/api/tools/{$id}", [
            'name' => 'Llave 10mm', 'location_id' => $this->ref['location'],
            'category_id' => $this->ref['category'],
            'condiciones' => ['bueno' => 7, 'regular' => 0, 'malo' => 3],
        ])->assertOk();

        $this->assertAlerta($this->admin, 'herramienta', 'warning', 'mal estado');
    }

    // ───────────────────── 6. Gases (lo más crítico) ─────────────────────

    private function gases(array $valores = []): array
    {
        return array_merge([
            'oxygen' => 20.9, 'methane' => 0, 'carbon_dioxide' => 0, 'hydrogen_sulfide' => 0,
            'carbon_monoxide' => 0, 'nitrogen_dioxide' => 0, 'responsible_name' => 'Ana', 'observation' => 'Sin novedad',
        ], $valores);
    }

    private function crearMedicionGas(): int
    {
        $this->actingAs($this->admin);
        $res = $this->postJson('/api/gas-measurements', ['measurement_time' => '07:30']);
        $res->assertCreated();
        return $res->json('data.detail.0.id');
    }

    public function test_18_crear_medicion_de_gas_responde_201(): void
    {
        $this->crearMedicionGas();
        $this->assertDatabaseCount('gas_measurement', 1);
    }

    public function test_19_oxigeno_bajo_genera_alerta_danger_al_admin(): void
    {
        $detalle = $this->crearMedicionGas();
        DB::table('notifications')->delete();

        $this->putJson("/api/gas-measurements/detail/{$detalle}", $this->gases(['oxygen' => 17.0]))->assertOk();

        $this->assertAlerta($this->admin, 'gas', 'danger', 'Oxígeno');
        $this->assertAlerta($this->admin, 'gas', 'danger', 'Frente 1'); // dice la ubicación
    }

    public function test_20_cada_gas_fuera_de_limite_se_detecta(): void
    {
        $detalle = $this->crearMedicionGas();
        DB::table('notifications')->delete();

        $this->putJson("/api/gas-measurements/detail/{$detalle}", $this->gases([
            'oxygen' => 20.9, 'methane' => 1.5, 'carbon_dioxide' => 0.8,
            'hydrogen_sulfide' => 12, 'carbon_monoxide' => 30, 'nitrogen_dioxide' => 4,
        ]))->assertOk();

        foreach (['Metano', 'Dióxido de carbono', 'Sulfuro de hidrógeno', 'Monóxido de carbono', 'Dióxido de nitrógeno'] as $gas) {
            $this->assertAlerta($this->admin, 'gas', 'danger', $gas);
        }
    }

    public function test_21_gases_normales_no_generan_alerta_de_peligro(): void
    {
        $detalle = $this->crearMedicionGas();
        DB::table('notifications')->delete();

        $this->putJson("/api/gas-measurements/detail/{$detalle}", $this->gases([
            'oxygen' => 20.9, 'methane' => 0.1, 'carbon_dioxide' => 0.1,
            'hydrogen_sulfide' => 1, 'carbon_monoxide' => 2, 'nitrogen_dioxide' => 0.5,
        ]))->assertOk();

        $peligros = collect($this->alertasDe($this->admin))->where('nivel', 'danger');
        $this->assertCount(0, $peligros, 'Hubo alertas de peligro con valores normales');
    }

    public function test_22_el_riesgo_de_gases_llega_a_quien_mide_y_no_a_los_demas(): void
    {
        $sst = $this->conRol('SST');
        $operario = $this->conRol('Operario gases');
        $visitante = $this->conRol('Visitante');
        $detalle = $this->crearMedicionGas();
        $this->limpiar();

        $this->putJson("/api/gas-measurements/detail/{$detalle}", $this->gases(['methane' => 5]))->assertOk();

        foreach ([$this->admin, $sst, $operario] as $u) {
            $this->assertAlerta($u, 'gas', 'danger', 'Metano');
            $this->assertCount(1, $this->alertasDe($u), 'La alerta llegó repetida');
        }
        $this->assertSinAlertas($this->tecnico, 'gas');
        $this->assertSinAlertas($visitante, 'gas');
    }

    public function test_23_limite_exacto_no_dispara_alerta(): void
    {
        $detalle = $this->crearMedicionGas();
        DB::table('notifications')->delete();

        // Justo en el límite permitido: NO es riesgo
        $this->putJson("/api/gas-measurements/detail/{$detalle}", $this->gases([
            'oxygen' => 19.5, 'methane' => 1.0, 'carbon_monoxide' => 25,
        ]))->assertOk();

        $this->assertCount(0, collect($this->alertasDe($this->admin))->where('nivel', 'danger'));
    }

    // ───────────────────── 7. Inspecciones ─────────────────────

    public function test_24_existe_ruta_para_guardar_inspecciones(): void
    {
        $existe = collect(Route::getRoutes())->contains(
            fn ($r) => str_starts_with($r->uri(), 'api/inspection') && in_array('POST', $r->methods())
        );
        if (!$existe) {
            // Pendiente: el formulario de inspección no guarda en el backend todavía
            $this->markTestIncomplete('No hay ruta POST /api/inspections: la alerta de inspección nunca se puede disparar');
        }
        $this->assertTrue($existe);
    }

    // ───────────────────── 8. Endpoints de la campana ─────────────────────

    public function test_25_listar_y_marcar_notificaciones(): void
    {
        $this->admin->notify(new \App\Notifications\AlertaSistema('maquina', 'Prueba 1', 'info'));
        $this->admin->notify(new \App\Notifications\AlertaSistema('gas', 'Prueba 2', 'danger'));
        $this->actingAs($this->admin);

        $lista = $this->getJson('/api/notificaciones')->assertOk()->assertJsonCount(2)->json();
        $this->assertArrayHasKey('tipo', $lista[0]['data']);
        $this->assertArrayHasKey('nivel', $lista[0]['data']);

        $this->postJson("/api/notificaciones/{$lista[0]['id']}/leer")->assertOk();
        $this->assertSame(1, $this->admin->fresh()->unreadNotifications()->count());

        $this->postJson('/api/notificaciones/leer-todas')->assertOk();
        $this->assertSame(0, $this->admin->fresh()->unreadNotifications()->count());
    }

    public function test_26_un_usuario_no_puede_marcar_notificacion_ajena(): void
    {
        $this->admin->notify(new \App\Notifications\AlertaSistema('maquina', 'Privada', 'info'));
        $id = $this->admin->notifications()->first()->id;

        $this->actingAs($this->tecnico);
        $this->postJson("/api/notificaciones/{$id}/leer")->assertNotFound();
    }

    public function test_27_campana_requiere_sesion(): void
    {
        $this->getJson('/api/notificaciones')->assertUnauthorized();
    }

    public function test_28_usuarios_pendientes_no_reciben_alertas(): void
    {
        $pendiente = User::factory()->create(['status' => 'pending']);
        $this->crearMaquina();

        $this->assertCount(0, $this->alertasDe($pendiente), 'Un usuario pendiente de aprobación recibió alertas');
    }

    // ───────────────────── 9. Cada alerta llega a quien puede ver el módulo ─────────────────────

    public function test_29_cada_rol_recibe_solo_alertas_de_sus_modulos(): void
    {
        $almacenista = $this->conRol('Almacenista');
        $visitante = $this->conRol('Visitante');
        $this->limpiar();
        $this->actingAs($this->admin);

        $this->crearMaquina();
        $this->crearHerramienta(10, 0, 0)->assertSuccessful();
        $this->postJson('/api/location-category', ['nombre' => 'Superficie', 'descripcion' => 'Exterior'])->assertSuccessful();

        $this->assertAlerta($almacenista, 'herramienta');
        $this->assertSinAlertas($almacenista, 'maquina');
        $this->assertAlerta($visitante, 'maquina');
        $this->assertSinAlertas($visitante, 'categoria');
        $this->assertAlerta($this->tecnico, 'maquina');
        $this->assertSinAlertas($this->tecnico, 'herramienta');
    }

    public function test_30_un_rol_desactivado_o_una_cuenta_desactivada_no_recibe_alertas(): void
    {
        $inactivo = $this->conRol('SST', ['is_active' => false]);
        $almacenista = $this->conRol('Almacenista');
        DB::table('roles')->where('name', 'Almacenista')->update(['is_active' => false]);
        $this->limpiar();
        $this->actingAs($this->admin);

        $this->crearHerramienta(10, 0, 0)->assertSuccessful();

        $this->assertSinAlertas($inactivo, 'herramienta');
        $this->assertSinAlertas($almacenista, 'herramienta');
        $this->assertAlerta($this->admin, 'herramienta');
    }

    public function test_31_si_nadie_tiene_el_rol_avisa_a_los_administradores_y_no_a_todos(): void
    {
        $visitante = $this->conRol('Visitante');
        $this->limpiar();

        \App\Services\AlertaService::porRol('SST', 'gas', 'Prueba', 'danger');

        $this->assertAlerta($this->admin, 'gas', 'danger');
        $this->assertSinAlertas($visitante, 'gas');
    }

    public function test_32_categoria_de_herramienta_inactiva_dice_el_estado(): void
    {
        \App\Models\CategoryTools::find($this->ref['category'])->update(['status' => 'Inactivo']);

        $this->assertAlerta($this->admin, 'categoria', 'warning', 'Inactivo');
    }

    // ───────────────────── 10. Inspecciones, consumibles y mediciones ─────────────────────

    private function formatoMaquina(): int
    {
        $formato = DB::table('inspection_format_machine')->insertGetId(['category_id' => $this->ref['machineCategory'], 'code' => 'F', 'version' => '1', 'is_active' => true]);
        $seccion = DB::table('inspection_section_machine')->insertGetId(['format_id' => $formato, 'title' => 'S', 'position' => 1]);

        return DB::table('inspection_question_machine')->insertGetId(['section_id' => $seccion, 'type' => 'item', 'text' => 'Frenos', 'position' => 1, 'is_active' => true]);
    }

    private function llenarMaquina(string $kind, int $maquina, array $respuesta)
    {
        $fecha = $kind === 'preoperational' ? 'week_start' : 'inspection_date';

        return $this->post("/api/machine-records/{$kind}", [
            'data' => json_encode(['machine_id' => $maquina, $fecha => '2026-11-30', 'inspector' => 'Ana', 'answers' => [$respuesta]]),
            'signature_image' => UploadedFile::fake()->image('firma.png', 40, 20),
        ], ['Accept' => 'application/json']);
    }

    public function test_33_inspeccion_de_maquina_con_respuesta_no_es_advertencia(): void
    {
        Storage::fake('public');
        $visitante = $this->conRol('Visitante');
        $pregunta = $this->formatoMaquina();
        $m = $this->crearMaquina();
        $this->limpiar();
        $this->actingAs($this->admin);

        $this->llenarMaquina('inspection', $m->id, ['question_id' => $pregunta, 'value' => 'NO'])->assertCreated();

        $this->assertAlerta($this->tecnico, 'inspeccion', 'warning', '1 respuesta desfavorable');
        $this->assertSinAlertas($visitante, 'inspeccion');
    }

    public function test_34_preoperacional_solo_vuelve_a_avisar_si_hay_respuestas_malas_nuevas(): void
    {
        Storage::fake('public');
        $pregunta = $this->formatoMaquina();
        $m = $this->crearMaquina();
        $this->actingAs($this->admin);
        $this->limpiar();

        $this->llenarMaquina('preoperational', $m->id, ['question_id' => $pregunta, 'day' => 1, 'value' => 'SI'])->assertCreated();
        $this->assertAlerta($this->admin, 'inspeccion', 'info', 'Se registró');

        $this->limpiar();
        $this->llenarMaquina('preoperational', $m->id, ['question_id' => $pregunta, 'day' => 1, 'value' => 'SI'])->assertOk();
        $this->assertSinAlertas($this->admin, 'inspeccion');

        $this->llenarMaquina('preoperational', $m->id, ['question_id' => $pregunta, 'day' => 1, 'value' => 'NO'])->assertOk();
        $this->assertAlerta($this->admin, 'inspeccion', 'warning', 'desfavorable');

        $this->limpiar();
        $this->llenarMaquina('preoperational', $m->id, ['question_id' => $pregunta, 'day' => 1, 'value' => 'NO'])->assertOk();
        $this->assertSinAlertas($this->admin, 'inspeccion');
    }

    public function test_35_formato_e_inspeccion_de_equipo_generan_alerta(): void
    {
        Storage::fake('public');
        $e = $this->crearEquipo();
        $this->actingAs($this->admin);
        $this->limpiar();

        $formato = $this->postJson('/api/inspection-formats-equipment', [
            'equipment_id' => $e->id, 'code' => 'C', 'version' => '1',
            'sections' => [['title' => 'S', 'mode' => 'daily', 'options' => ['B', 'M'], 'has_observation' => false, 'questions' => ['P1']]],
        ])->assertCreated();
        $this->assertAlerta($this->tecnico, 'inspeccion', 'info', 'Se creó el formato');

        $this->post('/api/inspections', [
            'data' => json_encode([
                'format_id' => $formato->json('id'), 'week_start' => '2026-11-30',
                'answers' => [['question_id' => $formato->json('sections.0.questions.0.id'), 'day' => 1, 'value' => 'M']],
                'signatures' => [['role' => 'inspector', 'name' => 'Ana', 'id_number' => '123']],
            ]),
            'signature_images' => ['inspector' => UploadedFile::fake()->image('firma.png', 40, 20)],
        ], ['Accept' => 'application/json'])->assertCreated();
        $this->assertAlerta($this->tecnico, 'inspeccion', 'warning', 'Detector');
    }

    public function test_36_consumibles_de_maquina_generan_alerta(): void
    {
        $m = $this->crearMaquina();
        $this->actingAs($this->admin);
        $tool = $this->crearHerramienta(10, 0, 0)->assertSuccessful()->json('id');
        $this->limpiar();

        $id = $this->postJson('/api/machine-tools', ['machine_id' => $m->id, 'tool_id' => $tool, 'stock' => 1])->assertCreated()->json('id');
        $this->assertAlerta($this->tecnico, 'maquina', 'info', 'Consumible');
        $this->putJson("/api/machine-tools/{$id}", ['stock' => 0])->assertOk();
        $this->assertAlerta($this->tecnico, 'maquina', 'warning', 'sin existencias');
        $this->deleteJson("/api/machine-tools/{$id}")->assertNoContent();
        $this->assertAlerta($this->tecnico, 'maquina', 'warning', 'Se eliminó');
    }

    public function test_37_eliminar_una_medicion_de_gases_avisa(): void
    {
        $this->crearMedicionGas();
        $this->limpiar();
        $this->deleteJson('/api/gas-measurements/' . DB::table('gas_measurement')->max('id'))->assertOk();

        $this->assertAlerta($this->admin, 'gas', 'warning', 'Se eliminó');
    }

    // ───────────────────── 11. Cuentas y roles ─────────────────────

    public function test_38_cambio_de_rol_avisa_al_usuario_y_a_los_administradores(): void
    {
        $u = $this->conRol('Visitante');
        $this->limpiar();
        $this->actingAs($this->admin);

        $this->putJson("/api/admin/users/{$u->id}/role", ['role' => 'SST'])->assertOk();

        $this->assertAlerta($u, 'usuario', 'info', 'Tu rol ahora es SST');
        $this->assertAlerta($this->admin, 'usuario', 'info', 'Visitante → SST');
        $this->assertSinAlertas($this->tecnico, 'usuario');
    }

    public function test_39_lo_que_hace_el_superadministrador_no_le_llega_al_jefe_de_mina(): void
    {
        $super = $this->conRol('Superadministrador');
        $u = $this->conRol('Visitante');
        $this->limpiar();
        $this->actingAs($super);

        $this->putJson("/api/admin/users/{$u->id}/toggle-active")->assertOk();

        $this->assertAlerta($super, 'usuario', 'warning', 'Se desactivó');
        $this->assertSinAlertas($this->admin, 'usuario');
    }

    public function test_40_una_solicitud_de_cuenta_verificada_avisa_a_los_administradores(): void
    {
        $nuevo = User::factory()->create(['status' => 'pending', 'email_verified_at' => null]);
        $nuevo->forceFill(['verification_expires_at' => now()->addDay()])->save();
        $nuevo->assignRole('Visitante');
        $this->limpiar();

        $this->get(\Illuminate\Support\Facades\URL::temporarySignedRoute('verification.verify', now()->addHour(), ['id' => $nuevo->id]))->assertRedirect();

        $this->assertAlerta($this->admin, 'usuario', 'warning', 'Nueva solicitud');
        $this->assertSinAlertas($this->tecnico, 'usuario');
    }

    // ───────────────────── 12. Eliminar algo en uso ─────────────────────

    public function test_41_eliminar_algo_en_uso_responde_con_un_mensaje_claro(): void
    {
        $this->crearMaquina();
        $this->actingAs($this->admin);
        $this->crearHerramienta(10, 0, 0)->assertSuccessful();

        $this->deleteJson("/api/machine-categories/{$this->ref['machineCategory']}")->assertUnprocessable();
        $this->deleteJson("/api/category-tools/{$this->ref['category']}")->assertUnprocessable();
    }
}
