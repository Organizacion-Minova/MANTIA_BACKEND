<?php

namespace App\Http\Middleware;

use App\Services\PrioridadEdicion;
use Closure;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\HttpFoundation\Response;

/**
 * Uso en routes/api.php:  ->middleware('prioridad.edicion:formato-equipo')
 *
 * Antes de guardar revisa si otra persona con mayor prioridad modificó el registro
 * "al mismo tiempo" (ver PrioridadEdicion). Si es así responde 409 y no deja pasar el cambio.
 * Si el guardado sale bien, marca quién y cuándo modificó el registro.
 */
class VerificarPrioridadEdicion
{
    public function handle(Request $request, Closure $next, string $tipo): Response
    {
        $clase = PrioridadEdicion::MODELOS[$tipo] ?? null;
        $usuario = $request->user();

        if (! $clase || ! $usuario) {
            return $next($request);
        }

        $request->validate(
            ['version_cargada' => 'nullable|date'],
            ['version_cargada.date' => 'La versión del registro que se abrió no es válida. Recarga la página e intenta de nuevo.']
        );

        $id = $request->route('id');

        // Un guardado a la vez por registro: dos personas no pueden pasar la revisión al mismo tiempo
        try {
            return Cache::lock("edicion:{$tipo}:{$id}", 30)->block(10, function () use ($request, $next, $clase, $id, $usuario) {
                $registro = $clase::find($id);

                // Si no existe, el controlador responde el 404 de siempre
                if (! $registro) {
                    return $next($request);
                }

                $mensaje = PrioridadEdicion::conflicto($registro, $request->input('version_cargada'), $usuario);
                if ($mensaje) {
                    return response()->json(['message' => $mensaje, 'codigo' => 'conflicto_edicion'], 409);
                }

                $respuesta = $next($request);

                if ($respuesta->isSuccessful()) {
                    PrioridadEdicion::marcar($registro, $usuario);
                    $this->agregarVersion($respuesta, $registro);
                }

                return $respuesta;
            });
        } catch (LockTimeoutException) {
            return response()->json([
                'message' => 'Otra persona está guardando este registro en este momento. Intenta de nuevo en unos segundos.',
                'codigo' => 'conflicto_edicion',
            ], 409);
        }
    }

    /** La respuesta lleva la nueva versión para que el frontend pueda seguir editando sin recargar. */
    private function agregarVersion(Response $respuesta, $registro): void
    {
        if (! $respuesta instanceof \Illuminate\Http\JsonResponse) {
            return;
        }

        $datos = $respuesta->getData(true);
        if (is_array($datos) && ! array_is_list($datos)) {
            $datos['updated_at'] = $registro->fresh()?->updated_at?->toISOString();
            $respuesta->setData($datos);
        }
    }
}
