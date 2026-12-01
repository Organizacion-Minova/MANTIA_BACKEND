<?php

namespace App\Observers;

use Illuminate\Database\Eloquent\Model;

class LocationObserver extends AlertaObserverBase
{
    protected function tipo(): string { return 'ubicacion'; }
    protected function permiso(): array|string { return 'location.update'; }
    protected function etiqueta(Model $model): string { return "Ubicación {$model->name}"; }

    protected function enlace(Model $model, bool $eliminado = false): ?string
    {
        return '/ubications';
    }
}