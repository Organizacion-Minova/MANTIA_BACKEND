<?php

namespace App\Observers;

use Illuminate\Database\Eloquent\Model;

class MachineObserver extends AlertaObserverBase
{
    protected function tipo(): string { return 'maquina'; }
    protected function permiso(): array|string { return 'machine.view'; }
    protected function nivelInactivo(): string { return 'danger'; }
    protected function etiqueta(Model $model): string { return "Máquina {$model->name} ({$model->code})"; }

    protected function enlace(Model $model, bool $eliminado = false): ?string
    {
        return $eliminado ? '/machines' : "/machines/cardMachine/{$model->id}";
    }
}
