<?php
declare(strict_types=1);
require dirname(__DIR__) . '/app/bootstrap.php';
require dirname(__DIR__) . '/app/auth.php';
require dirname(__DIR__) . '/app/panel.php';
require_admin();
header('X-Frame-Options: DENY');
header('Cache-Control: no-store');
header("Content-Security-Policy: default-src 'self'; script-src 'self' https://unpkg.com; "
    . "style-src 'self' https://unpkg.com; img-src 'self' data: https://unpkg.com https://tile.openstreetmap.org; "
    . "connect-src 'self' https://router.project-osrm.org; frame-ancestors 'none'; form-action 'self'; base-uri 'none'");

$pdo = db();
$p = new PanelData($pdo);
$k = $p->kpis();

$views = [
    'resumen' => 'Resumen', 'viajes' => 'Viajes', 'usuarios' => 'Usuarios',
    'matches' => 'Matches', 'reportes' => 'Reportes y reseñas', 'actividad' => 'Actividad',
];
$view = isset($views[$_GET['v'] ?? '']) ? $_GET['v'] : 'resumen';

$events = $pdo->query(
    "SELECT event, payload, received_at FROM events WHERE event NOT LIKE 'sync.%' ORDER BY id DESC LIMIT "
    . ($view === 'actividad' ? 150 : 8)
)->fetchAll();
$lastEvent = $pdo->query('SELECT MAX(received_at) FROM events')->fetchColumn();
$synced = (int) $pdo->query("SELECT COUNT(*) FROM events WHERE event LIKE 'sync.%'")->fetchColumn() > 0;

/** Enlace a una vista conservando el resto de filtros que se pasen. */
function link_to(string $view, array $extra = []): string
{
    return 'index.php?' . http_build_query(['v' => $view] + $extra);
}

function estado(string $status): string
{
    $labels = ['ACTIVO' => 'Activo', 'LLENO' => 'Lleno', 'PASADO' => 'Ya salió', 'CANCELADO' => 'Cancelado',
        'COMPLETADO' => 'Completado', 'ABIERTO' => 'Abierto', 'RESUELTO' => 'Resuelto',
        'PENDING' => 'Pendiente', 'ACCEPTED' => 'Aceptada', 'REJECTED' => 'Rechazada'];
    return '<span class="estado ' . e(strtolower($status)) . '">' . e($labels[$status] ?? $status) . '</span>';
}

function lugares(int $n): string
{
    return $n === 1 ? '1 lugar libre' : $n . ' lugares libres';
}

function rating(?float $value, int $count): string
{
    return $value === null ? '<span class="suave">—</span>' : number_format($value, 1) . ' ★ <span class="suave">(' . $count . ')</span>';
}

function map_block(PanelData $p, array $rides, string $empty): void
{
    $data = $p->mapRides($rides);
    if (!$data) {
        echo '<p class="vacio">' . e($empty) . '</p>';
        return;
    }
    echo '<div id="mapa" class="mapa" role="img" aria-label="Mapa de rutas"></div>';
    echo '<script type="application/json" id="mapa-datos">'
        . json_encode($data, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT)
        . '</script>';
}

/** Gráfica de barras agrupadas en SVG (sin JavaScript). */
function daily_chart(array $series): string
{
    $keys = ['rides' => 'Viajes publicados', 'requests' => 'Solicitudes', 'matches' => 'Matches'];
    $max = 2;
    foreach ($series as $row) {
        $max = max($max, ...array_values($row));
    }
    $max += $max % 2; // par, para que la línea de en medio sea un entero
    $w = 1000; $h = 220; $top = 12; $bottom = 26; $left = 28;
    $slot = ($w - $left) / count($series);
    $bar = min(16, ($slot - 12) / 3);
    $svg = '<svg viewBox="0 0 ' . $w . ' ' . $h . '" class="grafica" role="img" aria-label="Actividad por día">';
    foreach ([0, 0.5, 1] as $f) {
        $y = $top + ($h - $top - $bottom) * (1 - $f);
        $svg .= '<line x1="' . $left . '" x2="' . $w . '" y1="' . $y . '" y2="' . $y . '" class="guia"/>'
            . '<text x="' . ($left - 6) . '" y="' . ($y + 4) . '" class="eje" text-anchor="end">' . (int) ($max * $f) . '</text>';
    }
    $i = 0;
    foreach ($series as $day => $row) {
        $x0 = $left + $i * $slot + ($slot - 3 * $bar - 4) / 2;
        $j = 0;
        foreach ($keys as $key => $label) {
            $v = $row[$key];
            $bh = ($h - $top - $bottom) * $v / $max;
            $svg .= '<rect class="serie-' . $key . '" x="' . round($x0 + $j * ($bar + 2), 1) . '" y="' . round($h - $bottom - $bh, 1)
                . '" width="' . round($bar, 1) . '" height="' . round($bh, 1) . '" rx="2"><title>'
                . e(date('d/m', strtotime($day)) . ' · ' . $label . ': ' . $v) . '</title></rect>';
            $j++;
        }
        if ($i % 2 === (count($series) - 1) % 2) {
            $svg .= '<text x="' . round($left + $i * $slot + $slot / 2, 1) . '" y="' . ($h - 8) . '" class="eje" text-anchor="middle">'
                . date('d/m', strtotime($day)) . '</text>';
        }
        $i++;
    }
    $svg .= '</svg><div class="leyenda">';
    foreach ($keys as $key => $label) {
        $svg .= '<span><i class="serie-' . $key . '"></i>' . e($label) . '</span>';
    }
    return $svg . '</div>';
}

$ridesFilter = ['todos' => 'Todos', 'ACTIVO' => 'Activos', 'LLENO' => 'Llenos', 'PASADO' => 'Ya salieron', 'CANCELADO' => 'Cancelados'];
$usersFilter = ['todos' => 'Todos', 'conductores' => 'Conductores', 'pasajeros' => 'Pasajeros'];
?><!doctype html>
<html lang="es"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<meta name="robots" content="noindex">
<?php if (in_array($view, ['resumen', 'actividad'], true)): ?><meta http-equiv="refresh" content="60"><?php endif; ?>
<title>CURides · <?= e($views[$view]) ?></title>
<link rel="icon" type="image/png" href="../assets/favicon.png">
<link rel="stylesheet" href="../estilo.css">
<?php if (in_array($view, ['resumen', 'viajes'], true)): ?>
<link rel="stylesheet" href="https://unpkg.com/leaflet@1.9.4/dist/leaflet.css" integrity="sha256-p4NxAoJBhIIN+hmNHrzRCf9tD/miZyoHS5obTRR9BMY=" crossorigin="">
<script defer src="https://unpkg.com/leaflet@1.9.4/dist/leaflet.js" integrity="sha256-20nQCchB9co0qIjJZRGuk2/Z9VM+kNiyxNV1lvTlZBo=" crossorigin=""></script>
<script defer src="../assets/panel-mapa.js"></script>
<?php endif; ?>
</head>
<body class="panel">
<header class="barra">
  <a class="marca" href="index.php"><img src="../assets/logo.png" alt="" width="28" height="28">CURides <span>Panel</span></a>
  <nav class="pestanas" aria-label="Secciones">
    <?php foreach ($views as $key => $label): ?>
      <a href="<?= e(link_to($key)) ?>"<?= $key === $view ? ' aria-current="page"' : '' ?>><?= e($label) ?>
        <?php if ($key === 'reportes' && $k['open_reports'] > 0): ?><b class="globo"><?= $k['open_reports'] ?></b><?php endif; ?></a>
    <?php endforeach; ?>
  </nav>
  <form method="post" action="logout.php"><input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>"><button class="secundario">Salir</button></form>
</header>
<main>
  <p class="nota">Último evento: <?= $lastEvent ? e(fecha_corta($lastEvent)) : 'ninguno aún' ?>
    <?php if (!$synced): ?> · <strong>Aún no se sincronizan los datos anteriores al webhook.</strong><?php endif; ?></p>

<?php if ($view === 'resumen'): ?>
  <section class="kpis">
    <a class="kpi" href="<?= e(link_to('usuarios')) ?>"><span>Usuarios</span><strong><?= $k['users'] ?></strong>
      <small><?= $k['drivers'] ?> conductores · <?= $k['passengers'] ?> pasajeros</small></a>
    <a class="kpi" href="<?= e(link_to('viajes', ['f' => 'ACTIVO'])) ?>"><span>Viajes activos</span><strong><?= $k['active_rides'] ?></strong>
      <small><?= $k['rides'] ?> publicados en total</small></a>
    <div class="kpi"><span>Solicitudes</span><strong><?= $k['requests'] ?></strong>
      <small><?= $k['pending'] ?> pendientes<?= $k['acceptance'] !== null ? ' · ' . $k['acceptance'] . '% aceptadas' : '' ?></small></div>
    <a class="kpi" href="<?= e(link_to('matches')) ?>"><span>Matches activos</span><strong><?= $k['active_matches'] ?></strong>
      <small><?= $k['completed'] ?> viajes completados</small></a>
    <a class="kpi<?= $k['open_reports'] > 0 ? ' alerta' : '' ?>" href="<?= e(link_to('reportes')) ?>"><span>Reportes abiertos</span>
      <strong><?= $k['open_reports'] ?></strong><small><?= count($p->reports) ?> en total</small></a>
    <a class="kpi" href="<?= e(link_to('reportes')) ?>"><span>Calificación promedio</span>
      <strong><?= $k['rating'] !== null ? number_format($k['rating'], 1) . ' ★' : '—' ?></strong><small><?= $k['ratings'] ?> reseñas</small></a>
  </section>

  <div class="columnas">
    <section class="caja ancha"><h2>Actividad de los últimos 14 días</h2><?= daily_chart($p->daily()) ?></section>
    <section class="caja ancha"><h2>Mapa de viajes activos</h2>
      <?php map_block($p, array_filter($p->rides, fn ($r) => in_array($r['estado'], ['ACTIVO', 'LLENO'], true)), 'No hay viajes activos con ubicación.'); ?></section>
    <section class="caja"><h2>Próximas salidas</h2>
      <?php $up = $p->upcoming(); if (!$up): ?><p class="vacio">Sin salidas programadas.</p><?php else: ?>
      <ul class="lista"><?php foreach ($up as $r): ?>
        <li><strong><?= e(fecha_salida($r['departure_time'])) ?></strong> <?= e($r['origin_name']) ?> → <?= e($r['destination_name']) ?>
          <span class="suave"><?= e($p->name($r['driver_id'])) ?> · <?= lugares((int) $r['available_seats']) ?></span></li>
      <?php endforeach; ?></ul><?php endif; ?></section>
    <section class="caja"><h2>Rutas más publicadas</h2>
      <?php $top = $p->topRoutes(); if (!$top): ?><p class="vacio">Todavía no hay viajes.</p><?php else: $mx = max($top); ?>
      <ul class="lista barras"><?php foreach ($top as $route => $n): ?>
        <li><span><?= e($route) ?></span><svg class="barra-n" viewBox="0 0 100 8" preserveAspectRatio="none" aria-hidden="true">
          <rect width="100" height="8" rx="4" class="pista"/><rect width="<?= round(100 * $n / $mx, 1) ?>" height="8" rx="4" class="valor"/></svg><b><?= $n ?></b></li>
      <?php endforeach; ?></ul><?php endif; ?></section>
    <section class="caja ancha"><h2>Actividad reciente <a class="mas" href="<?= e(link_to('actividad')) ?>">Ver todo</a></h2>
      <?php include __DIR__ . '/_eventos.php'; ?></section>
  </div>

<?php elseif ($view === 'viajes'):
    $f = isset($ridesFilter[$_GET['f'] ?? '']) ? $_GET['f'] : 'todos';
    $rows = array_filter($p->rides, fn ($r) => $f === 'todos' || $r['estado'] === $f); ?>
  <nav class="filtros" aria-label="Filtrar viajes"><?php foreach ($ridesFilter as $key => $label):
      $n = $key === 'todos' ? count($p->rides) : count(array_filter($p->rides, fn ($r) => $r['estado'] === $key)); ?>
    <a href="<?= e(link_to('viajes', ['f' => $key])) ?>"<?= $key === $f ? ' aria-current="true"' : '' ?>><?= e($label) ?> <b><?= $n ?></b></a>
  <?php endforeach; ?></nav>
  <section class="caja"><?php map_block($p, $rows, 'Ningún viaje de este filtro tiene ubicación.'); ?></section>
  <section><?php if (!$rows): ?><p class="vacio">No hay viajes en este filtro.</p><?php else: ?>
    <table><thead><tr><th>Salida</th><th>Ruta</th><th>Conductor</th><th>Lugares libres</th><th>Solicitudes</th><th>Pasajeros</th><th>Estado</th></tr></thead><tbody>
    <?php foreach ($rows as $r): $st = $p->rideStats($r['ride_id']); $driver = $p->users[$r['driver_id']] ?? null; ?>
      <tr><td><?= e(fecha_salida($r['departure_time'])) ?><?php if (($r['recurring'] ?? 'NONE') !== 'NONE'): ?><br><span class="suave">se repite</span><?php endif; ?></td>
      <td><?= e($r['origin_name']) ?> → <?= e($r['destination_name']) ?></td>
      <td><?= e($p->name($r['driver_id'])) ?><?php if ($driver && $driver['major']): ?><br><span class="suave"><?= e($driver['major']) ?></span><?php endif; ?></td>
      <td><?= e((string) $r['available_seats']) ?></td>
      <td><?= $st['requests'] ?><?= $st['pending'] ? ' <span class="suave">(' . $st['pending'] . ' pendientes)</span>' : '' ?></td>
      <td><?= $st['passengers'] ? e(implode(', ', $st['passengers'])) : '<span class="suave">—</span>' ?></td>
      <td><?= estado($r['estado']) ?></td></tr>
    <?php endforeach; ?></tbody></table><?php endif; ?></section>

<?php elseif ($view === 'usuarios'):
    $f = isset($usersFilter[$_GET['f'] ?? '']) ? $_GET['f'] : 'todos';
    $rows = array_filter($p->users, fn ($u) => !$u['deleted_at']
        && ($f === 'todos' || ($f === 'conductores') === ((int) $u['is_driver'] === 1)));
    uasort($rows, fn ($a, $b) => strcmp((string) $b['registered_at'], (string) $a['registered_at'])); ?>
  <nav class="filtros" aria-label="Vista de usuarios"><?php foreach ($usersFilter as $key => $label): ?>
    <a href="<?= e(link_to('usuarios', ['f' => $key])) ?>"<?= $key === $f ? ' aria-current="true"' : '' ?>><?= e($label) ?></a>
  <?php endforeach; ?></nav>
  <section><?php if (!$rows): ?><p class="vacio">No hay usuarios en esta vista.</p><?php else: ?>
    <table><thead><tr><th>Nombre</th><th>Carrera</th><?php if ($f === 'todos'): ?><th>Rol</th><?php endif; ?><th>Registro</th>
      <?php if ($f !== 'pasajeros'): ?><th>Viajes publicados</th><th>Pasajeros llevados</th><?php endif; ?>
      <?php if ($f !== 'conductores'): ?><th>Solicitudes</th><th>Viajes como pasajero</th><?php endif; ?>
      <th>Calificación</th><th>Reportes recibidos</th></tr></thead><tbody>
    <?php foreach ($rows as $id => $u): $st = $p->userStats((string) $id); ?>
      <tr><td><?= e($p->name((string) $id)) ?></td><td><?= e($u['major']) ?></td>
      <?php if ($f === 'todos'): ?><td><?= (int) $u['is_driver'] === 1 ? 'Conductor' : 'Pasajero' ?></td><?php endif; ?>
      <td><?= e(fecha_corta($u['registered_at'])) ?></td>
      <?php if ($f !== 'pasajeros'): ?><td><?= $st['rides'] ?></td><td><?= $st['carried'] ?></td><?php endif; ?>
      <?php if ($f !== 'conductores'): ?><td><?= $st['sent'] ?><?= $st['sent'] ? ' <span class="suave">(' . $st['accepted'] . ' aceptadas)</span>' : '' ?></td><td><?= $st['trips'] ?></td><?php endif; ?>
      <td><?= rating($st['rating'], $st['ratings']) ?></td>
      <td><?= $st['reported'] ? '<span class="error">' . $st['reported'] . '</span>' : '0' ?></td></tr>
    <?php endforeach; ?></tbody></table><?php endif; ?></section>

<?php elseif ($view === 'matches'): ?>
  <section><?php if (!$p->matches): ?><p class="vacio">Todavía no hay matches.</p><?php else: ?>
    <table><thead><tr><th>Fecha</th><th>Conductor</th><th>Pasajero</th><th>Ruta</th><th>Salida</th><th>Estado</th></tr></thead><tbody>
    <?php foreach ($p->matches as $m): $r = $p->rides[$m['ride_id']] ?? null; ?>
      <tr><td><?= e(fecha_corta($m['created_at'])) ?></td><td><?= e($p->name($m['driver_id'])) ?></td><td><?= e($p->name($m['passenger_id'])) ?></td>
      <td><?= e($p->route($m['ride_id'])) ?></td><td><?= e($r ? fecha_salida($r['departure_time']) : '') ?></td><td><?= estado((string) $m['status']) ?></td></tr>
    <?php endforeach; ?></tbody></table><?php endif; ?></section>

<?php elseif ($view === 'reportes'): ?>
  <section><h2>Reportes</h2><?php if (!$p->reports): ?><p class="vacio">Sin reportes. 🎉</p><?php else: ?>
    <table><thead><tr><th>Fecha</th><th>Motivo</th><th>Quién reporta</th><th>Reportado</th><th>Descripción</th><th>Viaje</th><th>Estado</th><th></th></tr></thead><tbody>
    <?php foreach ($p->reports as $r): $m = $p->matches[$r['match_id']] ?? null; $open = $r['status'] === 'ABIERTO'; ?>
      <tr<?= $open ? ' class="abierto"' : '' ?>><td><?= e(fecha_corta($r['created_at'])) ?></td><td><?= e(categoria($r['category'])) ?></td>
      <td><?= e($p->name($r['reporter_id'])) ?></td><td><?= e($p->name($r['reported_user_id'])) ?></td>
      <td><?= $r['description'] !== null && $r['description'] !== '' ? e($r['description']) : '<span class="suave">—</span>' ?></td>
      <td><?= e($m ? $p->route($m['ride_id']) : '') ?></td><td><?= estado((string) $r['status']) ?></td>
      <td><form method="post" action="reporte.php"><input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
        <input type="hidden" name="id" value="<?= e($r['report_id']) ?>"><input type="hidden" name="estado" value="<?= $open ? 'RESUELTO' : 'ABIERTO' ?>">
        <button class="<?= $open ? '' : 'secundario' ?>"><?= $open ? 'Marcar resuelto' : 'Reabrir' ?></button></form></td></tr>
    <?php endforeach; ?></tbody></table><?php endif; ?></section>
  <section><h2>Reseñas</h2><?php if (!$p->reviews): ?><p class="vacio">Todavía no hay reseñas.</p><?php else: ?>
    <table><thead><tr><th>Fecha</th><th>Calificación</th><th>De</th><th>Para</th><th>Comentario</th></tr></thead><tbody>
    <?php foreach ($p->reviews as $v): ?>
      <tr><td><?= e(fecha_corta($v['created_at'])) ?></td><td class="estrellas"><?= str_repeat('★', (int) $v['score']) . '<span class="suave">' . str_repeat('★', max(0, 5 - (int) $v['score'])) . '</span>' ?></td>
      <td><?= e($p->name($v['reviewer_id'])) ?></td><td><?= e($p->name($v['reviewee_id'])) ?></td>
      <td><?= $v['comment'] !== null && $v['comment'] !== '' ? e($v['comment']) : '<span class="suave">—</span>' ?></td></tr>
    <?php endforeach; ?></tbody></table><?php endif; ?></section>

<?php else: ?>
  <section><?php include __DIR__ . '/_eventos.php'; ?></section>
<?php endif; ?>
</main>
</body></html>
