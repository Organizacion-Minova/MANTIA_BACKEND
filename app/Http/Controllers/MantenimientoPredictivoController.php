<?php

namespace App\Http\Controllers;

use App\Services\MantenimientoPredictivo;
use Illuminate\Http\Request;

/** Riesgo de falla de máquinas y equipos (solo lo que el rol puede ver). */
class MantenimientoPredictivoController extends Controller
{
    public function index(Request $request)
    {
        $usuario = $request->user();

        return response()->json([
            'activos' => MantenimientoPredictivo::calcular(
                maquinas: $usuario->can('machine.view'),
                equipos: $usuario->can('equipment.view'),
            ),
        ]);
    }
}
