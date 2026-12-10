<?php

namespace Tests\Feature;

use App\Models\ActivityLog;
use App\Models\InspectionFormatEquipment;
use App\Models\User;
use Database\Seeders\RoleAndAdminSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/** Función 2: dos personas editan el mismo formato a la vez: gana el rol con más prioridad. */
class PrioridadEdicionTest extends TestCase
{
    use RefreshDatabase;

    private array $fixture;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleAndAdminSeeder::class);
        $this->fixture = $this->crearFormato();
    }

    private function usuarioConRol(string $rol, string $correo): User
    {
        $user = User::forceCreate([
            'name' => $rol, 'last_name' => 'Prueba', 'email' => $correo,
            'password' => Hash::make('Segura123'), 'status' => 'approved', 'is_active' => true,
        ]);
        $user->assignRole($rol);

        return $user;
    }

    private function datos(string $version, ?string $versionCargada): array
    {
        return array_filter([
            'code' => 'FORM-01',
            'version' => $version,
            'version_cargada' => $versionCargada,
            'sections' => [[
                'id' => $this->fixture['section'],
                'title' => 'Estado',
                'mode' => 'daily',
                'options' => ['B', 'M'],
                'has_observation' => false,
                'questions' => [['id' => $this->fixture['question'], 'text' => 'Pregunta']],
            ]],
        ], fn ($v) => $v !== null);
    }

    private function versionActual(): ?string
    {
        return InspectionFormatEquipment::find($this->fixture['format'])->updated_at?->toISOString();
    }

    private function guardar(User $user, string $version, ?string $versionCargada)
    {
        return $this->actingAs($user)->putJson("/api/inspection-formats-equipment/{$this->fixture['format']}", $this->datos($version, $versionCargada));
    }

    public function test_menor_prioridad_al_mismo_tiempo_recibe_409_y_no_se_guarda(): void
    {
        $jefe = $this->usuarioConRol('Jefe de mina', 'jefe@mantia.test');
        $sst = $this->usuarioConRol('SST', 'sst@mantia.test');

        $this->travel(-10)->seconds();
        $this->guardar($jefe, '01', null)->assertOk(); // marca una versión inicial
        $this->travelBack();
        $abiertaPorAmbos = $this->versionActual();

        $this->travel(5)->seconds();
        $this->guardar($jefe, '02', $abiertaPorAmbos)->assertOk();
        $logsAntes = ActivityLog::count();

        $this->travel(5)->seconds();
        $this->guardar($sst, '03', $abiertaPorAmbos)
            ->assertStatus(409)
            ->assertJsonPath('codigo', 'conflicto_edicion')
            ->assertJsonPath('message', 'Este registro fue modificado al mismo tiempo por un usuario con mayor prioridad (Jefe de mina). Recarga para ver la versión actual.');

        $this->assertDatabaseHas('inspection_format_equipment', ['id' => $this->fixture['format'], 'version' => '02', 'updated_by' => $jefe->id]);
        // El cambio rechazado no deja registro en el historial
        $this->assertSame($logsAntes, ActivityLog::count());
    }

    public function test_igual_o_mayor_prioridad_si_guarda(): void
    {
        $jefe = $this->usuarioConRol('Jefe de mina', 'jefe@mantia.test');
        $sst = $this->usuarioConRol('SST', 'sst@mantia.test');
        $otroJefe = $this->usuarioConRol('Jefe de mina', 'jefe2@mantia.test');

        $this->travel(-10)->seconds();
        $this->guardar($sst, '01', null)->assertOk();
        $this->travelBack();
        $abierta = $this->versionActual();

        $this->travel(5)->seconds();
        $this->guardar($sst, '02', $abierta)->assertOk();

        // Mayor prioridad que el último (SST): se aplica
        $this->travel(5)->seconds();
        $this->guardar($jefe, '03', $abierta)->assertOk();

        // Igual prioridad que el último (Jefe de mina): se aplica
        $this->travel(5)->seconds();
        $this->guardar($otroJefe, '04', $abierta)->assertOk();

        $this->assertDatabaseHas('inspection_format_equipment', ['id' => $this->fixture['format'], 'version' => '04', 'updated_by' => $otroJefe->id]);
    }

    public function test_si_la_otra_modificacion_tiene_mas_de_dos_minutos_se_guarda(): void
    {
        $jefe = $this->usuarioConRol('Jefe de mina', 'jefe@mantia.test');
        $sst = $this->usuarioConRol('SST', 'sst@mantia.test');

        $this->travel(-10)->minutes();
        $this->guardar($jefe, '01', null)->assertOk();
        $abierta = $this->versionActual();
        $this->travel(1)->minutes();
        $this->guardar($jefe, '02', $abierta)->assertOk();
        $this->travelBack();

        $this->guardar($sst, '03', $abierta)->assertOk();
        $this->assertDatabaseHas('inspection_format_equipment', ['id' => $this->fixture['format'], 'version' => '03']);
    }

    public function test_la_respuesta_trae_la_nueva_version_y_sin_version_cargada_funciona_como_antes(): void
    {
        $sst = $this->usuarioConRol('SST', 'sst@mantia.test');

        $respuesta = $this->guardar($sst, '05', null)->assertOk();
        $this->assertNotNull($respuesta->json('updated_at'));
    }

    public function test_dos_guardados_identicos_del_mismo_usuario_dejan_un_solo_registro(): void
    {
        $jefe = $this->usuarioConRol('Jefe de mina', 'jefe@mantia.test');

        $this->guardar($jefe, '07', null)->assertOk();
        $this->guardar($jefe, '07', null)->assertOk();

        $this->assertSame(1, ActivityLog::where('auditable_type', InspectionFormatEquipment::class)
            ->where('auditable_id', (string) $this->fixture['format'])
            ->where('action', 'updated')
            ->count());
    }

    public function test_la_prioridad_sale_de_la_configuracion(): void
    {
        $this->assertGreaterThan(
            \App\Services\PrioridadEdicion::nivelDeRol('Jefe de mina'),
            \App\Services\PrioridadEdicion::nivelDeRol('Superadministrador')
        );
        $this->assertGreaterThan(
            \App\Services\PrioridadEdicion::nivelDeRol('Visitante'),
            \App\Services\PrioridadEdicion::nivelDeRol('Almacenista') // no listado = Técnico
        );
    }

    private function crearFormato(): array
    {
        $categoria = DB::table('location_category')->insertGetId(['name' => 'Interior', 'description' => 'x', 'status' => 'active']);
        $ubicacion = DB::table('location')->insertGetId([
            'name' => 'Nivel 1', 'description' => 'x', 'status' => 'active', 'location_category_id' => $categoria,
        ]);
        $equipo = DB::table('equipment')->insertGetId([
            'code' => 'EQ-001', 'name' => 'Equipo de prueba', 'model' => 'M1', 'serial_number' => 'SN-001',
            'responsible' => 'Ana', 'status' => 'Activo', 'brand' => 'Marca', 'location_id' => $ubicacion, 'description' => 'x', 'plate' => 'PL-001', 'category' => 'NoConsumible',
        ]);
        $format = DB::table('inspection_format_equipment')->insertGetId([
            'equipment_id' => $equipo, 'code' => 'FORM-01', 'version' => '01', 'is_active' => true,
        ]);
        $section = DB::table('inspection_section_equipment')->insertGetId([
            'format_id' => $format, 'title' => 'Estado', 'position' => 1, 'mode' => 'daily',
            'options' => json_encode(['B', 'M']), 'has_observation' => false,
        ]);
        $question = DB::table('inspection_question_equipment')->insertGetId([
            'section_id' => $section, 'text' => 'Pregunta', 'position' => 1, 'is_active' => true,
        ]);

        return compact('format', 'section', 'question');
    }
}
