<?php

namespace App\Observers;

use App\Services\AlertaService;
use Illuminate\Database\Eloquent\Model;

abstract class AlertaObserverBase
{
    /** Estados guardados en la base de datos => texto para el usuario. */
    private const ESTADOS = [
        'active'      => 'Activo',
        'inactive'    => 'Inactivo',
        'maintenance' => 'En mantenimiento',
        // Máquinas, equipos y categorías de herramientas guardan el estado en español
        'activo'        => 'Activo',
        'inactivo'      => 'Inactivo',
        'mantenimiento' => 'En mantenimiento',
        'approved'    => 'Aprobado',
        'pending'     => 'Pendiente',
        'rejected'    => 'Rechazado',
    ];

    abstract protected function tipo(): string;
    abstract protected function etiqueta(Model $model): string;

    /** Permiso que se necesita para ver el módulo: solo esos usuarios reciben la alerta. */
    abstract protected function permiso(): array|string;

    /** Nivel de la alerta cuando algo pasa a Inactivo (en máquinas y equipos es grave). */
    protected function nivelInactivo(): string
    {
        return 'warning';
    }

    protected function enlace(Model $model, bool $eliminado = false): ?string
    {
        return null;
    }

    public function created(Model $model): void
    {
        $this->notificar("Se registró: {$this->etiqueta($model)}", 'info', $this->enlace($model));
    }

    public function updated(Model $model): void
    {
        if ($model->isDirty('status')) {
            $clave = mb_strtolower((string) $model->status);
            $nivel = match ($clave) {
                'inactive', 'inactivo' => $this->nivelInactivo(),
                'maintenance', 'mantenimiento' => 'warning',
                default => 'info',
            };
            $estado = self::ESTADOS[$clave] ?? $model->status;
            $this->notificar("{$this->etiqueta($model)} cambió a estado: {$estado}", $nivel, $this->enlace($model));
        }
    }

    public function deleted(Model $model): void
    {
        $this->notificar("Se eliminó: {$this->etiqueta($model)}", 'warning', $this->enlace($model, true));
    }

    protected function notificar(string $mensaje, string $nivel, ?string $enlace = null): void
    {
        AlertaService::porPermiso($this->permiso(), $this->tipo(), $mensaje, $nivel, $enlace);
    }
}