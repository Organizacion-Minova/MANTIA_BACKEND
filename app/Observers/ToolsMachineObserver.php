<?php

namespace App\Observers;

use Illuminate\Database\Eloquent\Model;

/** Consumibles asignados a una máquina: agregar, quedarse sin existencias y quitar. */
class ToolsMachineObserver extends AlertaObserverBase
{
    protected function tipo(): string { return 'maquina'; }
    protected function permiso(): array|string { return 'machine.view'; }

    protected function etiqueta(Model $model): string
    {
        $consumible = $model->tool?->name ?? "consumible #{$model->tool_id}";
        $maquina = $model->machine?->name ?? "máquina #{$model->machine_id}";

        return "Consumible {$consumible} en {$maquina}";
    }

    protected function enlace(Model $model, bool $eliminado = false): ?string
    {
        return "/machines/cardMachine/{$model->machine_id}";
    }

    public function updated(Model $model): void
    {
        if ($model->isDirty('stock') && $model->stock === 0) {
            $this->notificar("{$this->etiqueta($model)}: sin existencias", 'warning', $this->enlace($model));
        }
    }
}
