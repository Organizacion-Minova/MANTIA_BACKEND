<?php

namespace Tests\Feature;

use App\Models\ActivityLog;
use App\Models\User;
use App\Services\Presencia;
use Database\Seeders\RoleAndAdminSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/** Administración > Usuarios: "tu sesión actual" y el círculo verde/rojo de quién está en la página. */
class PresenciaUsuariosTest extends TestCase
{
    use RefreshDatabase;

    private User $jefe;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleAndAdminSeeder::class);
        $this->jefe = $this->usuario('jefe@mantia.test', 'Jefe de mina');
    }

    private function usuario(string $correo, string $rol, bool $activo = true): User
    {
        $user = User::forceCreate([
            'name' => 'Persona', 'last_name' => $rol, 'email' => $correo,
            'password' => Hash::make('Segura123'),
            'status' => $activo ? 'approved' : 'inactive', 'is_active' => $activo,
        ]);
        $user->assignRole($rol);

        return $user;
    }

    private function fila(array $usuarios, User $u): array
    {
        return collect($usuarios)->firstWhere('id', $u->id);
    }

    public function test_marca_la_sesion_actual_y_no_deja_desactivarla(): void
    {
        $otro = $this->usuario('otro@mantia.test', 'SST');

        $lista = $this->actingAs($this->jefe)->getJson('/api/admin/users')->assertOk()->json('users');

        $this->assertTrue($this->fila($lista, $this->jefe)['es_sesion_actual']);
        $this->assertFalse($this->fila($lista, $otro)['es_sesion_actual']);

        $this->actingAs($this->jefe)->putJson("/api/admin/users/{$this->jefe->id}/toggle-active")
            ->assertStatus(422)
            ->assertJsonPath('message', 'No puedes desactivar tu propia cuenta.');
        $this->assertTrue($this->jefe->fresh()->is_active);
    }

    public function test_en_linea_si_se_le_vio_hace_menos_de_dos_minutos(): void
    {
        $reciente = $this->usuario('reciente@mantia.test', 'SST');
        $antiguo = $this->usuario('antiguo@mantia.test', 'SST');
        $nunca = $this->usuario('nunca@mantia.test', 'SST');
        $inactivo = $this->usuario('inactivo@mantia.test', 'SST', false);

        DB::table('users')->where('id', $reciente->id)->update(['last_seen_at' => now()->subSeconds(40)]);
        DB::table('users')->where('id', $antiguo->id)->update(['last_seen_at' => now()->subMinutes(5)]);
        DB::table('users')->where('id', $inactivo->id)->update(['last_seen_at' => now()]);

        $lista = $this->actingAs($this->jefe)->getJson('/api/admin/users')->json('users');

        $this->assertTrue($this->fila($lista, $reciente)['en_linea']);
        $this->assertFalse($this->fila($lista, $antiguo)['en_linea']);
        $this->assertFalse($this->fila($lista, $nunca)['en_linea']);
        $this->assertFalse($this->fila($lista, $inactivo)['en_linea']);
        $this->assertTrue($this->fila($lista, $this->jefe)['en_linea']);
    }

    public function test_usar_la_pagina_lo_marca_y_cerrar_sesion_lo_quita_sin_llenar_el_historial(): void
    {
        $sst = $this->usuario('sst@mantia.test', 'SST');
        $ultimoLog = (int) ActivityLog::max('id');

        $this->actingAs($sst)->getJson('/api/notificaciones')->assertOk();
        $this->assertNotNull($sst->fresh()->last_seen_at);

        // Lo que hace POST /api/logout antes de cerrar la sesión
        Presencia::salir($sst);
        $this->assertNull($sst->fresh()->last_seen_at);

        // last_seen_at se guarda sin pasar por el historial de cambios
        $this->assertSame(0, ActivityLog::where('id', '>', $ultimoLog)->get()
            ->filter(fn ($log) => str_contains(json_encode($log->toArray()), 'last_seen_at'))->count());
    }
}
