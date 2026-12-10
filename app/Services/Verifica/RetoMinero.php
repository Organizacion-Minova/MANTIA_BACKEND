<?php

namespace App\Services\Verifica;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * Reto con temática minera de MANTIA Verifica (reemplaza las letras borrosas).
 * Solo se muestra cuando la casilla no basta: algo sospechoso, sin conexión o navegador nuevo.
 *
 * Dos tipos, al azar:
 *  - "arrastrar": arrastra el casco a la cabeza del minero. El minero aparece en un lugar distinto
 *    cada vez, entre otros objetos de la mina, dentro de un solo dibujo. El servidor revisa dónde
 *    se soltó el casco y que el recorrido parezca hecho a mano (varios puntos y algo de tiempo).
 *  - "elegir": elige la herramienta correcta ("¿Con qué se miden los gases?") entre cuatro dibujos.
 *    Las opciones tienen códigos aleatorios: la respuesta no está en la página.
 *
 * Los dibujos son SVG generados aquí con pequeñas variaciones (giro, tamaño, color y ruido)
 * para que no sean siempre idénticos. Cada reto sirve UNA sola vez y vence en 3 minutos.
 */
class RetoMinero
{
    public const SEGUNDOS = 180;
    public const ANCHO = 320;
    public const ALTO = 180;
    private const RADIO_ACIERTO = 26;

    private const HERRAMIENTAS = [
        'detector' => '¿Con qué se miden los gases dentro de la mina?',
        'casco' => '¿Qué protege la cabeza del minero?',
        'pico' => '¿Con qué se pica la roca?',
        'lampara' => '¿Qué se usa para alumbrar el túnel?',
        'extintor' => '¿Qué se usa para apagar un incendio?',
    ];

    /** Crea un reto y devuelve lo que ve el navegador (sin la respuesta). */
    public static function crear(?string $tipo = null): array
    {
        $tipo ??= random_int(0, 1) ? 'arrastrar' : 'elegir';
        $id = Str::random(32);

        [$publico, $respuesta] = $tipo === 'arrastrar' ? self::crearArrastrar() : self::crearElegir();
        Cache::put("verifica:reto:{$id}", ['tipo' => $tipo] + $respuesta, self::SEGUNDOS);

        return ['id' => $id, 'tipo' => $tipo, 'expira_en' => self::SEGUNDOS] + $publico;
    }

    /** Revisa la respuesta. El reto se borra siempre, acierte o no. */
    public static function verificar(?string $id, array $respuesta): bool
    {
        if (! is_string($id) || ! preg_match('/^[A-Za-z0-9]{32}$/', $id)) {
            return false;
        }

        $reto = Cache::pull("verifica:reto:{$id}");
        if (! is_array($reto)) {
            return false;
        }

        if ($reto['tipo'] === 'elegir') {
            return is_string($respuesta['opcion'] ?? null) && hash_equals($reto['correcta'], $respuesta['opcion']);
        }

        // arrastrar: dónde se soltó y cómo se movió
        $x = (float) ($respuesta['x'] ?? -1000);
        $y = (float) ($respuesta['y'] ?? -1000);
        $trayectoria = is_array($respuesta['trayectoria'] ?? null) ? $respuesta['trayectoria'] : [];

        return hypot($x - $reto['x'], $y - $reto['y']) <= self::RADIO_ACIERTO
            && self::trayectoriaHumana($trayectoria);
    }

    /** Recibido estando aquí: true si existe todavía (para "cambiar reto"). */
    public static function descartar(?string $id): bool
    {
        return is_string($id) && preg_match('/^[A-Za-z0-9]{32}$/', $id) && Cache::pull("verifica:reto:{$id}") !== null;
    }

    /** Al menos 4 puntos, al menos 200 ms y que de verdad se haya movido. */
    public static function trayectoriaHumana(array $puntos): bool
    {
        $puntos = array_values(array_filter($puntos, fn ($p) => is_array($p) && count($p) >= 3 && is_numeric($p[0]) && is_numeric($p[1]) && is_numeric($p[2])));
        if (count($puntos) < 4) {
            return false;
        }

        $duracion = (float) end($puntos)[2] - (float) $puntos[0][2];
        $recorrido = 0.0;
        for ($i = 1; $i < count($puntos); $i++) {
            $recorrido += hypot($puntos[$i][0] - $puntos[$i - 1][0], $puntos[$i][1] - $puntos[$i - 1][1]);
        }

        return $duracion >= 200 && $recorrido >= 40;
    }

    // ------------------------------------------------------------------ tipos

    private static function crearElegir(): array
    {
        $nombres = array_keys(self::HERRAMIENTAS);
        $objetivo = $nombres[random_int(0, count($nombres) - 1)];
        $otros = array_values(array_diff($nombres, [$objetivo]));
        shuffle($otros);
        $elegidas = array_merge([$objetivo], array_slice($otros, 0, 3));
        shuffle($elegidas);

        $correcta = '';
        $opciones = [];
        foreach ($elegidas as $nombre) {
            $codigo = Str::random(12);
            if ($nombre === $objetivo) {
                $correcta = $codigo;
            }
            $opciones[] = ['id' => $codigo, 'imagen' => self::uri(self::lienzo(80, 80, self::variar(self::dibujo($nombre), 40, 40)))];
        }

        return [
            ['pregunta' => self::HERRAMIENTAS[$objetivo], 'opciones' => $opciones],
            ['correcta' => $correcta],
        ];
    }

    private static function crearArrastrar(): array
    {
        // Cabeza del minero (donde va el casco), en la mitad derecha
        $mx = random_int(175, 285);
        $my = random_int(62, 110);

        $escena = self::fondoTunel();
        // Objetos de relleno en la parte izquierda y alrededor
        $escena .= self::variar(self::dibujo('carro'), random_int(80, 140), random_int(140, 152), 0.8);
        $escena .= self::variar(self::dibujo('roca'), random_int(20, 300), random_int(150, 168), 0.7);
        $escena .= self::variar(self::dibujo('roca'), random_int(20, 300), random_int(150, 168), 0.6);
        $escena .= self::variar(self::dibujo('lampara'), random_int(120, 160), random_int(30, 50), 0.5);
        $escena .= self::minero($mx, $my);
        $escena .= self::ruido(self::ANCHO, self::ALTO, 30);

        return [
            [
                'escena' => self::uri(self::lienzo(self::ANCHO, self::ALTO, $escena)),
                'ancho' => self::ANCHO,
                'alto' => self::ALTO,
                'casco' => self::uri(self::lienzo(56, 40, self::variar(self::dibujo('casco'), 28, 24, 0.85, 4))),
                'inicio' => ['x' => random_int(28, 60), 'y' => random_int(40, 110)],
            ],
            ['x' => $mx, 'y' => $my - 14],
        ];
    }

    // ------------------------------------------------------------------ dibujos

    private static function dibujo(string $nombre): string
    {
        $amarillo = ['#f5b800', '#f2a900', '#ffc61a'][random_int(0, 2)];

        return match ($nombre) {
            'casco' => "<path d='M-24 8 Q-24 -20 0 -22 Q24 -20 24 8 Z' fill='{$amarillo}' stroke='#7a5a00' stroke-width='2'/>"
                . "<rect x='-30' y='6' width='60' height='7' rx='3' fill='{$amarillo}' stroke='#7a5a00' stroke-width='2'/>"
                . "<path d='M-4 -21 L4 -21 L3 6 L-3 6 Z' fill='#e09a00'/>"
                . "<circle cx='0' cy='-6' r='6' fill='#fff7c2' stroke='#7a5a00' stroke-width='2'/>",
            'detector' => "<rect x='-15' y='-24' width='30' height='46' rx='6' fill='#2f3b45' stroke='#111' stroke-width='2'/>"
                . "<rect x='-10' y='-18' width='20' height='14' rx='2' fill='#7ee0c6'/>"
                . "<path d='M-7 -8 L-3 -13 L1 -9 L7 -15' fill='none' stroke='#103' stroke-width='2'/>"
                . "<circle cx='-6' cy='6' r='3' fill='#e33'/><circle cx='6' cy='6' r='3' fill='#3c3'/>"
                . "<rect x='-3' y='-34' width='6' height='11' fill='#555'/>",
            'pico' => "<line x1='-18' y1='22' x2='14' y2='-14' stroke='#8a5a2b' stroke-width='6' stroke-linecap='round'/>"
                . "<path d='M-6 -26 Q14 -22 28 -4 L24 0 Q12 -14 -8 -20 Z' fill='#9aa3ab' stroke='#444' stroke-width='2'/>",
            'lampara' => "<rect x='-12' y='-14' width='24' height='30' rx='4' fill='#c9d2d9' stroke='#333' stroke-width='2'/>"
                . "<rect x='-8' y='-10' width='16' height='20' rx='3' fill='#ffe066'/>"
                . "<path d='M-9 -14 Q0 -30 9 -14' fill='none' stroke='#333' stroke-width='3'/>"
                . "<rect x='-14' y='16' width='28' height='5' rx='2' fill='#333'/>",
            'extintor' => "<rect x='-11' y='-16' width='22' height='40' rx='8' fill='#d62828' stroke='#7a0b0b' stroke-width='2'/>"
                . "<rect x='-5' y='-24' width='10' height='9' fill='#333'/>"
                . "<path d='M5 -22 Q22 -24 20 -6' fill='none' stroke='#222' stroke-width='3'/>"
                . "<rect x='-9' y='-2' width='18' height='10' fill='#fff'/>",
            'carro' => "<path d='M-34 -16 L34 -16 L26 12 L-26 12 Z' fill='#7d6b5a' stroke='#3c3127' stroke-width='3'/>"
                . "<circle cx='-16' cy='16' r='7' fill='#333'/><circle cx='16' cy='16' r='7' fill='#333'/>"
                . "<path d='M-26 -16 Q-12 -30 4 -20 Q18 -30 28 -16 Z' fill='#5b5b5b'/>",
            'roca' => "<path d='M-22 10 L-16 -8 L-2 -14 L14 -10 L22 6 L10 14 L-12 14 Z' fill='#6e6259' stroke='#3e3630' stroke-width='2'/>",
            default => '',
        };
    }

    /** Minero sin casco; ($x, $y) es el centro de su cabeza. */
    private static function minero(int $x, int $y): string
    {
        $chaleco = ['#ff7a1a', '#ff8c00', '#f26b1d'][random_int(0, 2)];
        $piel = ['#f1c27d', '#c68642', '#8d5524', '#e0ac69'][random_int(0, 3)];
        $giro = random_int(-6, 6);

        return "<g transform='translate({$x} {$y}) rotate({$giro})'>"
            . "<rect x='-9' y='44' width='8' height='28' fill='#2d3e50'/><rect x='2' y='44' width='8' height='28' fill='#2d3e50'/>"
            . "<rect x='-12' y='70' width='12' height='6' rx='2' fill='#222'/><rect x='1' y='70' width='12' height='6' rx='2' fill='#222'/>"
            . "<rect x='-16' y='12' width='32' height='36' rx='7' fill='{$chaleco}'/>"
            . "<rect x='-16' y='26' width='32' height='4' fill='#e9f1f2'/><rect x='-16' y='36' width='32' height='4' fill='#e9f1f2'/>"
            . "<rect x='-26' y='14' width='10' height='26' rx='5' fill='{$chaleco}'/><rect x='16' y='14' width='10' height='26' rx='5' fill='{$chaleco}'/>"
            . "<circle cx='0' cy='0' r='13' fill='{$piel}' stroke='#5a3b1a' stroke-width='1.5'/>"
            . "<circle cx='-4' cy='-1' r='1.6' fill='#222'/><circle cx='4' cy='-1' r='1.6' fill='#222'/>"
            . "<path d='M-4 6 Q0 9 4 6' fill='none' stroke='#5a3b1a' stroke-width='1.5'/>"
            . "<rect x='-10' y='11' width='20' height='3' fill='#888' opacity='0.6'/>"
            . '</g>';
    }

    private static function fondoTunel(): string
    {
        $w = self::ANCHO;
        $h = self::ALTO;

        return "<rect width='{$w}' height='{$h}' fill='#3b332c'/>"
            . "<path d='M0 {$h} L0 60 Q" . ($w / 2) . ' ' . random_int(-30, 10) . " {$w} 60 L{$w} {$h} Z' fill='#5a4e43'/>"
            . "<rect y='" . ($h - 18) . "' width='{$w}' height='18' fill='#2a241f'/>"
            . "<line x1='0' y1='" . ($h - 10) . "' x2='{$w}' y2='" . ($h - 10) . "' stroke='#8c8c8c' stroke-width='2'/>"
            . "<line x1='0' y1='" . ($h - 4) . "' x2='{$w}' y2='" . ($h - 4) . "' stroke='#8c8c8c' stroke-width='2'/>";
    }

    // ------------------------------------------------------------------ utilidades

    /** Ubica un dibujo en (x, y) con giro, tamaño y tono un poco distintos cada vez. */
    private static function variar(string $dibujo, float $x, float $y, float $escala = 1.0, int $giroMax = 12): string
    {
        $giro = random_int(-$giroMax, $giroMax);
        $e = round($escala * (random_int(90, 110) / 100), 2);
        $tono = random_int(-12, 12);

        return "<g transform='translate({$x} {$y}) rotate({$giro}) scale({$e})' style='filter:hue-rotate({$tono}deg)'>{$dibujo}</g>";
    }

    private static function ruido(int $ancho, int $alto, int $cantidad): string
    {
        $svg = '';
        for ($i = 0; $i < $cantidad; $i++) {
            $svg .= "<circle cx='" . random_int(0, $ancho) . "' cy='" . random_int(0, $alto) . "' r='" . (random_int(5, 18) / 10) . "' fill='#d8cfc4' opacity='0." . random_int(2, 5) . "'/>";
        }

        return $svg;
    }

    private static function lienzo(int $ancho, int $alto, string $contenido): string
    {
        return "<svg xmlns='http://www.w3.org/2000/svg' width='{$ancho}' height='{$alto}' viewBox='0 0 {$ancho} {$alto}'>{$contenido}</svg>";
    }

    private static function uri(string $svg): string
    {
        return 'data:image/svg+xml;base64,' . base64_encode($svg);
    }
}
