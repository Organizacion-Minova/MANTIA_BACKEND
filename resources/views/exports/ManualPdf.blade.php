@php
    // **negrita** del manual -> <strong> (el texto se escapa antes)
    $texto = fn ($t) => preg_replace('/\*\*(.+?)\*\*/u', '<strong>$1</strong>', e($t));
@endphp
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <title>Manual de usuario MANTIA CM</title>
    <style>
        @page { margin: 60px 50px 55px; }
        body { font-family: 'DejaVu Sans', sans-serif; font-size: 10px; color: #12201E; line-height: 1.45; }
        .portada { background: #063B38; color: #fff; padding: 60px 40px; margin-bottom: 20px; }
        .portada h1 { color: #fff; border: 0; font-size: 28px; margin: 0; }
        .portada p { margin: 6px 0 0; }
        h1 { font-size: 17px; color: #063B38; border-bottom: 2px solid #19C3A6; padding-bottom: 4px; }
        .capitulo { page-break-before: always; }
        h2 { font-size: 13px; color: #078F7B; margin: 16px 0 4px; page-break-after: avoid; }
        h3 { font-size: 11px; color: #078F7B; margin: 10px 0 3px; page-break-after: avoid; }
        p { margin: 4px 0; }
        .ruta { color: #50615D; font-size: 9px; }
        .nota { background: #E8F0EE; border-left: 3px solid #19C3A6; padding: 5px 8px; font-size: 9px; }
        img { width: 100%; border: 1px solid #CFDEDA; margin: 6px 0; }
        ol, ul { margin: 3px 0; padding-left: 20px; }
        table { width: 100%; border-collapse: collapse; margin: 6px 0; font-size: 8.5px; }
        th { background: #063B38; color: #fff; text-align: left; }
        th, td { border: 1px solid #CFDEDA; padding: 4px; }
        .indice td { border: 0; padding: 2px 4px; }
    </style>
</head>
<body>
    <div class="portada">
        <p>SENA · CENTRO NACIONAL MINERO</p>
        <h1>Manual de usuario MANTIA CM</h1>
        <p>Versión {{ $manual['version'] }} · Contenido para el rol: <strong>{{ $manual['rol'] ?? 'Sin rol' }}</strong></p>
        <p>Generado por {{ $generadoPor }} · {{ $fecha }}</p>
    </div>

    <h1>Contenido</h1>
    <table class="indice">
        @foreach ($manual['capitulos'] as $capitulo)
            <tr><td><strong>{{ $capitulo['id'] }}. {{ $capitulo['titulo'] }}</strong></td></tr>
            @foreach ($capitulo['secciones'] as $seccion)
                <tr><td>&nbsp;&nbsp;&nbsp;{{ $seccion['id'] }} {{ $seccion['titulo'] }}</td></tr>
            @endforeach
        @endforeach
    </table>

    @foreach ($manual['capitulos'] as $capitulo)
        <div class="capitulo">
            @foreach ([$capitulo, ...$capitulo['secciones']] as $n => $seccion)
                @if ($n === 0)
                    <h1>{{ $seccion['id'] }}. {{ $seccion['titulo'] }}</h1>
                @else
                    <h2>{{ $seccion['id'] }} {{ $seccion['titulo'] }}</h2>
                @endif

                @if ($seccion['ruta'])
                    <p class="ruta">Ruta: {{ $seccion['ruta'] }}</p>
                @endif

                @if ($seccion['acciones'])
                    <p class="ruta">Tu rol puede: {{ implode(', ', $seccion['acciones']) }}</p>
                @endif

                @if ($seccion['parcial'])
                    <p class="nota">Esta sección muestra solo lo que tu rol puede hacer. Algunos botones de la imagen pueden no estar disponibles para ti.</p>
                @endif

                @foreach ($seccion['bloques'] as $bloque)
                    @if ($bloque['tipo'] === 'subtitulo')
                        <h3>{{ $bloque['texto'] }}</h3>
                    @elseif ($bloque['tipo'] === 'parrafo')
                        <p>{!! $texto($bloque['texto']) !!}</p>
                    @elseif ($bloque['tipo'] === 'imagen')
                        <img src="{{ \App\Services\ManualService::rutaArchivo($bloque['archivo']) }}" alt="{{ $bloque['alt'] }}">
                    @elseif ($bloque['tipo'] === 'pasos')
                        <ol>@foreach ($bloque['items'] as $item)<li>{!! $texto($item) !!}</li>@endforeach</ol>
                    @elseif ($bloque['tipo'] === 'lista')
                        <ul>@foreach ($bloque['items'] as $item)<li>{!! $texto($item) !!}</li>@endforeach</ul>
                    @elseif ($bloque['tipo'] === 'tabla')
                        <table>
                            <tr>@foreach ($bloque['encabezado'] as $celda)<th>{{ $celda }}</th>@endforeach</tr>
                            @foreach ($bloque['filas'] as $fila)
                                <tr>@foreach ($fila as $celda)<td>{{ $celda }}</td>@endforeach</tr>
                            @endforeach
                        </table>
                    @endif
                @endforeach
            @endforeach
        </div>
    @endforeach
</body>
</html>
