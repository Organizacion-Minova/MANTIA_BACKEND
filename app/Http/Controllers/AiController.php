<?php

namespace App\Http\Controllers;

use App\Services\Ai\AiService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Throwable;

class AiController extends Controller
{
    public function chat(Request $request, AiService $ai): JsonResponse
    {
        $datos = $request->validate([
            'mensaje' => 'required|string|max:1000',
            'historial' => 'sometimes|array|max:20',
            'historial.*.role' => 'required|in:user,assistant',
            'historial.*.content' => 'required|string|max:4000',
            // Ruta del frontend donde está el usuario (ej: /machines/cardMachine/5)
            'pantalla' => 'sometimes|nullable|string|max:120',
        ]);

        try {
            $respuesta = $ai->reply(
                $datos['mensaje'],
                $datos['historial'] ?? [],
                $request->user(),
                $datos['pantalla'] ?? null
            );
        } catch (Throwable $e) {
            // El detalle técnico queda en storage/logs/laravel.log; al usuario solo un mensaje amable
            Log::error('AI: could not answer', ['error' => $e->getMessage()]);

            // Con la IA local se dice qué falta (Ollama apagado o modelo sin descargar)
            $mensaje = config('services.ai.provider') === 'ollama' && $e instanceof \RuntimeException
                ? $e->getMessage()
                : 'El asistente no está disponible en este momento. Intenta de nuevo más tarde.';

            return response()->json(['message' => $mensaje], 503);
        }

        return response()->json([
            'respuesta' => $respuesta,
            // Acciones de administrador que esperan el botón "Confirmar" (vacío para los demás)
            'acciones' => $ai->accionesPropuestas(),
            // Preferencias visuales que el navegador aplica (cambiar_preferencias_visuales) o null
            'accion_cliente' => $ai->accionCliente(),
            // Recordatorios que la IA acaba de programar (la campana y Alertas los muestran)
            'recordatorios' => $ai->recordatoriosCreados(),
        ]);
    }
}