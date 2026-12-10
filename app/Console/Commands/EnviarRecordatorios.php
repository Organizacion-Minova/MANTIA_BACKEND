<?php

namespace App\Console\Commands;

use App\Services\Recordatorios;
use Illuminate\Console\Command;

/** Cada minuto (routes/console.php): envía como alerta los recordatorios que ya llegaron a su hora. */
class EnviarRecordatorios extends Command
{
    protected $signature = 'recordatorios:enviar';

    protected $description = 'Envía las alertas de los recordatorios programados que ya llegaron a su hora';

    public function handle(): int
    {
        $enviados = Recordatorios::enviarVencidos();
        $this->info("Recordatorios enviados: {$enviados}.");

        return self::SUCCESS;
    }
}
