<?php
declare(strict_types=1);
// Piezas de interfaz del panel (íconos, avatares, etiquetas). Las incluye index.php.
if (!function_exists('e')) {
    http_response_code(404);
    exit;
}

/** Íconos de línea (estilo Lucide), en SVG para no depender de nada externo. */
function icon(string $name): string
{
    $paths = [
        'dashboard' => '<rect width="7" height="9" x="3" y="3" rx="1"/><rect width="7" height="5" x="14" y="3" rx="1"/><rect width="7" height="9" x="14" y="12" rx="1"/><rect width="7" height="5" x="3" y="16" rx="1"/>',
        'car' => '<path d="M19 17h2c.6 0 1-.4 1-1v-3c0-.9-.7-1.7-1.5-1.9C18.7 10.6 16 10 16 10s-1.3-1.4-2.2-2.3c-.5-.4-1.1-.7-1.8-.7H5c-.6 0-1.1.4-1.4.9l-1.4 2.9A3.7 3.7 0 0 0 2 12v4c0 .6.4 1 1 1h2"/><circle cx="7" cy="17" r="2"/><path d="M9 17h6"/><circle cx="17" cy="17" r="2"/>',
        'users' => '<path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M22 21v-2a4 4 0 0 0-3-3.87"/><path d="M16 3.13a4 4 0 0 1 0 7.75"/>',
        'link' => '<path d="M10 13a5 5 0 0 0 7.54.54l3-3a5 5 0 0 0-7.07-7.07l-1.72 1.71"/><path d="M14 11a5 5 0 0 0-7.54-.54l-3 3a5 5 0 0 0 7.07 7.07l1.71-1.71"/>',
        'flag' => '<path d="M4 15s1-1 4-1 5 2 8 2 4-1 4-1V3s-1 1-4 1-5-2-8-2-4 1-4 1z"/><path d="M4 22v-7"/>',
        'activity' => '<path d="M22 12h-4l-3 9L9 3l-3 9H2"/>',
        'logout' => '<path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4"/><path d="m16 17 5-5-5-5"/><path d="M21 12H9"/>',
        'star' => '<path d="m12 2 3.09 6.26L22 9.27l-5 4.87 1.18 6.88L12 17.77l-6.18 3.25L7 14.14 2 9.27l6.91-1.01z"/>',
        'inbox' => '<path d="M22 12h-6l-2 3h-4l-2-3H2"/><path d="M5.45 5.11 2 12v6a2 2 0 0 0 2 2h16a2 2 0 0 0 2-2v-6l-3.45-6.89A2 2 0 0 0 16.76 4H7.24a2 2 0 0 0-1.79 1.11z"/>',
        'search' => '<circle cx="11" cy="11" r="8"/><path d="m21 21-4.3-4.3"/>',
        'refresh' => '<path d="M21 12a9 9 0 1 1-3-6.7L21 8"/><path d="M21 3v5h-5"/>',
        'arrow' => '<path d="M5 12h14"/><path d="m12 5 7 7-7 7"/>',
        'map' => '<path d="M20 10c0 6-8 12-8 12s-8-6-8-12a8 8 0 0 1 16 0Z"/><circle cx="12" cy="10" r="3"/>',
    ];
    return '<svg class="ico" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">'
        . ($paths[$name] ?? '') . '</svg>';
}

/** Enlace a una vista con filtros. */
function link_to(string $view, array $extra = []): string
{
    return 'index.php?' . http_build_query(['v' => $view] + $extra);
}

function avatar(string $name): string
{
    $tone = abs(crc32($name)) % 8 + 1;
    return '<span class="avatar a' . $tone . '" aria-hidden="true">' . e(iniciales($name)) . '</span>';
}

function persona(string $name, ?string $detail = null): string
{
    return '<div class="persona">' . avatar($name) . '<div><strong>' . e($name) . '</strong>'
        . ($detail ? '<small>' . e($detail) . '</small>' : '') . '</div></div>';
}

/** Avatares apilados con los nombres en el título. */
function avatares(array $names): string
{
    $out = '<div class="pila" title="' . e(implode(', ', $names)) . '">';
    foreach (array_slice($names, 0, 4) as $n) {
        $out .= avatar($n);
    }
    if (count($names) > 4) {
        $out .= '<span class="avatar mas">+' . (count($names) - 4) . '</span>';
    }
    $text = count($names) === 1 ? $names[0] : count($names) . ' pasajeros';
    return $out . '<span class="pila-txt">' . e($text) . '</span></div>';
}

function estado(string $status): string
{
    $labels = ['ACTIVO' => 'Activo', 'LLENO' => 'Lleno', 'PASADO' => 'Ya salió', 'CANCELADO' => 'Cancelado',
        'COMPLETADO' => 'Completado', 'ABIERTO' => 'Abierto', 'RESUELTO' => 'Resuelto',
        'PENDING' => 'Pendiente', 'ACCEPTED' => 'Aceptada', 'REJECTED' => 'Rechazada'];
    return '<span class="estado ' . e(strtolower($status)) . '"><i></i>' . e($labels[$status] ?? $status) . '</span>';
}

function lugares(int $n): string
{
    return $n === 1 ? '1 lugar libre' : $n . ' lugares libres';
}

function rating(?float $value, int $count): string
{
    return $value === null ? '<span class="suave">—</span>'
        : '<span class="calif">★ ' . number_format($value, 1) . '</span> <span class="suave">(' . $count . ')</span>';
}

function kpi(string $label, string $value, string $detail, string $ic, string $tone, ?string $href): string
{
    $tag = $href ? 'a href="' . e($href) . '"' : 'div';
    $close = $href ? 'a' : 'div';
    return '<' . $tag . ' class="kpi' . ($tone === 'rojo' ? ' alerta' : '') . '"><span class="kpi-ico ' . $tone . '">' . icon($ic) . '</span>'
        . '<span class="kpi-label">' . e($label) . '</span><strong>' . e($value) . '</strong><small>' . e($detail) . '</small></' . $close . '>';
}

function vacio(string $text): string
{
    return '<div class="vacio">' . icon('inbox') . '<p>' . e($text) . '</p></div>';
}

function buscador(string $placeholder, string $attr = 'data-buscar'): string
{
    return '<label class="buscador">' . icon('search') . '<input type="search" placeholder="' . e($placeholder) . '" ' . $attr . ' aria-label="' . e($placeholder) . '"></label>';
}

function filtros(string $view, array $options, string $current, callable $count): string
{
    $out = '<nav class="segmentos" aria-label="Filtros">';
    foreach ($options as $key => $label) {
        $out .= '<a href="' . e(link_to($view, ['f' => $key])) . '"' . ($key === $current ? ' aria-current="true"' : '') . '>'
            . e($label) . ' <b>' . (int) $count($key) . '</b></a>';
    }
    return $out . '</nav>';
}

function map_block(PanelData $p, array $rides, string $empty): void
{
    $data = $p->mapRides($rides);
    if (!$data) {
        echo vacio($empty);
        return;
    }
    // Lista de viajes a la izquierda y mapa a la derecha; la arma panel-mapa.js.
    echo '<div class="explorador"><div class="explorador-lista">' . buscador('Buscar viaje', 'data-buscar-viaje')
        . '<ul id="mapa-lista" class="viajes-lista" aria-label="Viajes del mapa"></ul></div>'
        . '<div class="explorador-mapa"><div id="mapa" class="mapa" role="region" aria-label="Mapa de rutas"></div>'
        . '<div id="mapa-detalle" class="detalle" hidden></div></div></div>';
    echo '<script type="application/json" id="mapa-datos">'
        . json_encode($data, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT)
        . '</script>';
}

const CHART_SERIES = ['rides' => 'Viajes publicados', 'requests' => 'Solicitudes', 'matches' => 'Matches'];

function chart_legend(): string
{
    $out = '<div class="leyenda">';
    foreach (CHART_SERIES as $key => $label) {
        $out .= '<span><i class="serie-' . $key . '"></i>' . e($label) . '</span>';
    }
    return $out . '</div>';
}

/** Barras agrupadas por día, en SVG (sin JavaScript). */
function daily_chart(array $series): string
{
    $max = 2;
    foreach ($series as $row) {
        $max = max($max, ...array_values($row));
    }
    $max += $max % 2; // par, para que la línea de en medio sea un entero
    $w = 1000; $h = 240; $top = 10; $bottom = 28; $left = 34;
    $slot = ($w - $left) / count($series);
    $bar = min(14, ($slot - 14) / 3);
    $svg = '<svg viewBox="0 0 ' . $w . ' ' . $h . '" class="grafica" role="img" aria-label="Actividad por día">';
    foreach ([0, 0.5, 1] as $f) {
        $y = $top + ($h - $top - $bottom) * (1 - $f);
        $svg .= '<line x1="' . $left . '" x2="' . $w . '" y1="' . $y . '" y2="' . $y . '" class="guia"/>'
            . '<text x="' . ($left - 10) . '" y="' . ($y + 4) . '" class="eje" text-anchor="end">' . (int) ($max * $f) . '</text>';
    }
    $i = 0;
    foreach ($series as $day => $row) {
        $x0 = $left + $i * $slot + ($slot - 3 * $bar - 6) / 2;
        $j = 0;
        foreach (CHART_SERIES as $key => $label) {
            $v = $row[$key];
            $bh = max($v > 0 ? 3 : 0, ($h - $top - $bottom) * $v / $max);
            $svg .= '<rect class="serie-' . $key . '" x="' . round($x0 + $j * ($bar + 3), 1) . '" y="' . round($h - $bottom - $bh, 1)
                . '" width="' . round($bar, 1) . '" height="' . round($bh, 1) . '" rx="3"><title>'
                . e(date('d/m', strtotime($day)) . ' · ' . $label . ': ' . $v) . '</title></rect>';
            $j++;
        }
        if ($i % 2 === (count($series) - 1) % 2) {
            $svg .= '<text x="' . round($left + $i * $slot + $slot / 2, 1) . '" y="' . ($h - 6) . '" class="eje" text-anchor="middle">'
                . date('d/m', strtotime($day)) . '</text>';
        }
        $i++;
    }
    return $svg . '</svg>';
}
