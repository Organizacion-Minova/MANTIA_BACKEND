<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\Ai\AiTools;
use App\Services\MantenimientoPredictivo;
use Database\Seeders\RoleAndAdminSeeder;
use Database\Seeders\UsuariosPruebaSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** Usuarios de prueba y mantenimiento predictivo. */
class FuncionesInnovadorasTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleAndAdminSeeder::class);
        Storage::fake('local');
    }

    private function usuario(string $rol, string $correo): User
    {
        $user = User::forceCreate([
            'name' => 'Ana', 'last_name' => 'Prueba', 'email' => $correo,
            'password' => Hash::make('Segura123'), 'status' => 'approved', 'is_active' => true,
        ]);
        $user->assignRole($rol);

        return $user;
    }

    private function crearMaquina(string $codigo, string $estado = 'Activo'): int
    {
        $categoria = DB::table('location_category')->value('id')
            ?? DB::table('location_category')->insertGetId(['name' => 'Mina', 'description' => 'Prueba']);
        $ubicacion = DB::table('location')->insertGetId(['name' => "Túnel {$codigo}", 'description' => 'Prueba', 'status' => 'active', 'location_category_id' => $categoria]);

        $categoriaMaquina = DB::table('machine_category')->value('id')
            ?? DB::table('machine_category')->insertGetId(['name' => 'Bombas', 'description' => 'Prueba', 'status' => 'active']);

        return DB::table('machine')->insertGetId([
            'machine_category_id' => $categoriaMaquina,
            'code' => $codigo, 'name' => "Bomba {$codigo}", 'status' => $estado, 'location_id' => $ubicacion,
            'model' => 'M1', 'serial_number' => "S-{$codigo}", 'responsible' => 'Técnicos', 'brand' => 'X', 'plate' => 'P1',
            'start_up_date' => '2024-01-01',
        ]);
    }

    // ---------------- Usuarios de prueba ----------------

    public function test_la_semilla_crea_varios_usuarios_por_rol_sin_duplicar(): void
    {
        $this->seed(UsuariosPruebaSeeder::class);
        $this->seed(UsuariosPruebaSeeder::class); // otra vez: no duplica

        foreach (['Jefe de mina', 'SST', 'Mantenimiento', 'Operario mantenimiento', 'Operario gases', 'Almacenista', 'Visitante'] as $rol) {
            $this->assertGreaterThanOrEqual(2, User::role($rol)->where('email', 'like', '%@mantia.test')->count(), $rol);
        }
        $this->assertSame(20, User::where('email', 'like', '%@mantia.test')->count());
        $this->assertTrue(Hash::check(UsuariosPruebaSeeder::PASSWORD, User::where('email', 'andres.montoya@mantia.test')->value('password')));
        $this->assertFalse((bool) User::where('email', 'sofia.hoyos@mantia.test')->value('is_active'));
    }

    // ---------------- Mantenimiento predictivo ----------------

    public function test_el_riesgo_sube_con_mantenimiento_y_sin_inspecciones(): void
    {
        $this->crearMaquina('OK-1');
        $this->crearMaquina('MAL-1', 'Mantenimiento');

        $activos = collect(MantenimientoPredictivo::calcular());
        $mal = $activos->firstWhere('codigo', 'MAL-1');
        $bien = $activos->firstWhere('codigo', 'OK-1');

        $this->assertGreaterThan($bien['riesgo'], $mal['riesgo']);
        $this->assertContains('Está en mantenimiento.', $mal['razones']);
        $this->assertContains('Nunca se ha inspeccionado.', $bien['razones']);
        $this->assertSame('MAL-1', $activos->first()['codigo']);
    }

    public function test_la_ia_consulta_el_predictivo_solo_con_permiso(): void
    {
        $this->crearMaquina('MAL-2', 'Mantenimiento');
        $tools = app(AiTools::class);

        $resultado = $tools->execute('mantenimiento_predictivo', ['nivel' => 'medio'], $this->usuario('Mantenimiento', 'mant@mantia.test'));
        $this->assertSame('MAL-2', $resultado['activos'][0]['codigo']);

        $sinPermiso = $tools->execute('mantenimiento_predictivo', [], $this->usuario('Operario gases', 'gas@mantia.test'));
        $this->assertArrayHasKey('error', $sinPermiso);

        $this->actingAs($this->usuario('Visitante', 'v2@mantia.test'))->getJson('/api/mantenimiento-predictivo')->assertOk();
    }


}
