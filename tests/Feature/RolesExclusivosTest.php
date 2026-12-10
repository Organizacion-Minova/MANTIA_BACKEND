<?php

namespace Tests\Feature;

use App\Models\User;
use App\Support\SoloRespuestasNuevas;
use Database\Seeders\RoleAndAdminSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Cada rol tiene EXACTAMENTE los permisos del manual (Anexo A "Roles y permisos"), ni uno más.
 * Si alguien cambia RoleAndAdminSeeder sin actualizar el manual, esta prueba avisa.
 */
class RolesExclusivosTest extends TestCase
{
    use RefreshDatabase;

    // Lo que se necesita para llenar formatos (listas de ubicaciones y categorías), sin ver sus pantallas
    private const CONSULTA = ['machine.view', 'equipment.view', 'location.view', 'location-category.view', 'machine-category.view'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleAndAdminSeeder::class);
    }

    private function permisosDe(string $rol): array
    {
        return Role::findByName($rol)->permissions->pluck('name')->sort()->values()->all();
    }

    private function crud(string $modulo, array $acciones = ['view', 'create', 'update', 'delete']): array
    {
        return array_map(fn ($a) => "{$modulo}.{$a}", $acciones);
    }

    private function usuario(string $rol): User
    {
        if ($existente = User::role($rol)->first()) {
            return $existente;
        }
        $user = User::forceCreate([
            'name' => 'Ana', 'last_name' => $rol, 'email' => str_replace(' ', '.', strtolower($rol)) . '@mantia.test',
            'password' => Hash::make('Segura123'), 'status' => 'approved', 'is_active' => true,
        ]);
        $user->assignRole($rol);

        return $user;
    }

    public function test_cada_rol_tiene_solo_los_permisos_del_manual(): void
    {
        $esperado = [
            'Superadministrador' => Permission::pluck('name')->all(),
            'Jefe de mina' => Permission::pluck('name')->all(),
            'SST' => Permission::pluck('name')->all(),
            'Mantenimiento' => array_merge($this->crud('daily-use'), $this->crud('inspection'), self::CONSULTA),
            'Operario mantenimiento' => array_merge($this->crud('daily-use', ['view', 'create']), $this->crud('inspection', ['view', 'create']), self::CONSULTA),
            'Operario gases' => array_merge($this->crud('gas-measurements', ['view', 'create', 'update']), ['location.view', 'location-category.view']),
            'Almacenista' => array_merge($this->crud('tool'), $this->crud('category-tools')),
            'Visitante' => array_merge(['tool.view', 'category-tools.view'], self::CONSULTA),
        ];

        foreach ($esperado as $rol => $permisos) {
            sort($permisos);
            $this->assertSame(array_values(array_unique($permisos)), $this->permisosDe($rol), "Permisos de {$rol}");
        }
    }

    public function test_cada_rol_entra_solo_a_sus_modulos(): void
    {
        $casos = [
            // [rol, método, ruta, código esperado]
            ['Operario gases', 'getJson', '/api/machines', 403],
            ['Operario gases', 'getJson', '/api/tools', 403],
            ['Operario gases', 'getJson', '/api/gas-measurements', 200],
            ['Almacenista', 'getJson', '/api/machines', 403],
            ['Almacenista', 'getJson', '/api/gas-measurements', 403],
            ['Almacenista', 'getJson', '/api/tools', 200],
            ['Mantenimiento', 'getJson', '/api/gas-measurements', 403],
            ['Mantenimiento', 'getJson', '/api/tools', 403],
            ['Mantenimiento', 'postJson', '/api/machines', 403],
            ['Operario mantenimiento', 'deleteJson', '/api/dailyuse/1', 403],
            ['Operario mantenimiento', 'putJson', '/api/dailyuse/1', 403],
            ['Operario mantenimiento', 'postJson', '/api/inspection-formats-machine', 403],
            ['Visitante', 'getJson', '/api/dailyuse', 403],
            ['Visitante', 'getJson', '/api/gas-measurements', 403],
            ['SST', 'getJson', '/api/admin/users', 403],
            ['Mantenimiento', 'getJson', '/api/admin/users', 403],
        ];

        foreach ($casos as [$rol, $metodo, $ruta, $codigo]) {
            $usuario = $this->usuario($rol);
            $this->actingAs($usuario)->{$metodo}($ruta, [])->assertStatus($codigo);
        }
    }

    public function test_solo_jefe_de_mina_y_sst_firman_la_medicion_de_gases(): void
    {
        $id = DB::table('gas_measurement')->insertGetId(['measurement_date' => '2026-12-01']);
        $firma = 'data:image/png;base64,iVBORw0KGgo=';

        $operario = $this->usuario('Operario gases');
        $this->actingAs($operario)->putJson("/api/gas-measurements/header/{$id}", ['chief_signature' => $firma])->assertForbidden();
        $this->actingAs($operario)->putJson("/api/gas-measurements/header/{$id}", ['sst_signature' => $firma])->assertForbidden();
        $this->actingAs($operario)->putJson("/api/gas-measurements/header/{$id}", ['measurement_time' => '08:30'])->assertOk();

        $this->actingAs($this->usuario('SST'))->putJson("/api/gas-measurements/header/{$id}", ['sst_signature' => $firma])->assertOk();
        $this->actingAs($this->usuario('SST'))->putJson("/api/gas-measurements/header/{$id}", ['chief_signature' => $firma])->assertForbidden();
        $this->actingAs($this->usuario('Jefe de mina'))->putJson("/api/gas-measurements/header/{$id}", ['chief_signature' => $firma])->assertOk();
    }

    public function test_el_operario_de_mantenimiento_agrega_respuestas_pero_no_cambia_las_guardadas(): void
    {
        $guardadas = collect([(object) ['question_id' => 7, 'day' => 1, 'value' => 'SI', 'observation' => null]]);

        $this->actingAs($this->usuario('Operario mantenimiento'));
        // Agregar el día 2 y dejar el día 1 igual: se permite
        SoloRespuestasNuevas::exigir($guardadas, [
            '7-1' => ['question_id' => 7, 'day' => 1, 'value' => 'SI'],
            '7-2' => ['question_id' => 7, 'day' => 2, 'value' => 'NO'],
        ]);

        // Cambiar el día 1: no
        try {
            SoloRespuestasNuevas::exigir($guardadas, ['7-1' => ['question_id' => 7, 'day' => 1, 'value' => 'NO']]);
            $this->fail('Debió rechazar el cambio');
        } catch (ValidationException $e) {
            $this->assertSame(SoloRespuestasNuevas::MENSAJE, $e->errors()['answers'][0]);
        }

        // Mantenimiento sí puede corregir
        $this->actingAs($this->usuario('Mantenimiento'));
        SoloRespuestasNuevas::exigir($guardadas, ['7-1' => ['question_id' => 7, 'day' => 1, 'value' => 'NO']]);
        $this->assertTrue(true);
    }
}
