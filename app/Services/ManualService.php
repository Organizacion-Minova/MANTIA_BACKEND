<?php

namespace App\Services;

use App\Models\User;
use App\Support\Roles;

/**
 * Manual de usuario por secciones (resources/manual/manual.json).
 *
 * Cada capítulo, sección y paso puede llevar una regla "acceso":
 *   'publico'            cualquiera, incluso sin iniciar sesión
 *   'sesion'             cualquier usuario con sesión
 *   'rol:A|B'            quien tenga alguno de esos roles (activo)
 *   'tool.view|tool.x'   quien tenga alguno de esos permisos
 *
 * El filtro se hace aquí, en el servidor: lo que un usuario no puede ver
 * (textos e imágenes) nunca sale hacia su navegador.
 */
class ManualService
{
    private const ACCIONES = ['view' => 'Ver', 'create' => 'Crear', 'update' => 'Editar', 'delete' => 'Eliminar'];

    /** Manual con solo lo que el usuario puede ver. null = visitante sin sesión. */
    public function paraUsuario(?User $usuario): array
    {
        $manual = $this->leer();
        $capitulos = [];

        foreach ($manual['capitulos'] as $capitulo) {
            if (! $this->puede($usuario, $capitulo['acceso'])) {
                continue;
            }

            $secciones = [];
            foreach ($capitulo['secciones'] as $seccion) {
                if ($this->puede($usuario, $seccion['acceso'])) {
                    $secciones[] = $this->filtrarSeccion($usuario, $seccion);
                }
            }

            // Un capítulo cuyas secciones quedaron todas ocultas no se muestra
            if ($capitulo['secciones'] !== [] && $secciones === []) {
                continue;
            }

            $filtrado = $this->filtrarSeccion($usuario, $capitulo);
            $filtrado['icono'] = $capitulo['icono'];
            $filtrado['secciones'] = $secciones;
            $capitulos[] = $filtrado;
        }

        return [
            'version' => $manual['version'],
            'rol' => Roles::principal($usuario),
            'capitulos' => $capitulos,
        ];
    }

    /** Ruta de una imagen, o null si no existe o no pertenece a una sección que el usuario pueda ver. */
    public function rutaImagen(?User $usuario, string $archivo): ?string
    {
        foreach ($this->paraUsuario($usuario)['capitulos'] as $capitulo) {
            foreach ([$capitulo, ...$capitulo['secciones']] as $seccion) {
                foreach ($seccion['bloques'] as $bloque) {
                    if ($bloque['tipo'] === 'imagen' && $bloque['archivo'] === $archivo) {
                        $ruta = self::rutaArchivo($archivo);

                        return is_file($ruta) ? $ruta : null;
                    }
                }
            }
        }

        return null;
    }

    public static function rutaArchivo(string $archivo): string
    {
        return resource_path('manual/imagenes/' . basename($archivo));
    }

    private function puede(?User $usuario, string $regla): bool
    {
        if ($regla === 'publico') {
            return true;
        }

        if (! $usuario) {
            return false;
        }

        if ($regla === 'sesion') {
            return true;
        }

        if (str_starts_with($regla, 'rol:')) {
            return $usuario->roles->where('is_active', true)
                ->whereIn('name', explode('|', substr($regla, 4)))
                ->isNotEmpty();
        }

        foreach (explode('|', $regla) as $permiso) {
            if ($usuario->can($permiso)) {
                return true;
            }
        }

        return false;
    }

    private function filtrarSeccion(?User $usuario, array $seccion): array
    {
        $ocultos = 0;
        $bloques = [];

        foreach ($seccion['bloques'] as $bloque) {
            if (! $this->puede($usuario, $bloque['acceso'] ?? 'publico')) {
                $ocultos++;
                continue;
            }

            if (isset($bloque['items'])) {
                $visibles = array_filter(
                    $bloque['items'],
                    fn ($item) => $this->puede($usuario, $item['acceso'] ?? 'publico')
                );
                $ocultos += count($bloque['items']) - count($visibles);

                if ($visibles === []) {
                    continue;
                }

                $bloque['items'] = array_values(array_map(fn ($item) => $item['texto'], $visibles));
            }

            unset($bloque['acceso']);
            $bloques[] = $bloque;
        }

        return [
            'id' => $seccion['id'],
            'titulo' => $seccion['titulo'],
            'ruta' => $seccion['ruta'] ?? null,
            'acciones' => $this->acciones($usuario, $seccion['modulo'] ?? null),
            'parcial' => $ocultos > 0,
            'bloques' => $this->sinSubtitulosVacios($bloques),
        ];
    }

    /** Qué puede hacer el usuario en el módulo de la sección: ['Ver', 'Crear'...]. */
    private function acciones(?User $usuario, ?string $modulo): array
    {
        if (! $usuario || ! $modulo) {
            return [];
        }

        // Ninguna ruta usa inspection.delete: anunciarlo confundiría al usuario
        $acciones = $modulo === 'inspection' ? array_diff_key(self::ACCIONES, ['delete' => '']) : self::ACCIONES;

        return array_values(array_filter(
            $acciones,
            fn ($accion) => $usuario->can("{$modulo}.{$accion}"),
            ARRAY_FILTER_USE_KEY
        ));
    }

    /** Quita los subtítulos que se quedaron sin contenido debajo. */
    private function sinSubtitulosVacios(array $bloques): array
    {
        $limpios = [];

        foreach ($bloques as $i => $bloque) {
            $siguiente = $bloques[$i + 1]['tipo'] ?? null;
            if ($bloque['tipo'] === 'subtitulo' && ($siguiente === null || $siguiente === 'subtitulo')) {
                continue;
            }
            $limpios[] = $bloque;
        }

        return $limpios;
    }

    private function leer(): array
    {
        return json_decode(file_get_contents(resource_path('manual/manual.json')), true, 512, JSON_THROW_ON_ERROR);
    }
}
