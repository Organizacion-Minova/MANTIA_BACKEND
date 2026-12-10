<?php

namespace Tests\Feature;

use App\Models\Recordatorio;
use App\Models\User;
use App\Services\Ai\AiTools;
use Database\Seeders\RoleAndAdminSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** Función 6: MANTIA IA programa recordatorios que llegan como alerta a su hora. */
class RecordatoriosTest extends TestCase
{
    use RefreshDatabase;

    private User $usuario;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleAndAdminSeeder::class);

        // 10:00 a. m. en Colombia (15:00 UTC)
        $this->travelTo(Carbon::parse('2026-12-10 10:00:00', 'America/Bogota'));

        $this->usuario = $this->crearUsuario('ana@mantia.test');
    }

    private function crearUsuario(string $correo): User
    {
        $user = User::forceCreate([
            'name' => 'Ana', 'last_name' => 'Prueba', 'email' => $correo,
            'password' => Hash::make('Segura123'), 'status' => 'approved', 'is_active' => true,
        ]);
        $user->assignRole('Operario gases');

        return $user;
    }

    private function programar(array $datos, ?User $user = null): array
    {
        return app(AiTools::class)->execute('programar_recordatorio', $datos, $user ?? $this->usuario);
    }

    public function test_programa_un_recordatorio_en_hora_de_colombia(): void
    {
        $resultado = $this->programar(['titulo' => 'Hacer la medición de gas', 'tipo' => 'medicion_gas', 'programado_para' => '2026-12-10T15:00:00']);

        $this->assertSame('programado', $resultado['estado']);
        $this->assertSame('Listo, te recordaré hacer la medición de gas hoy a las 3:00 p. m. Lo puedes ver en Alertas.', $resultado['confirmacion']);

        $recordatorio = Recordatorio::sole();
        $this->assertSame('/gases', $recordatorio->enlace);
        $this->assertSame('pendiente', $recordatorio->estado);
        // 3:00 p. m. de Colombia = 20:00 UTC
        $this->assertSame('2026-12-10 20:00:00', $recordatorio->programado_para->utc()->format('Y-m-d H:i:s'));
    }

    public function test_rechaza_horas_pasadas_lejanas_y_mas_de_20_pendientes(): void
    {
        $this->assertSame('Esa hora ya pasó. Dime una hora que todavía no haya llegado.',
            $this->programar(['titulo' => 'X', 'tipo' => 'general', 'programado_para' => '2026-12-10T09:00:00'])['error']);

        $this->assertStringContainsString('próximos 30 días',
            $this->programar(['titulo' => 'X', 'tipo' => 'general', 'programado_para' => '2027-01-20T09:00:00'])['error']);

        for ($i = 0; $i < 20; $i++) {
            $this->programar(['titulo' => "Tarea {$i}", 'tipo' => 'general', 'programado_para' => '2026-12-11T08:00:00']);
        }
        $this->assertStringContainsString('20 recordatorios pendientes',
            $this->programar(['titulo' => 'Otra', 'tipo' => 'general', 'programado_para' => '2026-12-11T08:00:00'])['error']);

        $this->assertSame(20, Recordatorio::count());
    }

    public function test_listar_y_cancelar_solo_los_propios(): void
    {
        $otro = $this->crearUsuario('otro@mantia.test');
        $this->programar(['titulo' => 'Revisar el compresor', 'tipo' => 'inspeccion', 'programado_para' => '2026-12-11T08:00:00']);
        $ajeno = Recordatorio::create([
            'user_id' => $otro->id, 'titulo' => 'Ajeno', 'tipo' => 'general', 'enlace' => '/alerts',
            'programado_para' => now()->addHour(), 'estado' => 'pendiente',
        ]);

        $respuesta = $this->actingAs($this->usuario)->getJson('/api/recordatorios')->assertOk();
        $this->assertCount(1, $respuesta->json('recordatorios'));
        $this->assertSame('Revisar el compresor', $respuesta->json('recordatorios.0.titulo'));
        $this->assertSame('/inspections/equipment', $respuesta->json('recordatorios.0.enlace'));

        $this->actingAs($this->usuario)->deleteJson("/api/recordatorios/{$ajeno->id}")->assertNotFound();
        $this->assertSame('pendiente', $ajeno->fresh()->estado);

        $propio = Recordatorio::where('user_id', $this->usuario->id)->sole();
        $this->actingAs($this->usuario)->deleteJson("/api/recordatorios/{$propio->id}")->assertOk();
        $this->assertSame('cancelado', $propio->fresh()->estado);

        $this->actingAs($this->usuario)->getJson('/api/recordatorios')->assertJsonCount(0, 'recordatorios');
    }

    public function test_el_comando_envia_la_alerta_una_sola_vez_cuando_llega_la_hora(): void
    {
        $this->programar(['titulo' => 'Registrar un usuario', 'tipo' => 'registro_usuario', 'programado_para' => '2026-12-10T10:30:00']);

        $this->artisan('recordatorios:enviar')->assertSuccessful();
        $this->assertSame(0, $this->usuario->notifications()->count());

        $this->travel(31)->minutes();
        $this->artisan('recordatorios:enviar')->assertSuccessful();
        $this->artisan('recordatorios:enviar')->assertSuccessful();

        $this->assertSame(1, $this->usuario->notifications()->count());
        $datos = $this->usuario->notifications()->first()->data;
        $this->assertSame('recordatorio', $datos['tipo']);
        $this->assertSame('Recordatorio: Registrar un usuario', $datos['mensaje']);
        $this->assertSame('/admin/usuarios', $datos['enlace']);
        $this->assertSame('enviado', Recordatorio::sole()->estado);
    }

    public function test_al_pedir_la_lista_se_envian_los_que_ya_llegaron_a_cero(): void
    {
        $this->programar(['titulo' => 'Medir gases', 'tipo' => 'medicion_gas', 'programado_para' => '2026-12-10T10:01:00']);
        $this->travel(2)->minutes();

        $this->actingAs($this->usuario)->getJson('/api/recordatorios')
            ->assertOk()
            ->assertJsonPath('enviados', 1)
            ->assertJsonCount(0, 'recordatorios');

        $this->assertSame(1, $this->usuario->notifications()->count());
    }

    public function test_el_chat_confirma_y_devuelve_el_recordatorio(): void
    {
        config(['services.ai.provider' => 'gemini', 'services.gemini.key' => 'clave-de-prueba']);

        Http::fake([
            '*' => Http::sequence()
                ->push(['candidates' => [['content' => ['parts' => [
                    ['functionCall' => ['name' => 'programar_recordatorio', 'args' => [
                        'titulo' => 'Hacer la medición de gas', 'tipo' => 'medicion_gas', 'programado_para' => '2026-12-10T15:00:00-05:00',
                    ]]],
                ]]]]])
                ->push(['candidates' => [['content' => ['parts' => [['text' => 'Listo, te recordaré hacer la medición de gas hoy a las 3:00 p. m. Lo puedes ver en Alertas.']]]]]]),
        ]);

        $this->actingAs($this->usuario)->postJson('/api/ai/chat', ['mensaje' => 'recuérdame hacer una medición de gas a las 3 pm'])
            ->assertOk()
            ->assertJsonPath('recordatorios.0.titulo', 'Hacer la medición de gas')
            ->assertJsonPath('recordatorios.0.hora_texto', 'hoy a las 3:00 p. m.');

        $this->assertSame(1, Recordatorio::count());
    }
}
