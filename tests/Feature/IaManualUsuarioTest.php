<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\Ai\AiTools;
use Database\Seeders\RoleAndAdminSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/** La IA consulta el manual con los mismos filtros por rol y siempre entrega el enlace del PDF. */
class IaManualUsuarioTest extends TestCase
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
            'last_name' => 'IA',
            'email' => uniqid() . '@mantia.test',
            'password' => Hash::make('Segura123'),
            'status' => 'approved',
            'is_active' => true,
        ]);
        $user->assignRole($rol);

        return $user;
    }

    private function consultar(?User $usuario, array $entrada = []): array
    {
        return app(AiTools::class)->execute('manual_usuario', $entrada, $usuario);
    }

    public function test_entrega_el_enlace_del_pdf_y_el_indice(): void
    {
        $r = $this->consultar($this->usuario('Superadministrador'));

        $this->assertSame('/manual/pdf', $r['descargar_pdf']);
        $this->assertSame('/help/manual', $r['ver_manual']);
        $this->assertNotEmpty($r['indice']);
    }

    public function test_busca_el_tema_y_enlaza_la_seccion(): void
    {
        $r = $this->consultar($this->usuario('Superadministrador'), ['tema' => 'registrar uso diario']);

        $this->assertStringContainsString('Uso diario', $r['secciones'][0]['seccion']);
        $this->assertStringStartsWith('/help/manual?seccion=', $r['secciones'][0]['enlace']);
        $this->assertNotSame('', $r['secciones'][0]['contenido']);
    }

    public function test_el_visitante_no_recibe_secciones_de_su_rol_sin_acceso(): void
    {
        $r = $this->consultar($this->usuario('Visitante'), ['tema' => 'registrar uso diario']);

        foreach ($r['secciones'] as $seccion) {
            $this->assertStringNotContainsString('Uso diario', $seccion['seccion']);
        }
        $this->assertCount(count($this->consultar($this->usuario('Visitante'))['indice']), app(\App\Services\ManualService::class)->paraUsuario($this->usuario('Visitante'))['capitulos']);
    }
}
