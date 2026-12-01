<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\ManualService;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Request;

/**
 * Manual de usuario. Sin sesión solo se entrega la parte pública;
 * con sesión, lo que permiten el rol y los permisos (ver ManualService).
 */
class ManualController extends Controller
{
    public function __construct(private ManualService $manual)
    {
    }

    public function index(Request $request)
    {
        return response()->json($this->manual->paraUsuario($this->usuario($request)))
            ->header('Cache-Control', 'no-store, private');
    }

    public function imagen(Request $request, string $archivo)
    {
        $ruta = $this->manual->rutaImagen($this->usuario($request), $archivo);

        // 404 también cuando no hay permiso: así no se revela que la imagen existe
        abort_if($ruta === null, 404);

        return response()->file($ruta, ['Content-Type' => 'image/jpeg', 'Cache-Control' => 'no-store, private']);
    }

    public function pdf(Request $request)
    {
        $usuario = $request->user();

        try {
            return Pdf::loadView('exports.ManualPdf', [
                'manual' => $this->manual->paraUsuario($usuario),
                'generadoPor' => trim($usuario->name . ' ' . ($usuario->last_name ?? '')),
                'fecha' => now(config('alertas.zona_horaria', 'America/Bogota'))->format('d/m/Y H:i'),
            ])->setPaper('letter')->download('Manual de usuario MANTIA CM.pdf');
        } catch (\Throwable $e) {
            report($e);

            return response()->json(['message' => 'No se pudo generar el PDF del manual. Intenta de nuevo.'], 500);
        }
    }

    private function usuario(Request $request): ?User
    {
        $usuario = $request->user('sanctum');

        return $usuario instanceof User ? $usuario : null;
    }
}
