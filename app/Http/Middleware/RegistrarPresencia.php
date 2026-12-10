<?php

namespace App\Http\Middleware;

use App\Models\User;
use App\Services\Presencia;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Marca al usuario como "en la página" en cada petición con sesión (ver App\Services\Presencia). */
class RegistrarPresencia
{
    public function handle(Request $request, Closure $next): Response
    {
        $respuesta = $next($request);

        // Después de la petición: así ya se sabe quién es y no cuenta el cierre de sesión
        if (! $request->is('api/logout') && $respuesta->getStatusCode() < 400) {
            $usuario = $request->user('sanctum');
            if ($usuario instanceof User && $usuario->is_active !== false) {
                Presencia::registrar($usuario);
            }
        }

        return $respuesta;
    }
}
