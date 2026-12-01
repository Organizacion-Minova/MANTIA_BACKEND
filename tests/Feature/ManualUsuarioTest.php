<?php

namespace Tests\Feature;

use App\Models\User;
use Database\Seeders\RoleAndAdminSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/** El manual solo entrega las secciones, pasos e imágenes que permite el rol de cada usuario. */
class ManualUsuarioTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleAndAdminSeeder::class);
    }

    private function usuario(string $rol): User
    {
        $user = User::forceCreate([
            'name' => 'Prueba',
            'last_name' => 'Manual',
            'email' => uniqid() . '@mantia.test',
            'password' => Hash::make('Segura123'),
            'status' => 'approved',
            'is_active' => true,
        ]);
        $user->assignRole($rol);

        return $user;
    }

    private function manual(): array
    {
        return $this->getJson('/api/manual')->assertOk()->json('capitulos');
    }

    private function seccion(array $capitulos, string $id): ?array
    {
        return collect($capitulos)->flatMap(fn ($c) => [$c, ...$c['secciones']])->firstWhere('id', $id);
    }

    private function texto(?array $seccion): string
    {
        return json_encode($seccion, JSON_UNESCAPED_UNICODE);
    }

    public static function roles(): array
    {
        $todo = ['1', '2', '3', '4', '5', '6', '7', '8', '9', '10', '11', '12', '13', '14', 'A', 'B'];

        return [
            'Superadministrador' => ['Superadministrador', $todo],
            'Jefe de mina' => ['Jefe de mina', $todo],
            'SST' => ['SST', ['1', '2', '3', '4', '6', '7', '8', '9', '10', '11', '12', '13', '14', 'B']],
            'Mantenimiento' => ['Mantenimiento', ['1', '2', '3', '4', '7', '8', '11', '12', '13', '14', 'B']],
            'Operario mantenimiento' => ['Operario mantenimiento', ['1', '2', '3', '4', '7', '8', '11', '12', '13', '14', 'B']],
            'Operario gases' => ['Operario gases', ['1', '2', '3', '4', '10', '13', '14', 'B']],
            'Almacenista' => ['Almacenista', ['1', '2', '3', '4', '6', '13', '14', 'B']],
            'Visitante' => ['Visitante', ['1', '2', '3', '4', '6', '7', '8', '13', '14', 'B']],
        ];
    }

    #[DataProvider('roles')]
    public function test_cada_rol_recibe_solo_sus_capitulos(string $rol, array $esperados): void
    {
        $this->actingAs($this->usuario($rol));

        $this->assertSame($esperados, array_column($this->manual(), 'id'));
    }

    public function test_sin_sesion_solo_se_entrega_la_parte_publica(): void
    {
        $this->assertSame(['1', '2', '14'], array_column($this->manual(), 'id'));
        $this->get('/api/manual/imagenes/s2-2-1.jpg')->assertOk();
        $this->getJson('/api/manual/imagenes/s5-2-1.jpg')->assertNotFound();
        $this->getJson('/api/manual/pdf')->assertUnauthorized();
    }

    public function test_quien_solo_consulta_no_recibe_los_pasos_de_crear_editar_ni_eliminar(): void
    {
        $this->actingAs($this->usuario('Visitante'));
        $seccion = $this->seccion($this->manual(), '6.1');

        $this->assertSame(['Ver'], $seccion['acciones']);
        $this->assertTrue($seccion['parcial']);
        $this->assertStringContainsString('Buscar', $this->texto($seccion));
        $this->assertStringNotContainsString('Nueva Herramienta', $this->texto($seccion));
        $this->assertStringNotContainsString('Editar herramienta', $this->texto($seccion));
        $this->assertStringNotContainsString('Eliminar herramienta', $this->texto($seccion));
    }

    public function test_quien_administra_el_modulo_recibe_todos_los_pasos(): void
    {
        $this->actingAs($this->usuario('Almacenista'));
        $seccion = $this->seccion($this->manual(), '6.1');

        $this->assertSame(['Ver', 'Crear', 'Editar', 'Eliminar'], $seccion['acciones']);
        $this->assertFalse($seccion['parcial']);
        $this->assertStringContainsString('Nueva Herramienta', $this->texto($seccion));
    }

    public function test_las_imagenes_de_secciones_ajenas_no_se_entregan(): void
    {
        $this->actingAs($this->usuario('Almacenista'));

        $this->get('/api/manual/imagenes/s6-1-1.jpg')->assertOk()->assertHeader('Content-Type', 'image/jpeg');
        $this->getJson('/api/manual/imagenes/s5-2-1.jpg')->assertNotFound();
        $this->getJson('/api/manual/imagenes/s10-2-1.jpg')->assertNotFound();
        $this->getJson('/api/manual/imagenes/manual.json')->assertNotFound();
    }

    public function test_el_operario_llena_inspecciones_pero_no_ve_el_constructor(): void
    {
        $this->actingAs($this->usuario('Operario mantenimiento'));
        $capitulos = $this->manual();

        $this->assertNotNull($this->seccion($capitulos, '11.5'));
        $this->assertNotNull($this->seccion($capitulos, '12.3'));
        $this->assertNull($this->seccion($capitulos, '11.4'));
        $this->assertNull($this->seccion($capitulos, '12.2'));
    }

    public function test_el_jefe_de_mina_ve_el_historial_pero_no_revertir_ni_pruebas(): void
    {
        $this->actingAs($this->usuario('Jefe de mina'));
        $texto = $this->texto($this->seccion($this->manual(), '5'));

        $this->assertStringContainsString('Historial de cambios', $texto);
        $this->assertStringNotContainsString('Revertir', $texto);
        $this->assertStringNotContainsString('Correr pruebas', $texto);
    }

    public function test_el_superadministrador_ve_revertir_y_pruebas(): void
    {
        $this->actingAs($this->usuario('Superadministrador'));

        $this->assertStringContainsString('Revertir', $this->texto($this->seccion($this->manual(), '5')));
        $this->assertStringContainsString('Correr pruebas', $this->texto($this->seccion($this->manual(), '5')));
    }

    public function test_un_rol_nuevo_ve_lo_que_marquen_sus_permisos(): void
    {
        Role::create(['name' => 'Supervisor', 'guard_name' => 'web', 'is_active' => true])
            ->givePermissionTo('gas-measurements.view');
        $this->actingAs($this->usuario('Supervisor'));
        $capitulos = $this->manual();

        $this->assertSame(['Ver'], $this->seccion($capitulos, '10.1')['acciones']);
        $this->assertNull($this->seccion($capitulos, '6.1'));
        $this->assertNull($this->seccion($capitulos, '5'));
    }

    public function test_una_cuenta_desactivada_no_recibe_el_manual_interno(): void
    {
        $user = $this->usuario('Jefe de mina');
        $user->forceFill(['is_active' => false, 'status' => 'inactive'])->save();
        $this->actingAs($user);

        $this->getJson('/api/manual')->assertUnauthorized();
    }

    public function test_el_pdf_se_genera_para_el_usuario(): void
    {
        $this->actingAs($this->usuario('Operario gases'));

        $respuesta = $this->get('/api/manual/pdf')->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->assertStringStartsWith('%PDF', $respuesta->getContent());
    }

    public function test_el_manual_no_tiene_imagenes_perdidas_ni_permisos_inexistentes(): void
    {
        $json = file_get_contents(resource_path('manual/manual.json'));
        $permisos = Permission::pluck('name')->all();

        preg_match_all('/"archivo": "([^"]+)"/', $json, $imagenes);
        $this->assertNotEmpty($imagenes[1]);
        foreach ($imagenes[1] as $archivo) {
            $this->assertFileExists(resource_path("manual/imagenes/{$archivo}"));
        }

        preg_match_all('/"acceso": "([^"]+)"/', $json, $reglas);
        foreach (array_unique($reglas[1]) as $regla) {
            if (in_array($regla, ['publico', 'sesion'], true) || str_starts_with($regla, 'rol:')) {
                continue;
            }
            foreach (explode('|', $regla) as $permiso) {
                $this->assertContains($permiso, $permisos);
            }
        }
    }
}
