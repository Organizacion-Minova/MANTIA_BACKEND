<?php

namespace App\Observers;

use Illuminate\Database\Eloquent\Model;

/**
 * Alerta cuando se abre o se elimina el formato diario de medición de gases.
 * Los valores por ubicación los revisa GasMeasurementDetailObserver.
 */
class GasMeasurementObserver extends AlertaObserverBase
{
    protected function tipo(): string { return 'gas'; }

    protected function etiqueta(Model $model): string
    {
        return "Medición de gases del {$model->measurement_date}";
    }

    protected function permiso(): array|string { return 'gas-measurements.view'; }

    public function created(Model $model): void
    {
        $this->notificar("Se abrió la {$this->etiqueta($model)}", 'info', $this->enlace($model));
    }

    protected function enlace(Model $model, bool $eliminado = false): ?string
    {
        return $eliminado ? '/gases' : "/gases/gas_format/{$model->id}";
    }
}
