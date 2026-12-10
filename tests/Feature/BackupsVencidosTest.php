<?php

namespace Tests\Feature;

use App\Models\ActivityLog;
use App\Models\User;
use Database\Seeders\RoleAndAdminSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** Función 1: las copias de seguridad vencen a los N días (config/mantia.php). */
class BackupsVencidosTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleAndAdminSeeder::class);
        config(['services.backups.admin_key' => 'ClaveInterna2026', 'mantia.backups.dias_vigencia' => 15]);
        Storage::fake('local');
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

    private function crearCopia(User $user): string
    {
        $respuesta = $this->actingAs($user)->postJson('/api/admin/backups', ['password' => 'Segura123'])->assertCreated();

        return $respuesta->json('backup.archivo');
    }

    public function test_el_listado_indica_si_vencio_y_los_dias_restantes(): void
    {
        $super = $this->usuarioConRol('Superadministrador', 'super@mantia.test');
        $this->crearCopia($super);

        $this->actingAs($super)->getJson('/api/admin/backups')
            ->assertOk()
            ->assertJsonPath('backups.0.vencido', false)
            ->assertJsonPath('backups.0.dias_restantes', 15);

        $this->travel(16)->days();

        $this->actingAs($super)->getJson('/api/admin/backups')
            ->assertOk()
            ->assertJsonPath('backups.0.vencido', true)
            ->assertJsonPath('backups.0.dias_restantes', 0);
    }

    public function test_restaurar_una_copia_vencida_responde_422(): void
    {
        $super = $this->usuarioConRol('Superadministrador', 'super@mantia.test');
        $archivo = $this->crearCopia($super);

        $this->travel(16)->days();

        $this->actingAs($super)->postJson("/api/admin/backups/{$archivo}/restore", ['clave_admin' => 'ClaveInterna2026'])
            ->assertStatus(422)
            ->assertJsonPath('message', 'Este backup venció (más de 15 días) y ya no se puede restaurar. Elimínalo y crea uno nuevo.');

        // No se borra sola: el usuario decide
        Storage::disk('local')->assertExists("backups/{$archivo}");
    }

    public function test_los_dias_de_vigencia_salen_de_la_configuracion(): void
    {
        config(['mantia.backups.dias_vigencia' => 3]);
        $super = $this->usuarioConRol('Superadministrador', 'super@mantia.test');
        $this->crearCopia($super);

        $this->actingAs($super)->getJson('/api/admin/backups')->assertJsonPath('backups.0.dias_restantes', 3);

        $this->travel(4)->days();
        $this->actingAs($super)->getJson('/api/admin/backups')->assertJsonPath('backups.0.vencido', true);
    }

    public function test_el_comando_avisa_una_sola_vez_por_dia_a_los_superadministradores(): void
    {
        $super = $this->usuarioConRol('Superadministrador', 'super@mantia.test');
        $jefe = $this->usuarioConRol('Jefe de mina', 'jefe@mantia.test');
        $this->crearCopia($super);

        $this->travel(16)->days();

        $this->artisan('backups:revisar-vencidos')->assertSuccessful();
        $this->artisan('backups:revisar-vencidos')->assertSuccessful();

        $this->assertSame(1, $super->notifications()->count());
        $this->assertSame(0, $jefe->notifications()->count());

        $datos = $super->notifications()->first()->data;
        $this->assertSame('Tienes 1 backup(s) vencido(s). Elimínalos desde Backups.', $datos['mensaje']);
        $this->assertSame('warning', $datos['nivel']);
        $this->assertSame('/admin/copias-seguridad', $datos['enlace']);
        $this->assertSame(1, ActivityLog::where('action', 'backups_vencidos_avisados')->count());

        // Al día siguiente vuelve a avisar
        $this->travel(1)->days();
        $this->artisan('backups:revisar-vencidos')->assertSuccessful();
        $this->assertSame(2, $super->notifications()->count());
    }

    public function test_sin_copias_vencidas_no_avisa(): void
    {
        $super = $this->usuarioConRol('Superadministrador', 'super@mantia.test');
        $this->crearCopia($super);

        $this->artisan('backups:revisar-vencidos')->assertSuccessful();

        $this->assertSame(0, $super->notifications()->count());
    }
}
