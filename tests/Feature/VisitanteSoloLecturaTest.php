<?php

namespace Tests\Feature;

use App\Models\User;
use Database\Seeders\RoleAndAdminSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** El Visitante solo puede ver: cualquier intento de crear, editar o eliminar responde 403. */
class VisitanteSoloLecturaTest extends TestCase
{
    use RefreshDatabase;

    private User $visitante;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleAndAdminSeeder::class);

        $this->visitante = User::forceCreate([
            'name' => 'Vera', 'last_name' => 'Visitante', 'email' => 'visitante@mantia.test',
            'password' => Hash::make('Segura123'), 'status' => 'approved', 'is_active' => true,
        ]);
        $this->visitante->assignRole('Visitante');
    }

    public function test_el_visitante_solo_tiene_permisos_de_ver(): void
    {
        $permisos = $this->visitante->getAllPermissions()->pluck('name');

        $this->assertNotEmpty($permisos);
        foreach ($permisos as $permiso) {
            $this->assertStringEndsWith('.view', $permiso, "El Visitante no debería tener {$permiso}");
        }
    }

    public function test_el_visitante_puede_consultar(): void
    {
        $this->actingAs($this->visitante)->getJson('/api/machines')->assertOk();
        $this->actingAs($this->visitante)->getJson('/api/equipment')->assertOk();
        $this->actingAs($this->visitante)->getJson('/api/tools')->assertOk();
        $this->actingAs($this->visitante)->getJson('/api/location')->assertOk();
    }

    public static function accionesDeEscritura(): array
    {
        return [
            'crear máquina' => ['post', '/api/machines'],
            'editar máquina' => ['put', '/api/machines/1'],
            'eliminar máquina' => ['delete', '/api/machines/1'],
            'crear categoría de máquina' => ['post', '/api/machine-categories'],
            'crear equipo' => ['post', '/api/equipment'],
            'editar equipo' => ['put', '/api/equipment/1'],
            'eliminar equipo' => ['delete', '/api/equipment/1'],
            'crear herramienta' => ['post', '/api/tools'],
            'editar herramienta' => ['put', '/api/tools/1'],
            'eliminar herramienta' => ['delete', '/api/tools/1'],
            'crear categoría de herramienta' => ['post', '/api/category-tools'],
            'eliminar categoría de herramienta' => ['delete', '/api/category-tools/1'],
            'crear ubicación' => ['post', '/api/location'],
            'eliminar ubicación' => ['delete', '/api/location/1'],
            'crear categoría de ubicación' => ['post', '/api/location-category'],
            'agregar consumible a máquina' => ['post', '/api/machine-tools'],
            'crear inspección' => ['post', '/api/inspections'],
            'crear uso diario' => ['post', '/api/dailyuse'],
            'crear medición de gases' => ['post', '/api/gas-measurements'],
        ];
    }

    #[DataProvider('accionesDeEscritura')]
    public function test_el_visitante_no_puede_crear_editar_ni_eliminar(string $metodo, string $ruta): void
    {
        $this->actingAs($this->visitante)
            ->json($metodo, $ruta, [])
            ->assertForbidden();
    }
}
