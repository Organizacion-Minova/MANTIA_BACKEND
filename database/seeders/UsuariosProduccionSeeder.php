<?php

namespace Database\Seeders;

use App\Models\User;
use App\Rules\ContrasenaSegura;
use App\Support\ReglasUsuario;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Role;

/**
 * Cuentas REALES para producción, tomadas de un archivo JSON que NO se sube al repositorio.
 *
 *   1) Copia database/data/usuarios_produccion.example.json a
 *      storage/app/private/usuarios_produccion.json (o indica otra ruta en MANTIA_USUARIOS_PRODUCCION)
 *      y llénalo con los datos de cada persona.
 *   2) docker compose -f docker-compose.prod.yml exec backend php artisan db:seed --class=UsuariosProduccionSeeder --force
 *
 * - No hay contraseñas en el código. Si una persona trae "password" en el archivo, se usa esa
 *   (debe cumplir ContrasenaSegura); si no, recibe una contraseña temporal aleatoria. Todas se muestran
 *   UNA sola vez en la terminal. Cada persona debe cambiarla con "Restablecer contraseña"
 *   (o desde su perfil) al entrar por primera vez.
 * - Se valida igual que el registro (nombre, correo, documento) y se rechazan correos de prueba.
 * - Si el correo ya existe, la cuenta no se toca (ni contraseña ni rol). Se puede correr varias veces.
 * - Si algún dato es inválido no se crea ninguna cuenta: primero se corrige el archivo.
 * - No está en DatabaseSeeder: solo se ejecuta cuando se llama a mano.
 */
class UsuariosProduccionSeeder extends Seeder
{
    /** Dominios que nunca deben llegar a producción. */
    private const DOMINIOS_PRUEBA = ['/\.test$/', '/\.local$/', '/\.invalid$/', '/\.example$/', '/(^|\.)example\.(com|org|net)$/', '/(^|\.)ejemplo\.com$/'];

    public function run(): void
    {
        $ruta = env('MANTIA_USUARIOS_PRODUCCION', storage_path('app/private/usuarios_produccion.json'));

        if (! is_file($ruta)) {
            $this->command?->warn("No existe {$ruta}.");
            $this->command?->line('Copia database/data/usuarios_produccion.example.json a esa ruta, llénalo y vuelve a correr el seeder.');

            return;
        }

        $personas = json_decode((string) file_get_contents($ruta), true);
        if (! is_array($personas) || ! array_is_list($personas) || $personas === []) {
            $this->command?->error("{$ruta} debe ser una lista JSON con al menos una persona.");

            return;
        }

        [$nuevas, $existentes, $errores] = $this->revisar($personas);

        if ($errores) {
            $this->command?->error('No se creó ninguna cuenta. Corrige estos datos:');
            foreach ($errores as $error) {
                $this->command?->line("  - {$error}");
            }

            return;
        }

        $creadas = [];
        DB::transaction(function () use ($nuevas, &$creadas) {
            foreach ($nuevas as $p) {
                $clave = $p['password'] ?? $this->contrasenaTemporal();

                $usuario = User::forceCreate([
                    'name' => $p['name'],
                    'last_name' => $p['last_name'],
                    'email' => $p['email'],
                    'password' => $clave,
                    'status' => 'approved',
                    'is_active' => true,
                    'email_verified_at' => now(),
                    'document_type' => $p['document_type'],
                    'document_number' => $p['document_number'],
                ]);
                $usuario->syncRoles([$p['role']]);

                $creadas[] = [$p['email'], $p['role'], $clave];
            }
        });

        foreach ($existentes as $correo) {
            $this->command?->line("  {$correo}: ya existe, no se modificó.");
        }

        if (! $creadas) {
            $this->command?->info('No había cuentas nuevas para crear.');

            return;
        }

        $this->command?->table(['Correo', 'Rol', 'Contraseña temporal'], $creadas);
        $this->command?->warn('Entrega cada contraseña solo a su dueño y pídele que la cambie al entrar. No se vuelve a mostrar.');
        $this->command?->info(count($creadas) . ' cuenta(s) creada(s).');
    }

    /** Normaliza y valida todo el archivo. Devuelve [nuevas, correos existentes, errores]. */
    private function revisar(array $personas): array
    {
        $roles = Role::pluck('name')->all();
        $nuevas = [];
        $existentes = [];
        $errores = [];
        $vistos = ['email' => [], 'document_number' => []];

        foreach ($personas as $i => $p) {
            $fila = 'Persona ' . ($i + 1);

            if (! is_array($p)) {
                $errores[] = "{$fila}: debe ser un objeto con name, last_name, email, role, document_type y document_number.";
                continue;
            }

            $p = [
                'name' => preg_replace('/\s+/u', ' ', trim((string) ($p['name'] ?? ''))),
                'last_name' => preg_replace('/\s+/u', ' ', trim((string) ($p['last_name'] ?? ''))),
                'email' => mb_strtolower(trim((string) ($p['email'] ?? ''))),
                'role' => trim((string) ($p['role'] ?? '')),
                'document_type' => strtoupper(trim((string) ($p['document_type'] ?? ''))),
                'document_number' => strtoupper(preg_replace('/\s+/', '', (string) ($p['document_number'] ?? ''))),
                'password' => isset($p['password']) && $p['password'] !== '' ? (string) $p['password'] : null,
            ];
            $fila .= $p['email'] !== '' ? " ({$p['email']})" : '';

            if (User::whereRaw('lower(email) = ?', [$p['email']])->exists()) {
                $existentes[] = $p['email'];
                continue;
            }

            $validador = Validator::make($p, [
                'name' => ReglasUsuario::nombre(),
                'last_name' => ReglasUsuario::nombre(),
                'email' => ReglasUsuario::correo(),
                'document_type' => ReglasUsuario::tipoDocumento(),
                'document_number' => ReglasUsuario::numeroDocumento($p['document_type']),
                'password' => ['nullable', 'string', new ContrasenaSegura()],
            ], ReglasUsuario::mensajes($p['document_type']));

            foreach ($validador->errors()->all() as $mensaje) {
                $errores[] = "{$fila}: {$mensaje}";
            }

            if (! in_array($p['role'], $roles, true)) {
                $errores[] = "{$fila}: el rol \"{$p['role']}\" no existe. Roles válidos: " . implode(', ', $roles) . '.';
            }

            $dominio = Str::after($p['email'], '@');
            foreach (self::DOMINIOS_PRUEBA as $patron) {
                if (preg_match($patron, $dominio)) {
                    $errores[] = "{$fila}: el correo es de prueba ({$dominio}); usa el correo real de la persona.";
                    break;
                }
            }

            foreach (['email', 'document_number'] as $campo) {
                if ($p[$campo] !== '' && in_array($p[$campo], $vistos[$campo], true)) {
                    $errores[] = "{$fila}: el {$campo} está repetido en el archivo.";
                }
                $vistos[$campo][] = $p[$campo];
            }

            $nuevas[] = $p;
        }

        return [$nuevas, $existentes, $errores];
    }

    /** 16 caracteres aleatorios que cumplen ContrasenaSegura (mayúscula, minúscula y número, sin espacios). */
    private function contrasenaTemporal(): string
    {
        $regla = new ContrasenaSegura();

        do {
            $clave = Str::password(16, symbols: false);
            $valida = true;
            $regla->validate('password', $clave, function () use (&$valida) {
                $valida = false;
            });
        } while (! $valida);

        return $clave;
    }
}
