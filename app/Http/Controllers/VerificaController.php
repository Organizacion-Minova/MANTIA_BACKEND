<?php

namespace App\Http\Controllers;

use App\Services\Verifica\MantiaVerifica;
use Illuminate\Http\Request;

/** API de MANTIA Verifica (ver App\Services\Verifica\MantiaVerifica). Pública y sin sesión. */
class VerificaController extends Controller
{
    public function desafio()
    {
        return response()->json(MantiaVerifica::desafio())->header('Cache-Control', 'no-store');
    }

    public function resolver(Request $request)
    {
        $datos = $request->validate([
            'id' => ['required', 'string', 'max:64'],
            'nonce' => ['required', 'regex:/^\d{1,12}$/'],
            'senales' => ['nullable', 'array'],
            'senales.movimientos' => ['nullable', 'integer', 'min:0'],
            'senales.teclas' => ['nullable', 'integer', 'min:0'],
            'senales.toques' => ['nullable', 'integer', 'min:0'],
            'senales.tiempo_ms' => ['nullable', 'integer', 'min:0'],
            'senales.automatizado' => ['nullable', 'boolean'],
            'senales.pantalla' => ['nullable', 'string', 'max:20'],
            'senales.sin_conexion' => ['nullable', 'boolean'],
        ], [
            'id.required' => 'Falta el desafío de verificación.',
            'nonce.required' => 'Falta la prueba de verificación.',
            'nonce.regex' => 'La prueba de verificación no es válida.',
        ]);

        $confiable = MantiaVerifica::dispositivoConfiable($request->cookie(MantiaVerifica::COOKIE_DISPOSITIVO));

        return $this->responder(MantiaVerifica::resolver($datos['id'], $datos['nonce'], $datos['senales'] ?? [], $confiable));
    }

    public function reto(Request $request)
    {
        $datos = $request->validate([
            'reto_id' => ['required', 'string', 'max:64'],
            'opcion' => ['nullable', 'string', 'max:32'],
            'x' => ['nullable', 'numeric'],
            'y' => ['nullable', 'numeric'],
            'trayectoria' => ['nullable', 'array', 'max:120'],
            'trayectoria.*' => ['array', 'size:3'],
            'trayectoria.*.*' => ['numeric'],
        ], [
            'reto_id.required' => 'Falta el reto de verificación.',
            'trayectoria.max' => 'El recorrido no es válido.',
        ]);

        return $this->responder(MantiaVerifica::resolverReto($datos['reto_id'], $datos));
    }

    public function cambiarReto(Request $request)
    {
        $datos = $request->validate(['reto_id' => ['required', 'string', 'max:64']], [
            'reto_id.required' => 'Falta el reto de verificación.',
        ]);

        return $this->responder(MantiaVerifica::cambiarReto($datos['reto_id']));
    }

    private function responder(array $resultado)
    {
        if ($resultado['estado'] !== 'invalido') {
            return response()->json($resultado)->header('Cache-Control', 'no-store');
        }

        $mensajes = [
            'vencido' => 'La verificación venció. Marca la casilla otra vez.',
            'reto' => 'Esa no era la respuesta. Marca la casilla para intentar con otro reto.',
        ];

        return response()->json([
            'estado' => 'invalido',
            'message' => $mensajes[$resultado['motivo'] ?? ''] ?? 'No pudimos verificarte. Marca la casilla otra vez.',
        ], 422);
    }
}
