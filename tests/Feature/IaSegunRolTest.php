<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\Ai\AiTools;
use Database\Seeders\RoleAndAdminSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** MANTIA IA responde según el rol: herramientas, resumen del día e instrucciones distintas. */
class IaSegunRolTest extends TestCase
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
            'name' => 'Ana', 'last_name' => $rol, 'email' => str()->slug($rol) . '@mantia.test',
            'password' => Hash::make('Segura123'), 'status' => 'approved', 'is_active' => true,
        ]);
        $user->assignRole($rol);

        return $user;
    }

    private function herramientas(User $usuario): array
    {
        return array_column(app(AiTools::class)->definitions($usuario), 'name');
    }

    public function test_las_herramientas_nuevas_respetan_los_permisos(): void
    {
        $visitante = $this->herramientas($this->usuario('Visitante'));
        $this->assertContains('que_puedo_hacer', $visitante);
        $this->assertContains('resumen_del_dia', $visitante);
        $this->assertContains('mis_recordatorios', $visitante);
        $this->assertContains('buscar_activo', $visitante);
        $this->assertNotContains('activos_sin_inspeccion', $visitante);
        $this->assertNotContains('gas_measurements', $visitante);

        $gases = $this->herramientas($this->usuario('Operario gases'));
        $this->assertNotContains('buscar_activo', $gases);
        $this->assertContains('gas_measurements', $gases);

        $this->assertContains('activos_sin_inspeccion', $this->herramientas($this->usuario('Mantenimiento')));
    }

    public function test_que_puedo_hacer_dice_que_el_visitante_solo_consulta(): void
    {
        $visitante = $this->usuario('Visitante');
        $resultado = app(AiTools::class)->execute('que_puedo_hacer', [], $visitante);

        $this->assertSame('Visitante', $resultado['rol']);
        $this->assertTrue($resultado['solo_consulta']);
        $this->assertSame(['ver'], $resultado['permisos_por_modulo']['Máquinas']);
        $this->assertArrayNotHasKey('/admin', $resultado['pantallas']);
        $this->assertArrayHasKey('/machines', $resultado['pantallas']);
    }

    public function test_el_resumen_del_dia_cambia_segun_el_rol(): void
    {
        $tools = app(AiTools::class);

        $almacenista = $tools->execute('resumen_del_dia', [], $this->usuario('Almacenista'));
        $this->assertArrayHasKey('herramientas_poco_stock', $almacenista);
        $this->assertArrayNotHasKey('gases', $almacenista);
        $this->assertArrayNotHasKey('solicitudes_de_cuenta_pendientes', $almacenista);

        $sst = $tools->execute('resumen_del_dia', [], $this->usuario('SST'));
        $this->assertArrayHasKey('gases', $sst);
        $this->assertArrayHasKey('activos_sin_inspeccion_30_dias', $sst);
        $this->assertStringContainsString('seguridad', $sst['enfoque_para_este_rol']);

        $jefe = $tools->execute('resumen_del_dia', [], $this->usuario('Jefe de mina'));
        $this->assertArrayHasKey('solicitudes_de_cuenta_pendientes', $jefe);
    }

    public function test_las_consultas_de_maquinas_equipos_e_inspecciones_funcionan(): void
    {
        $tools = app(AiTools::class);
        $jefe = $this->usuario('Jefe de mina');

        foreach (['general_summary', 'machines_status', 'equipment_status', 'recent_inspections', 'activos_sin_inspeccion'] as $nombre) {
            $this->assertArrayNotHasKey('error', $tools->execute($nombre, [], $jefe), $nombre);
        }
        $this->assertArrayNotHasKey('error', $tools->execute('buscar_activo', ['texto' => 'bomba'], $jefe));
    }

    public function test_las_instrucciones_de_la_ia_cambian_con_el_rol(): void
    {
        config(['services.ai.provider' => 'gemini', 'services.gemini.key' => 'clave-de-prueba']);
        Http::fake(['*' => Http::response(['candidates' => [['content' => ['parts' => [['text' => 'Hola']]]]]])]);

        $this->actingAs($this->usuario('Visitante'))->postJson('/api/ai/chat', ['mensaje' => 'hola'])->assertOk();
        $this->actingAs($this->usuario('Almacenista'))->postJson('/api/ai/chat', ['mensaje' => 'hola'])->assertOk();

        $instrucciones = collect(Http::recorded())
            ->map(fn ($par) => $par[0])
            ->map(fn (Request $r) => $r->data()['systemInstruction']['parts'][0]['text'])
            ->values();

        $this->assertStringContainsString('Rol: Visitante', $instrucciones[0]);
        $this->assertStringContainsString('SOLO CONSULTA', $instrucciones[0]);
        $this->assertStringContainsString('Rol: Almacenista', $instrucciones[1]);
        $this->assertStringContainsString('inventario de herramientas', $instrucciones[1]);
        $this->assertStringNotContainsString('SOLO CONSULTA', $instrucciones[1]);
    }
}
