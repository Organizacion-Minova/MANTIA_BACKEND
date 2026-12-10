<?php

namespace Tests\Feature;

use App\Models\ActivityLog;
use App\Models\User;
use App\Notifications\AlertaSistema;
use App\Services\LimiteSolicitudes;
use Database\Seeders\RoleAndAdminSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

/** Función 3: máximo 10 solicitudes pendientes y 100 por día. */
class LimiteSolicitudesTest extends TestCase
{
    use RefreshDatabase;

    private const LETRAS = 'abcdefghijklmnopqrstuvwxyz';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleAndAdminSeeder::class);
        Notification::fake();
        // El límite por IP de /register (10 cada 10 minutos) no es lo que se prueba aquí
        $this->withoutMiddleware(ThrottleRequests::class);
        config(['mantia.solicitudes.max_pendientes' => 10, 'mantia.solicitudes.max_diarias' => 100]);
    }

    private function registrar(int $n)
    {
        return $this->postJson('/api/register', [
            'name' => 'Persona ' . self::LETRAS[$n % 26] . self::LETRAS[intdiv($n, 26) % 26],
            'last_name' => 'Prueba',
            'email' => "persona{$n}@correo.com",
            'password' => 'Segura123',
            'password_confirmation' => 'Segura123',
            'document_type' => 'CC',
            'document_number' => (string) (10203000 + $n),
        ]);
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

    public function test_la_solicitud_11_elimina_la_pendiente_mas_antigua(): void
    {
        for ($i = 1; $i <= 10; $i++) {
            $this->travel(1)->minutes();
            $this->registrar($i)->assertCreated();
        }

        $this->travel(1)->minutes();
        $this->registrar(11)->assertCreated();

        $this->assertSame(10, User::where('status', 'pending')->count());
        $this->assertDatabaseMissing('users', ['email' => 'persona1@correo.com']);
        $this->assertDatabaseHas('users', ['email' => 'persona11@correo.com']);

        $log = ActivityLog::where('action', 'solicitud_eliminada_limite')->sole();
        $this->assertStringStartsWith('Solicitud eliminada automáticamente por límite (10)', $log->description);
    }

    public function test_la_solicitud_101_del_dia_responde_429_y_cuenta_las_eliminadas(): void
    {
        $super = $this->usuarioConRol('Superadministrador', 'super@mantia.test');

        Cache::put(LimiteSolicitudes::claveDelDia(), 99, now()->addDay());

        // La número 100 entra y bloquea: avisa a los Superadministradores
        $this->registrar(1)->assertCreated();
        $this->assertTrue(LimiteSolicitudes::bloqueado());
        Notification::assertSentTo($super, AlertaSistema::class,
            fn (AlertaSistema $alerta) => $alerta->mensaje === 'Se bloquearon los registros: 100 solicitudes hoy.');

        $this->registrar(2)
            ->assertStatus(429)
            ->assertJsonPath('message', 'Se alcanzó el límite de solicitudes de hoy. Intenta mañana.');
        $this->assertDatabaseMissing('users', ['email' => 'persona2@correo.com']);
    }

    public function test_el_contador_cuenta_cada_solicitud_incluidas_las_eliminadas(): void
    {
        for ($i = 1; $i <= 12; $i++) {
            $this->registrar($i)->assertCreated();
        }

        $this->assertSame(12, LimiteSolicitudes::conteoHoy());
        $this->assertSame(10, User::where('status', 'pending')->count());
    }

    public function test_la_pantalla_de_solicitudes_trae_el_contador(): void
    {
        $jefe = $this->usuarioConRol('Jefe de mina', 'jefe@mantia.test');
        $this->registrar(1)->assertCreated();

        $this->actingAs($jefe)->getJson('/api/admin/requests')
            ->assertOk()
            ->assertJsonPath('contador.hoy', 1)
            ->assertJsonPath('contador.maximo', 100)
            ->assertJsonPath('contador.bloqueado', false);
    }

    public function test_solo_el_superadministrador_reactiva_los_registros(): void
    {
        $super = $this->usuarioConRol('Superadministrador', 'super@mantia.test');
        $jefe = $this->usuarioConRol('Jefe de mina', 'jefe@mantia.test');
        Cache::put(LimiteSolicitudes::claveDelDia(), 100, now()->addDay());

        $this->actingAs($jefe)->postJson('/api/admin/solicitudes/reactivar')->assertForbidden();
        $this->assertTrue(LimiteSolicitudes::bloqueado());

        $this->actingAs($super)->postJson('/api/admin/solicitudes/reactivar')
            ->assertOk()
            ->assertJsonPath('contador.hoy', 0)
            ->assertJsonPath('contador.bloqueado', false);

        $this->assertSame(1, ActivityLog::where('action', 'solicitudes_reactivadas')->count());

        auth()->forgetGuards();
        $this->registrar(5)->assertCreated();
    }

    public function test_los_limites_salen_de_la_configuracion(): void
    {
        config(['mantia.solicitudes.max_pendientes' => 2, 'mantia.solicitudes.max_diarias' => 3]);

        $this->registrar(1)->assertCreated();
        $this->registrar(2)->assertCreated();
        $this->registrar(3)->assertCreated();
        $this->assertSame(2, User::where('status', 'pending')->count());

        $this->registrar(4)->assertStatus(429);
    }
}
