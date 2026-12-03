<?php
declare(strict_types=1);
require dirname(__DIR__) . '/app/bootstrap.php';
require dirname(__DIR__) . '/app/auth.php';
require dirname(__DIR__) . '/app/panel.php';
require __DIR__ . '/_ui.php';
require_admin();
header('X-Frame-Options: DENY');
header('Cache-Control: no-store');
header("Content-Security-Policy: default-src 'self'; script-src 'self' https://unpkg.com; "
    . "style-src 'self' https://unpkg.com https://fonts.googleapis.com; font-src https://fonts.gstatic.com; "
    . "img-src 'self' data: https://unpkg.com https://tile.openstreetmap.org; "
    . "connect-src 'self' https://router.project-osrm.org; frame-ancestors 'none'; form-action 'self'; base-uri 'none'");

$pdo = db();
$p = new PanelData($pdo);
$k = $p->kpis();

$views = [
    'resumen' => ['Resumen', 'dashboard', 'Cómo va el piloto de un vistazo'],
    'viajes' => ['Viajes', 'car', 'Todos los viajes publicados en la app'],
    'usuarios' => ['Usuarios', 'users', 'Conductores y pasajeros registrados'],
    'matches' => ['Matches', 'link', 'Conductores y pasajeros que coincidieron'],
    'reportes' => ['Reportes y reseñas', 'flag', 'Lo que la comunidad reporta y califica'],
    'actividad' => ['Actividad', 'activity', 'Todo lo que pasa en la app, en orden'],
];
$view = isset($views[$_GET['v'] ?? '']) ? $_GET['v'] : 'resumen';
[$title, , $subtitle] = $views[$view];

$events = $pdo->query(
    "SELECT event, payload, received_at FROM events WHERE event NOT LIKE 'sync.%' ORDER BY id DESC LIMIT "
    . ($view === 'actividad' ? 150 : 8)
)->fetchAll();
$lastEvent = $pdo->query('SELECT MAX(received_at) FROM events')->fetchColumn();
$synced = (int) $pdo->query("SELECT COUNT(*) FROM events WHERE event LIKE 'sync.%'")->fetchColumn() > 0;

$ridesFilter = ['todos' => 'Todos', 'ACTIVO' => 'Activos', 'LLENO' => 'Llenos', 'PASADO' => 'Ya salieron', 'CANCELADO' => 'Cancelados'];
$usersFilter = ['todos' => 'Todos', 'conductores' => 'Conductores', 'pasajeros' => 'Pasajeros'];
$withMap = in_array($view, ['resumen', 'viajes'], true);
?><!doctype html>
<html lang="es"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<meta name="robots" content="noindex">
<title><?= e($title) ?> · CURides Panel</title>
<link rel="icon" type="image/png" href="<?= e(asset('assets/favicon.png')) ?>">
<link rel="preconnect" href="https://fonts.googleapis.com"><link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=swap">
<link rel="stylesheet" href="<?= e(asset('estilo.css')) ?>">
<?php if ($withMap): ?>
<link rel="stylesheet" href="https://unpkg.com/leaflet@1.9.4/dist/leaflet.css" integrity="sha256-p4NxAoJBhIIN+hmNHrzRCf9tD/miZyoHS5obTRR9BMY=" crossorigin="">
<script defer src="https://unpkg.com/leaflet@1.9.4/dist/leaflet.js" integrity="sha256-20nQCchB9co0qIjJZRGuk2/Z9VM+kNiyxNV1lvTlZBo=" crossorigin=""></script>
<script defer src="<?= e(asset('assets/panel-mapa.js')) ?>"></script>
<?php endif; ?>
<script defer src="<?= e(asset('assets/panel.js')) ?>"></script>
</head>
<body class="app">
<aside class="lateral">
  <a class="marca" href="index.php"><img src="<?= e(asset('assets/logo.png')) ?>" alt="" width="34" height="34">
    <span><strong>CURides</strong><small>Panel de administración</small></span></a>
  <nav class="menu" aria-label="Secciones">
    <?php foreach ($views as $key => [$label, $ic]): ?>
      <a href="<?= e(link_to($key)) ?>"<?= $key === $view ? ' aria-current="page"' : '' ?>><?= icon($ic) ?><span><?= e($label) ?></span>
        <?php if ($key === 'reportes' && $k['open_reports'] > 0): ?><b class="globo"><?= $k['open_reports'] ?></b><?php endif; ?></a>
    <?php endforeach; ?>
  </nav>
  <div class="cuenta">
    <span class="avatar a0">AD</span><span class="cuenta-txt"><strong><?= e((string) (config()['admin_user'] ?? 'admin')) ?></strong><small>Administrador</small></span>
    <form method="post" action="logout.php"><input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
      <button class="icono-btn" title="Salir" aria-label="Salir"><?= icon('logout') ?></button></form>
  </div>
</aside>

<div class="contenido">
  <header class="encabezado">
    <div><h1><?= e($title) ?></h1><p><?= e($subtitle) ?></p></div>
    <div class="encabezado-acciones">
      <span class="en-vivo"><i></i>Último evento <?= $lastEvent ? e(fecha_corta($lastEvent)) : '—' ?></span>
      <a class="btn secundario" href="<?= e($_SERVER['REQUEST_URI'] ?? 'index.php') ?>"><?= icon('refresh') ?>Actualizar</a>
    </div>
  </header>

  <main>
  <?php if (!$synced): ?>
    <div class="aviso"><?= icon('inbox') ?><div><strong>Faltan los datos anteriores al webhook.</strong>
      En el servidor corre <code>docker compose exec api python -m core.panel_sync</code>.</div></div>
  <?php endif; ?>

<?php if ($view === 'resumen'): ?>
    <section class="kpis">
      <?= kpi('Usuarios', (string) $k['users'], $k['drivers'] . ' conductores · ' . $k['passengers'] . ' pasajeros', 'users', 'azul', link_to('usuarios')) ?>
      <?= kpi('Viajes activos', (string) $k['active_rides'], $k['rides'] . ' publicados en total', 'car', 'verde', link_to('viajes', ['f' => 'ACTIVO'])) ?>
      <?= kpi('Solicitudes', (string) $k['requests'], $k['pending'] . ' pendientes' . ($k['acceptance'] !== null ? ' · ' . $k['acceptance'] . '% aceptadas' : ''), 'inbox', 'rosa', null) ?>
      <?= kpi('Matches activos', (string) $k['active_matches'], $k['completed'] . ' viajes completados', 'link', 'morado', link_to('matches')) ?>
      <?= kpi('Reportes abiertos', (string) $k['open_reports'], count($p->reports) . ' en total', 'flag', $k['open_reports'] > 0 ? 'rojo' : 'gris', link_to('reportes')) ?>
      <?= kpi('Calificación', $k['rating'] !== null ? number_format($k['rating'], 1) : '—', $k['ratings'] . ' reseñas', 'star', 'ambar', link_to('reportes')) ?>
    </section>

    <div class="rejilla">
      <section class="tarjeta span-2">
        <div class="tarjeta-cab"><h2>Actividad de los últimos 14 días</h2><?= chart_legend() ?></div>
        <?= daily_chart($p->daily()) ?>
      </section>
      <section class="tarjeta span-2">
        <div class="tarjeta-cab"><h2>Mapa de viajes activos</h2><a class="enlace" href="<?= e(link_to('viajes')) ?>">Ver todos <?= icon('arrow') ?></a></div>
        <?php map_block($p, array_filter($p->rides, fn ($r) => in_array($r['estado'], ['ACTIVO', 'LLENO'], true)), 'No hay viajes activos con ubicación.'); ?>
      </section>
      <section class="tarjeta">
        <div class="tarjeta-cab"><h2>Próximas salidas</h2></div>
        <?php $up = $p->upcoming(); if (!$up): ?><?= vacio('Sin salidas programadas.') ?><?php else: ?>
        <ul class="lista"><?php foreach ($up as $r): ?>
          <li><?= avatar($p->name($r['driver_id'])) ?>
            <div class="lista-txt"><strong><?= e($r['origin_name']) ?> → <?= e($r['destination_name']) ?></strong>
              <small><?= e($p->name($r['driver_id'])) ?> · <?= e(lugares((int) $r['available_seats'])) ?></small></div>
            <span class="hora"><?= e(fecha_salida($r['salida'])) ?></span></li>
        <?php endforeach; ?></ul><?php endif; ?>
      </section>
      <section class="tarjeta">
        <div class="tarjeta-cab"><h2>Rutas más publicadas</h2></div>
        <?php $top = $p->topRoutes(); if (!$top): ?><?= vacio('Todavía no hay viajes.') ?><?php else: $mx = max($top); ?>
        <ul class="lista barras"><?php foreach ($top as $route => $n): ?>
          <li><div class="lista-txt"><strong><?= e($route) ?></strong>
            <svg class="barra-n" viewBox="0 0 100 6" preserveAspectRatio="none" aria-hidden="true"><rect width="100" height="6" rx="3" class="pista"/><rect width="<?= round(100 * $n / $mx, 1) ?>" height="6" rx="3" class="valor"/></svg></div>
            <b><?= $n ?></b></li>
        <?php endforeach; ?></ul><?php endif; ?>
      </section>
      <section class="tarjeta span-2">
        <div class="tarjeta-cab"><h2>Actividad reciente</h2><a class="enlace" href="<?= e(link_to('actividad')) ?>">Ver todo <?= icon('arrow') ?></a></div>
        <?php include __DIR__ . '/_eventos.php'; ?>
      </section>
    </div>

<?php elseif ($view === 'viajes'):
    $f = isset($ridesFilter[$_GET['f'] ?? '']) ? $_GET['f'] : 'todos';
    $rows = array_filter($p->rides, fn ($r) => $f === 'todos' || $r['estado'] === $f); ?>
    <?= filtros('viajes', $ridesFilter, $f, fn ($key) => $key === 'todos' ? count($p->rides) : count(array_filter($p->rides, fn ($r) => $r['estado'] === $key))) ?>
    <section class="tarjeta"><?php map_block($p, $rows, 'Ningún viaje de este filtro tiene ubicación.'); ?></section>
    <section class="tarjeta sin-relleno">
      <div class="tabla-cab"><h2><?= count($rows) ?> viajes</h2><?= buscador('Buscar ruta o conductor') ?></div>
      <?php if (!$rows): ?><?= vacio('No hay viajes en este filtro.') ?><?php else: ?>
      <div class="tabla"><table data-buscable><thead><tr><th>Ruta</th><th>Conductor</th><th>Salida</th><th>Lugares</th><th>Solicitudes</th><th>Pasajeros</th><th>Estado</th><th></th></tr></thead><tbody>
      <?php foreach ($rows as $r): $st = $p->rideStats($r['ride_id']); $driver = $p->users[$r['driver_id']] ?? null; ?>
        <tr><td class="ruta"><?= e($r['origin_name']) ?> <span class="flecha">→</span> <?= e($r['destination_name']) ?></td>
        <td><?= persona($p->name($r['driver_id']), $driver['major'] ?? null) ?></td>
        <td class="nowrap"><?= e(fecha_salida($r['salida'])) ?><?php if (($r['recurring'] ?? 'NONE') !== 'NONE'): ?><br><span class="chip">se repite</span><?php endif; ?></td>
        <td><?= e((string) $r['available_seats']) ?></td>
        <td><?= $st['requests'] ?><?= $st['pending'] ? ' <span class="chip ambar">' . $st['pending'] . ($st['pending'] === 1 ? ' pendiente' : ' pendientes') . '</span>' : '' ?></td>
        <td><?= $st['passengers'] ? avatares($st['passengers']) : '<span class="suave">—</span>' ?></td>
        <td><?= estado($r['estado']) ?></td>
        <td><?php if ($r['origin_lat'] !== null && $r['destination_lat'] !== null): ?><button type="button" class="btn secundario chico" data-ver-viaje="<?= e($r['ride_id']) ?>"><?= icon('map') ?>Ver</button><?php endif; ?></td></tr>
      <?php endforeach; ?></tbody></table></div><?php endif; ?>
    </section>

<?php elseif ($view === 'usuarios'):
    $f = isset($usersFilter[$_GET['f'] ?? '']) ? $_GET['f'] : 'todos';
    $alive = array_filter($p->users, fn ($u) => !$u['deleted_at']);
    $rows = array_filter($alive, fn ($u) => $f === 'todos' || ($f === 'conductores') === ((int) $u['is_driver'] === 1));
    uasort($rows, fn ($a, $b) => strcmp((string) $b['registered_at'], (string) $a['registered_at'])); ?>
    <?= filtros('usuarios', $usersFilter, $f, fn ($key) => $key === 'todos' ? count($alive)
        : count(array_filter($alive, fn ($u) => ($key === 'conductores') === ((int) $u['is_driver'] === 1)))) ?>
    <section class="tarjeta sin-relleno">
      <div class="tabla-cab"><h2><?= count($rows) ?> <?= $f === 'todos' ? 'usuarios' : e(mb_strtolower($usersFilter[$f])) ?></h2><?= buscador('Buscar nombre o carrera') ?></div>
      <?php if (!$rows): ?><?= vacio('No hay usuarios en esta vista.') ?><?php else: ?>
      <div class="tabla"><table data-buscable><thead><tr><th>Persona</th><?php if ($f === 'todos'): ?><th>Rol</th><?php endif; ?><th>Registro</th>
        <?php if ($f !== 'pasajeros'): ?><th>Viajes publicados</th><th>Pasajeros llevados</th><?php endif; ?>
        <?php if ($f !== 'conductores'): ?><th>Solicitudes</th><th>Viajes como pasajero</th><?php endif; ?>
        <th>Calificación</th><th>Reportes</th></tr></thead><tbody>
      <?php foreach ($rows as $id => $u): $st = $p->userStats((string) $id); ?>
        <tr><td><?= persona($p->name((string) $id), $u['major']) ?></td>
        <?php if ($f === 'todos'): ?><td><?= (int) $u['is_driver'] === 1 ? '<span class="chip azul">Conductor</span>' : '<span class="chip">Pasajero</span>' ?></td><?php endif; ?>
        <td class="nowrap suave"><?= e(fecha_corta($u['registered_at'])) ?></td>
        <?php if ($f !== 'pasajeros'): ?><td><?= $st['rides'] ?></td><td><?= $st['carried'] ?></td><?php endif; ?>
        <?php if ($f !== 'conductores'): ?><td><?= $st['sent'] ?><?= $st['sent'] ? ' <span class="suave">· ' . $st['accepted'] . ' aceptadas</span>' : '' ?></td><td><?= $st['trips'] ?></td><?php endif; ?>
        <td><?= rating($st['rating'], $st['ratings']) ?></td>
        <td><?= $st['reported'] ? '<span class="chip rojo">' . $st['reported'] . '</span>' : '<span class="suave">0</span>' ?></td></tr>
      <?php endforeach; ?></tbody></table></div><?php endif; ?>
    </section>

<?php elseif ($view === 'matches'): ?>
    <section class="tarjeta sin-relleno">
      <div class="tabla-cab"><h2><?= count($p->matches) ?> matches</h2><?= buscador('Buscar persona o ruta') ?></div>
      <?php if (!$p->matches): ?><?= vacio('Todavía no hay matches.') ?><?php else: ?>
      <div class="tabla"><table data-buscable><thead><tr><th>Conductor</th><th>Pasajero</th><th>Ruta</th><th>Salida</th><th>Match</th><th>Estado</th></tr></thead><tbody>
      <?php foreach ($p->matches as $m): $r = $p->rides[$m['ride_id']] ?? null; ?>
        <tr><td><?= persona($p->name($m['driver_id'])) ?></td><td><?= persona($p->name($m['passenger_id'])) ?></td>
        <td class="ruta"><?= e($p->route($m['ride_id'])) ?></td><td class="nowrap"><?= e($r ? fecha_salida($r['salida']) : '') ?></td>
        <td class="nowrap suave"><?= e(fecha_corta($m['created_at'])) ?></td><td><?= estado((string) $m['status']) ?></td></tr>
      <?php endforeach; ?></tbody></table></div><?php endif; ?>
    </section>

<?php elseif ($view === 'reportes'): ?>
    <section class="tarjeta sin-relleno">
      <div class="tabla-cab"><h2>Reportes</h2></div>
      <?php if (!$p->reports): ?><?= vacio('Sin reportes. La comunidad va bien.') ?><?php else: ?>
      <div class="tabla"><table><thead><tr><th>Motivo</th><th>Quién reporta</th><th>Reportado</th><th>Descripción</th><th>Viaje</th><th>Estado</th><th></th></tr></thead><tbody>
      <?php foreach ($p->reports as $r): $m = $p->matches[$r['match_id']] ?? null; $open = $r['status'] === 'ABIERTO'; ?>
        <tr<?= $open ? ' class="abierto"' : '' ?>><td><strong><?= e(categoria($r['category'])) ?></strong><br><span class="suave"><?= e(fecha_corta($r['created_at'])) ?></span></td>
        <td><?= persona($p->name($r['reporter_id'])) ?></td><td><?= persona($p->name($r['reported_user_id'])) ?></td>
        <td class="texto"><?= $r['description'] !== null && $r['description'] !== '' ? e($r['description']) : '<span class="suave">—</span>' ?></td>
        <td class="ruta"><?= e($m ? $p->route($m['ride_id']) : '') ?></td><td><?= estado((string) $r['status']) ?></td>
        <td><form method="post" action="reporte.php"><input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
          <input type="hidden" name="id" value="<?= e($r['report_id']) ?>"><input type="hidden" name="estado" value="<?= $open ? 'RESUELTO' : 'ABIERTO' ?>">
          <button class="btn <?= $open ? 'primario' : 'secundario' ?> chico"><?= $open ? 'Marcar resuelto' : 'Reabrir' ?></button></form></td></tr>
      <?php endforeach; ?></tbody></table></div><?php endif; ?>
    </section>
    <section class="tarjeta sin-relleno">
      <div class="tabla-cab"><h2>Reseñas</h2><?= buscador('Buscar persona o comentario') ?></div>
      <?php if (!$p->reviews): ?><?= vacio('Todavía no hay reseñas.') ?><?php else: ?>
      <div class="tabla"><table data-buscable><thead><tr><th>Calificación</th><th>De</th><th>Para</th><th>Comentario</th><th>Fecha</th></tr></thead><tbody>
      <?php foreach ($p->reviews as $v): ?>
        <tr><td class="estrellas"><?= str_repeat('★', (int) $v['score']) . '<span>' . str_repeat('★', max(0, 5 - (int) $v['score'])) . '</span>' ?></td>
        <td><?= persona($p->name($v['reviewer_id'])) ?></td><td><?= persona($p->name($v['reviewee_id'])) ?></td>
        <td class="texto"><?= $v['comment'] !== null && $v['comment'] !== '' ? e($v['comment']) : '<span class="suave">—</span>' ?></td>
        <td class="nowrap suave"><?= e(fecha_corta($v['created_at'])) ?></td></tr>
      <?php endforeach; ?></tbody></table></div><?php endif; ?>
    </section>

<?php else: ?>
    <section class="tarjeta sin-relleno">
      <div class="tabla-cab"><h2>Últimos eventos</h2><?= buscador('Buscar en la actividad') ?></div>
      <?php include __DIR__ . '/_eventos.php'; ?>
    </section>
<?php endif; ?>
  </main>
</div>
</body></html>
