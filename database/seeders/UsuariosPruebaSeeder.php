<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Spatie\Permission\Models\Role;

/**
 * Usuarios FALSOS para probar la plataforma: varios por cada rol.
 *
 *   docker compose exec backend php artisan db:seed --class=UsuariosPruebaSeeder
 *
 * - Todos usan el correo @mantia.test y la contraseña de PASSWORD (solo para pruebas).
 * - Nunca se ejecuta en producción.
 * - Se puede correr varias veces: si el correo ya existe, no lo duplica.
 * - Algunos quedan "en la página" (círculo verde) y uno queda desactivado, para ver todos los casos.
 */
class UsuariosPruebaSeeder extends Seeder
{
    public const PASSWORD = 'MantiaPrueba2026';

    /** Rol => personas [nombre, apellido]. */
    private const USUARIOS = [
        'Superadministrador' => [['Laura', 'Restrepo Gil']],
        'Jefe de mina' => [['Carlos', 'Mejía Ríos'], ['Diana', 'Ospina Vélez']],
        'SST' => [['Andrea', 'Cardona Mora'], ['Felipe', 'Zapata León'], ['Natalia', 'Duque Ramos']],
        'Mantenimiento' => [['Jorge', 'Salazar Pineda'], ['Paola', 'Henao Castro'], ['Miguel', 'Arango Ruiz']],
        'Operario mantenimiento' => [['Luis', 'Quintero Rojas'], ['Camilo', 'Valencia Soto'], ['Sandra', 'Patiño Gómez']],
        'Operario gases' => [['Andrés', 'Montoya Rivas'], ['Juliana', 'Correa Marín'], ['Óscar', 'Bedoya Lara']],
        'Almacenista' => [['Marcela', 'Giraldo Toro'], ['Hernán', 'Cifuentes Vega']],
        'Visitante' => [['Valentina', 'Ruiz Mesa'], ['Santiago', 'López Arias'], ['Sofía', 'Hoyos Peña']],
    ];

    public function run(): void
    {
        if (app()->environment('production')) {
            $this->command?->warn('UsuariosPruebaSeeder no se ejecuta en producción.');

            return;
        }

        $documento = 1012000100;
        $creados = 0;
        $clave = Hash::make(self::PASSWORD);

        foreach (self::USUARIOS as $rol => $personas) {
            if (! Role::where('name', $rol)->exists()) {
                $this->command?->warn("El rol {$rol} no existe: corre primero RoleAndAdminSeeder.");
                continue;
            }

            foreach ($personas as $i => [$nombre, $apellido]) {
                $documento++;
                $correo = $this->correo($nombre, $apellido);

                $usuario = User::where('email', $correo)->first();
                if (! $usuario) {
                    $usuario = User::forceCreate([
                        'name' => $nombre,
                        'last_name' => $apellido,
                        'email' => $correo,
                        'password' => $clave,
                        'status' => 'approved',
                        'is_active' => true,
                        'email_verified_at' => now(),
                        'document_type' => 'CC',
                        'document_number' => (string) $documento,
                    ]);
                    $creados++;
                }
                $usuario->syncRoles([$rol]);

                // El primero de cada rol aparece "en la página" (círculo verde)
                DB::table('users')->where('id', $usuario->id)->update([
                    'last_seen_at' => $i === 0 ? now() : now()->subHours(3),
                ]);
            }
        }

        // Un visitante desactivado, para ver ese caso en el panel
        User::where('email', $this->correo('Sofía', 'Hoyos Peña'))->update(['is_active' => false, 'status' => 'inactive']);

        $this->command?->info("Usuarios de prueba listos ({$creados} nuevos). Contraseña: " . self::PASSWORD);
    }

    /** "Andrés", "Montoya Rivas" -> andres.montoya@mantia.test */
    private function correo(string $nombre, string $apellido): string
    {
        $limpio = fn (string $texto) => strtolower(preg_replace('/[^A-Za-z]/', '', iconv('UTF-8', 'ASCII//TRANSLIT', $texto)));

        return $limpio($nombre) . '.' . $limpio(strtok($apellido, ' ')) . '@mantia.test';
    }
}
