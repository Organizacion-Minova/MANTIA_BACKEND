<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Recordatorio que programa MANTIA IA para un usuario (ver App\Services\Recordatorios). */
class Recordatorio extends Model
{
    protected $table = 'recordatorios';

    protected $fillable = [
        'user_id',
        'titulo',
        'descripcion',
        'tipo',
        'enlace',
        'programado_para',
        'estado',
    ];

    protected $casts = [
        'programado_para' => 'datetime',
    ];

    public function usuario()
    {
        return $this->belongsTo(User::class, 'user_id');
    }
}
