<?php

namespace App\Console\Commands;

use App\Http\Controllers\BackupController;
use App\Services\AlertaService;
use App\Services\Auditoria;
use App\Support\Roles;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;

/**
 * Avisa a los Superadministradores cuántas copias de seguridad vencieron.
 *
 * Se programa a diario a las 7:00 a. m. (hora de Colombia, ver routes/console.php).
 * El aviso sale UNA sola vez por día aunque el comando se ejecute varias veces.
 * No borra nada: el usuario decide si elimina las copias vencidas.
 */
class RevisarBackupsVencidos extends Command
{
    protected $signature = 'backups:revisar-vencidos';

    protected $description = 'Avisa a los Superadministradores si hay copias de seguridad vencidas';

    public function handle(): int
    {
        $vencidos = count(BackupController::vencidos());

        if ($vencidos === 0) {
            $this->info('No hay copias de seguridad vencidas.');

            return self::SUCCESS;
        }

        $hoy = now(config('mantia.zona_horaria', 'America/Bogota'))->toDateString();

        // add() solo guarda si la clave no existe: la primera ejecución del día avisa, las demás no
        if (! Cache::add("backups:aviso-vencidos:{$hoy}", true, now()->addDays(2))) {
            $this->info("Ya se avisó hoy ({$hoy}) de las copias vencidas.");

            return self::SUCCESS;
        }

        $mensaje = "Tienes {$vencidos} backup(s) vencido(s). Elimínalos desde Backups.";

        AlertaService::porRol(Roles::SUPERADMIN, 'backup', $mensaje, 'warning', '/admin/copias-seguridad');
        Auditoria::registrar('backups_vencidos_avisados', 'Copias de seguridad', "Aviso automático: {$vencidos} copia(s) de seguridad vencida(s)");

        $this->info($mensaje);

        return self::SUCCESS;
    }
}
