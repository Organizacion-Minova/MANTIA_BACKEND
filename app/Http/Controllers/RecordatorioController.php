<?php

namespace App\Http\Controllers;

use App\Models\Recordatorio;
use App\Services\Recordatorios;
use Illuminate\Http\Request;

/** Recordatorios programados por MANTIA IA: lista "Programados" de la campana y de Alertas. */
class RecordatorioController extends Controller
{
    /** Mis recordatorios pendientes (antes se envían los que ya llegaron a su hora). */
    public function index(Request $request)
    {
        $usuario = $request->user();
        $enviados = Recordatorios::enviarVencidos($usuario);

        $pendientes = Recordatorio::where('user_id', $usuario->id)
            ->where('estado', 'pendiente')
            ->orderBy('programado_para')
            ->get()
            ->map(fn ($r) => Recordatorios::aArreglo($r))
            ->values();

        return response()->json([
            'recordatorios' => $pendientes,
            'enviados' => $enviados,
            'ahora' => now()->toISOString(),
        ]);
    }

    /** Cancelar: solo el dueño y solo si sigue pendiente. */
    public function destroy(Request $request, string $id)
    {
        $recordatorio = Recordatorio::where('user_id', $request->user()->id)->find($id);

        if (! $recordatorio) {
            return response()->json(['message' => 'El recordatorio no existe o no es tuyo.'], 404);
        }

        if ($recordatorio->estado !== 'pendiente') {
            return response()->json(['message' => 'Este recordatorio ya se envió o ya estaba cancelado.'], 422);
        }

        // Pasa por Eloquent: el historial de cambios lo registra solo ("Editó en Recordatorios")
        $recordatorio->update(['estado' => 'cancelado']);

        return response()->json(['message' => 'Recordatorio cancelado.']);
    }
}
