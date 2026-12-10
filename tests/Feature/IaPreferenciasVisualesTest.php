<?php

namespace Tests\Feature;

use App\Models\ActivityLog;
use App\Models\User;
use App\Services\Ai\AiTools;
use Database\Seeders\RoleAndAdminSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** Función 5: MANTIA IA cambia las preferencias visuales del usuario (sin tocar la base de datos). */
class IaPreferenciasVisualesTest extends TestCase
{
    use RefreshDatabase;

    private User $usuario;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleAndAdminSeeder::class);

        $this->usuario = User::forceCreate([
            'name' => 'Ana', 'last_name' => 'Prueba', 'email' => 'ana@mantia.test',
            'password' => Hash::make('Segura123'), 'status' => 'approved', 'is_active' => true,
        ]);
        $this->usuario->assignRole('Visitante');
    }

    public function test_la_herramienta_esta_disponible_para_cualquier_usuario(): void
    {
        $nombres = array_column(app(AiTools::class)->definitions($this->usuario), 'name');

        $this->assertContains('cambiar_preferencias_visuales', $nombres);
    }

    public function test_devuelve_accion_cliente_solo_con_valores_permitidos(): void
    {
        $tools = app(AiTools::class);
        $resultado = $tools->execute('cambiar_preferencias_visuales', [
            'tema' => 'oscuro',
            'tamano_letra' => 'gigante',      // no permitido: se ignora
            'alto_contraste' => 'true',       // texto "true": se acepta como booleano
            'reducir_animaciones' => true,
            'color' => 'rojo',                // parámetro desconocido: se ignora
        ], $this->usuario);

        $this->assertSame([
            'tipo' => 'preferencias_visuales',
            'preferencias' => ['tema' => 'oscuro', 'alto_contraste' => true, 'reducir_animaciones' => true],
        ], $tools->accionCliente());
        $this->assertSame('Listo, activé el modo oscuro, activé el alto contraste, quité las animaciones.', $resultado['confirmacion']);
        $this->assertSame(1, ActivityLog::where('action', 'preferencias_visuales')->count());
    }

    public function test_sin_valores_validos_no_hay_accion(): void
    {
        $tools = app(AiTools::class);
        $resultado = $tools->execute('cambiar_preferencias_visuales', ['tema' => 'morado'], $this->usuario);

        $this->assertArrayHasKey('error', $resultado);
        $this->assertNull($tools->accionCliente());
    }

    public function test_el_chat_entrega_accion_cliente_al_navegador(): void
    {
        config(['services.ai.provider' => 'gemini', 'services.gemini.key' => 'clave-de-prueba']);

        Http::fake([
            '*' => Http::sequence()
                ->push(['candidates' => [['content' => ['parts' => [
                    ['functionCall' => ['name' => 'cambiar_preferencias_visuales', 'args' => ['tema' => 'oscuro']]],
                ]]]]])
                ->push(['candidates' => [['content' => ['parts' => [['text' => 'Listo, activé el modo oscuro.']]]]]]),
        ]);

        $this->actingAs($this->usuario)->postJson('/api/ai/chat', ['mensaje' => 'pon modo oscuro'])
            ->assertOk()
            ->assertJsonPath('respuesta', 'Listo, activé el modo oscuro.')
            ->assertJsonPath('accion_cliente.tipo', 'preferencias_visuales')
            ->assertJsonPath('accion_cliente.preferencias.tema', 'oscuro');
    }

    public function test_restablecer_vuelve_a_lo_normal(): void
    {
        $tools = app(AiTools::class);
        $resultado = $tools->execute('cambiar_preferencias_visuales', ['restablecer' => true], $this->usuario);

        $this->assertSame(['restablecer' => true], $tools->accionCliente()['preferencias']);
        $this->assertSame('Listo, volví a la apariencia normal.', $resultado['confirmacion']);
    }
}
