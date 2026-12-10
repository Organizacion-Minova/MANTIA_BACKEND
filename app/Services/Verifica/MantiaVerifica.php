<?php

namespace App\Services\Verifica;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * MANTIA Verifica: verificación humana propia, con casilla y "ruedita".
 *
 * Paso a paso:
 *  1. desafio(): el navegador pide un desafío (semilla aleatoria + dificultad).
 *  2. El navegador calcula, en segundo plano, una "prueba de trabajo": un número (nonce) tal que
 *     SHA-256(semilla + nonce) empiece con N bits en cero. A una persona no le cuesta nada
 *     (menos de un segundo); a un robot que intenta miles de veces le cuesta mucho.
 *  3. resolver(): al marcar la casilla se envían el nonce y señales de comportamiento
 *     (movimiento, teclas, toques, tiempo en la página, si el navegador está automatizado).
 *     - Todo en orden, en un navegador donde ya se inició sesión y con internet: se entrega un
 *       token de un solo uso y no se le pide nada a la persona.
 *     - Algo sospechoso, sin conexión a internet, o un navegador nuevo / ventana de incógnito
 *       (sin la cookie de dispositivo de confianza): se pide el reto minero (RetoMinero: arrastrar el casco al minero
 *       o elegir la herramienta correcta).
 *  4. canjear(): el login, el registro o "olvidé mi contraseña" gastan el token (una sola vez).
 *
 * No usa ningún servicio externo: funciona igual con o sin internet (basta con llegar al servidor
 * de MANTIA, también en la red local de la mina).
 *
 * Está aislado a propósito (este servicio, VerificaController, las rutas /api/verifica/* y el
 * componente MantiaVerifica del frontend) para poder ofrecerlo más adelante como API.
 */
class MantiaVerifica
{
    public const PREFIJO_TOKEN = 'mv_';
    public const COOKIE_DISPOSITIVO = 'mantia_dispositivo';

    // Por qué se pide el reto minero (el widget lo explica con estas claves)
    public const MOTIVO_SOSPECHA = 'sospecha';
    public const MOTIVO_SIN_CONEXION = 'sin_conexion';
    public const MOTIVO_NAVEGADOR_NUEVO = 'navegador_nuevo';

    /**
     * Marca de "dispositivo de confianza": se entrega al iniciar sesión bien y dura
     * config('mantia.verifica.dias_dispositivo') días. Es aleatoria + firmada con APP_KEY,
     * no guarda datos de la persona. Una ventana de incógnito, otro navegador o borrar las
     * cookies la pierden, y entonces se pide el reto minero.
     */
    public static function marcaDispositivo(): string
    {
        $vence = now()->addDays((int) config('mantia.verifica.dias_dispositivo', 90))->timestamp;
        $cuerpo = bin2hex(random_bytes(12)) . '.' . $vence;

        return $cuerpo . '.' . self::firmar($cuerpo);
    }

    public static function dispositivoConfiable(?string $marca): bool
    {
        if (! is_string($marca) || ! preg_match('/^([a-f0-9]{24}\.(\d{10}))\.([a-f0-9]{64})$/', $marca, $m)) {
            return false;
        }

        return hash_equals(self::firmar($m[1]), $m[3]) && (int) $m[2] > now()->timestamp;
    }

    public static function cookieDispositivo(): \Symfony\Component\HttpFoundation\Cookie
    {
        $dias = (int) config('mantia.verifica.dias_dispositivo', 90);

        return cookie(self::COOKIE_DISPOSITIVO, self::marcaDispositivo(), $dias * 24 * 60, '/', null, null, true, false, 'lax');
    }

    private static function firmar(string $cuerpo): string
    {
        return hash_hmac('sha256', 'dispositivo|' . $cuerpo, (string) config('app.key'));
    }

    public static function dificultad(): int
    {
        return max(8, min(24, (int) config('mantia.verifica.dificultad', 18)));
    }

    /** @return array{id: string, semilla: string, dificultad: int, expira_en: int} */
    public static function desafio(): array
    {
        $id = Str::random(32);
        $semilla = bin2hex(random_bytes(16));
        $segundos = (int) config('mantia.verifica.segundos_desafio', 300);

        Cache::put("verifica:desafio:{$id}", [
            'semilla' => $semilla,
            'dificultad' => self::dificultad(),
            'creado' => microtime(true),
        ], $segundos);

        return ['id' => $id, 'semilla' => $semilla, 'dificultad' => self::dificultad(), 'expira_en' => $segundos];
    }

    /**
     * Revisa la prueba de trabajo y las señales.
     *
     * Con todo en orden, en un navegador de confianza y con conexión: token directo.
     * Si no: se pide el reto minero, y "motivo" dice por qué.
     *
     * @return array{estado: 'ok'|'reto'|'invalido', token?: string, expira_en?: int, reto?: array, motivo?: string}
     */
    public static function resolver(?string $id, mixed $nonce, array $senales, bool $dispositivoConfiable = true): array
    {
        if (! is_string($id) || ! preg_match('/^[A-Za-z0-9]{32}$/', $id)) {
            return ['estado' => 'invalido', 'motivo' => 'desafio'];
        }

        // Cada desafío sirve una sola vez
        $desafio = Cache::pull("verifica:desafio:{$id}");
        if (! is_array($desafio)) {
            return ['estado' => 'invalido', 'motivo' => 'vencido'];
        }

        if (! self::pruebaValida($desafio['semilla'], (string) $nonce, (int) $desafio['dificultad'])) {
            return ['estado' => 'invalido', 'motivo' => 'prueba'];
        }

        $motivo = match (true) {
            self::esSospechoso($senales) => self::MOTIVO_SOSPECHA,
            ! empty($senales['sin_conexion']) => self::MOTIVO_SIN_CONEXION,
            ! $dispositivoConfiable => self::MOTIVO_NAVEGADOR_NUEVO,
            default => null,
        };

        if ($motivo !== null) {
            // Segundo paso: el reto minero. Al acertarlo se entrega el token.
            return ['estado' => 'reto', 'motivo' => $motivo, 'reto' => RetoMinero::crear()];
        }

        return ['estado' => 'ok'] + self::emitirToken();
    }

    /** Segundo paso, solo cuando resolver() pidió el reto minero. */
    public static function resolverReto(?string $retoId, array $respuesta): array
    {
        if (! RetoMinero::verificar($retoId, $respuesta)) {
            return ['estado' => 'invalido', 'motivo' => 'reto'];
        }

        return ['estado' => 'ok'] + self::emitirToken();
    }

    /** "Otro reto": cambia el reto actual por uno nuevo (solo si el actual sigue vigente). */
    public static function cambiarReto(?string $retoId): array
    {
        if (! RetoMinero::descartar($retoId)) {
            return ['estado' => 'invalido', 'motivo' => 'vencido'];
        }

        return ['estado' => 'reto', 'reto' => RetoMinero::crear()];
    }

    /** Gasta el token: true una sola vez. */
    public static function canjear(?string $token): bool
    {
        if (! is_string($token) || ! preg_match('/^' . self::PREFIJO_TOKEN . '[A-Za-z0-9]{48}$/', $token)) {
            return false;
        }

        return (bool) Cache::pull('verifica:token:' . hash('sha256', $token));
    }

    public static function pruebaValida(string $semilla, string $nonce, int $dificultad): bool
    {
        if (! preg_match('/^\d{1,12}$/', $nonce)) {
            return false;
        }

        $hash = hash('sha256', $semilla . $nonce, true);
        $bytesCompletos = intdiv($dificultad, 8);
        for ($i = 0; $i < $bytesCompletos; $i++) {
            if ($hash[$i] !== "\0") {
                return false;
            }
        }
        $resto = $dificultad % 8;

        return $resto === 0 || (ord($hash[$bytesCompletos]) >> (8 - $resto)) === 0;
    }

    /** Señales de que no es una persona usando el navegador. */
    public static function esSospechoso(array $senales): bool
    {
        $interacciones = (int) ($senales['movimientos'] ?? 0) + (int) ($senales['teclas'] ?? 0) + (int) ($senales['toques'] ?? 0);

        return ! empty($senales['automatizado'])                       // navigator.webdriver (Selenium, Puppeteer...)
            || (int) ($senales['tiempo_ms'] ?? 0) < 1200                 // marcó la casilla apenas cargó la página
            || $interacciones < 2                                       // ni mouse, ni teclado, ni toques
            || empty($senales['pantalla']);                              // sin tamaño de pantalla: no es un navegador real
    }

    private static function emitirToken(): array
    {
        $token = self::PREFIJO_TOKEN . Str::random(48);
        $segundos = (int) config('mantia.verifica.segundos_token', 120);
        Cache::put('verifica:token:' . hash('sha256', $token), true, $segundos);

        return ['token' => $token, 'expira_en' => $segundos];
    }
}
