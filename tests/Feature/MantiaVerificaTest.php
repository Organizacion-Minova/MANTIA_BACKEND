<?php

namespace Tests\Feature;

use App\Services\Verifica\MantiaVerifica;
use App\Services\Verifica\RetoMinero;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

/** MANTIA Verifica: casilla con prueba de trabajo + señales, y reto minero solo si hace falta. */
class MantiaVerificaTest extends TestCase
{
    use RefreshDatabase;

    private const PERSONA = ['movimientos' => 40, 'teclas' => 12, 'toques' => 0, 'tiempo_ms' => 6000, 'automatizado' => false, 'pantalla' => '1920x1080'];

    protected function setUp(): void
    {
        parent::setUp();
        config(['mantia.verifica.dificultad' => 10]); // rápido en las pruebas
    }

    private function nonce(string $semilla, int $dificultad): string
    {
        for ($n = 0; ; $n++) {
            if (MantiaVerifica::pruebaValida($semilla, (string) $n, $dificultad)) {
                return (string) $n;
            }
        }
    }

    private function resolver(array $senales = self::PERSONA, bool $confiable = true)
    {
        $desafio = $this->getJson('/api/verifica/desafio')->assertOk()->json();
        $peticion = $confiable
            ? $this->withCredentials()->withUnencryptedCookie(MantiaVerifica::COOKIE_DISPOSITIVO, MantiaVerifica::marcaDispositivo())
            : $this;

        return $peticion->postJson('/api/verifica/resolver', [
            'id' => $desafio['id'],
            'nonce' => $this->nonce($desafio['semilla'], $desafio['dificultad']),
            'senales' => $senales,
        ]);
    }

    public function test_una_persona_queda_verificada_sin_resolver_nada(): void
    {
        $token = $this->resolver()->assertOk()->assertJsonPath('estado', 'ok')->json('token');

        $this->assertStringStartsWith('mv_', $token);
        $this->assertTrue(MantiaVerifica::canjear($token));
        $this->assertFalse(MantiaVerifica::canjear($token), 'el token sirve una sola vez');
    }

    public function test_navegador_nuevo_o_incognito_pide_el_reto_minero(): void
    {
        $this->resolver(self::PERSONA, confiable: false)
            ->assertOk()->assertJsonPath('estado', 'reto')->assertJsonPath('motivo', 'navegador_nuevo');

        // Una marca alterada o vencida tampoco sirve
        $marca = MantiaVerifica::marcaDispositivo();
        $this->assertTrue(MantiaVerifica::dispositivoConfiable($marca));
        $this->assertFalse(MantiaVerifica::dispositivoConfiable(substr($marca, 0, -1) . (str_ends_with($marca, 'a') ? 'b' : 'a')));
        $this->travel(91)->days();
        $this->assertFalse(MantiaVerifica::dispositivoConfiable($marca));
    }

    public function test_sin_conexion_pide_el_reto_aunque_el_navegador_sea_conocido(): void
    {
        $this->resolver(['sin_conexion' => true] + self::PERSONA)
            ->assertOk()->assertJsonPath('estado', 'reto')->assertJsonPath('motivo', 'sin_conexion');
    }

    public function test_el_login_correcto_deja_el_navegador_de_confianza(): void
    {
        $this->seed(\Database\Seeders\RoleAndAdminSeeder::class);
        $user = \App\Models\User::forceCreate([
            'name' => 'Ana', 'last_name' => 'Prueba', 'email' => 'ana@mantia.test',
            'password' => \Illuminate\Support\Facades\Hash::make('Segura123'), 'status' => 'approved', 'is_active' => true,
        ]);
        $user->assignRole('SST');

        $respuesta = $this->withHeader('Referer', 'http://localhost:5173/login')
            ->postJson('/api/login', ['email' => 'ana@mantia.test', 'password' => 'Segura123']);
        $respuesta->assertOk();

        $cookie = collect($respuesta->headers->getCookies())->firstWhere(fn ($c) => $c->getName() === MantiaVerifica::COOKIE_DISPOSITIVO);
        $this->assertNotNull($cookie);
        $this->assertTrue($cookie->isHttpOnly());
        $this->assertTrue(MantiaVerifica::dispositivoConfiable($cookie->getValue()));
    }

    public function test_una_prueba_falsa_o_repetida_no_pasa(): void
    {
        $desafio = $this->getJson('/api/verifica/desafio')->json();
        $bueno = $this->nonce($desafio['semilla'], $desafio['dificultad']);
        $malo = (string) ((int) $bueno + 1);
        while (MantiaVerifica::pruebaValida($desafio['semilla'], $malo, $desafio['dificultad'])) {
            $malo = (string) ((int) $malo + 1);
        }

        $this->postJson('/api/verifica/resolver', ['id' => $desafio['id'], 'nonce' => $malo, 'senales' => self::PERSONA])->assertStatus(422);
        // El desafío ya se gastó, aunque ahora llegue la prueba correcta
        $this->postJson('/api/verifica/resolver', ['id' => $desafio['id'], 'nonce' => $bueno, 'senales' => self::PERSONA])
            ->assertStatus(422)->assertJsonPath('message', 'La verificación venció. Marca la casilla otra vez.');
    }

    private const ROBOT = ['movimientos' => 0, 'teclas' => 0, 'toques' => 0, 'tiempo_ms' => 300, 'automatizado' => true, 'pantalla' => ''];

    public function test_un_robot_recibe_el_reto_minero_sin_la_respuesta(): void
    {
        $reto = $this->resolver(self::ROBOT)->assertOk()->assertJsonPath('estado', 'reto')->json('reto');

        $this->assertContains($reto['tipo'], ['arrastrar', 'elegir']);
        $this->assertArrayNotHasKey('correcta', $reto);
        $this->assertArrayNotHasKey('x', $reto);
    }

    public function test_elegir_la_herramienta_correcta_entrega_el_token(): void
    {
        $reto = RetoMinero::crear('elegir');
        $correcta = Cache::get("verifica:reto:{$reto['id']}")['correcta'];
        $this->assertCount(4, $reto['opciones']);
        $this->assertContains($correcta, array_column($reto['opciones'], 'id'));

        $this->postJson('/api/verifica/reto', ['reto_id' => $reto['id'], 'opcion' => $correcta])
            ->assertOk()->assertJsonPath('estado', 'ok');

        // Una opción equivocada no pasa, y el reto se gasta al primer intento
        $otro = RetoMinero::crear('elegir');
        $mala = collect($otro['opciones'])->pluck('id')->first(fn ($id) => $id !== Cache::get("verifica:reto:{$otro['id']}")['correcta']);
        $this->postJson('/api/verifica/reto', ['reto_id' => $otro['id'], 'opcion' => $mala])->assertStatus(422);
        $this->postJson('/api/verifica/reto', ['reto_id' => $otro['id'], 'opcion' => $mala])->assertStatus(422);
    }

    public function test_arrastrar_el_casco_exige_soltarlo_en_el_minero_y_moverlo_a_mano(): void
    {
        $camino = fn ($x, $y) => [[40, 80, 0], [90, 85, 90], [150, 80, 180], [$x - 10, $y + 4, 260], [$x, $y, 330]];

        $reto = RetoMinero::crear('arrastrar');
        ['x' => $x, 'y' => $y] = Cache::get("verifica:reto:{$reto['id']}");
        $this->postJson('/api/verifica/reto', ['reto_id' => $reto['id'], 'x' => $x + 5, 'y' => $y - 5, 'trayectoria' => $camino($x, $y)])
            ->assertOk()->assertJsonPath('estado', 'ok');

        // Lejos del minero
        $reto = RetoMinero::crear('arrastrar');
        ['x' => $x, 'y' => $y] = Cache::get("verifica:reto:{$reto['id']}");
        $this->postJson('/api/verifica/reto', ['reto_id' => $reto['id'], 'x' => 10, 'y' => 10, 'trayectoria' => $camino(10, 10)])->assertStatus(422);

        // En el lugar correcto pero "teletransportado" (sin recorrido)
        $reto = RetoMinero::crear('arrastrar');
        ['x' => $x, 'y' => $y] = Cache::get("verifica:reto:{$reto['id']}");
        $this->postJson('/api/verifica/reto', ['reto_id' => $reto['id'], 'x' => $x, 'y' => $y, 'trayectoria' => [[$x, $y, 0]]])->assertStatus(422);
    }

    public function test_otro_reto_cambia_el_reto_vigente(): void
    {
        $reto = RetoMinero::crear('elegir');

        $nuevo = $this->postJson('/api/verifica/reto/cambiar', ['reto_id' => $reto['id']])->assertOk()->json('reto');
        $this->assertNotSame($reto['id'], $nuevo['id']);
        $this->postJson('/api/verifica/reto/cambiar', ['reto_id' => $reto['id']])->assertStatus(422);
    }

    public function test_el_login_acepta_el_token_una_sola_vez(): void
    {
        config(['services.captcha.enabled' => true]);
        $token = $this->resolver()->json('token');

        // Pasa la verificación (las credenciales son otra cosa: no deben decir "captcha")
        $primera = $this->postJson('/api/login', ['email' => 'nadie@mantia.test', 'password' => 'x', 'captcha_token' => $token]);
        $this->assertNotSame('captcha_invalido', $primera->json('codigo'));

        $this->postJson('/api/login', ['email' => 'nadie@mantia.test', 'password' => 'x', 'captcha_token' => $token])
            ->assertStatus(422)->assertJsonPath('codigo', 'captcha_invalido');
    }
}
