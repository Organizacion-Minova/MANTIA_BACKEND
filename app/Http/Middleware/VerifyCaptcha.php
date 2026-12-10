<?php

namespace App\Http\Middleware;

use App\Services\Verifica\MantiaVerifica;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Verificación humana LOCAL (no necesita internet): MANTIA Verifica.
 * El frontend manda "captcha_token" = token "mv_..." que entrega la casilla (o el reto minero).
 * Ver App\Services\Verifica\MantiaVerifica.
 * Se apaga con CAPTCHA_ENABLED=false (las pruebas automatizadas lo apagan).
 */
class VerifyCaptcha
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! config('services.captcha.enabled', true)) {
            return $next($request);
        }

        $token = $request->input('captcha_token');

        if (! is_string($token) || $token === '') {
            return response()->json([
                'message' => 'Marca la casilla de verificación.',
                'codigo' => 'captcha_requerido',
            ], 422);
        }

        if (! MantiaVerifica::canjear($token)) {
            return response()->json([
                'message' => 'La verificación venció o ya se usó. Marca la casilla otra vez.',
                'codigo' => 'captcha_invalido',
            ], 422);
        }

        return $next($request);
    }
}
