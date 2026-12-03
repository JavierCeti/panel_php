<?php
declare(strict_types=1);
require dirname(__DIR__, 2) . '/app/bootstrap.php';
require dirname(__DIR__, 2) . '/app/auth.php';
require_admin();
header('X-Frame-Options: DENY');
header('Cache-Control: no-store');

$pdo = db();
$count = fn (string $sql) => (int) $pdo->query($sql)->fetchColumn();

$kpis = [
    'Usuarios' => $count('SELECT COUNT(*) FROM users WHERE deleted_at IS NULL'),
    'Viajes activos' => $count("SELECT COUNT(*) FROM rides WHERE status IN ('ACTIVO','LLENO')"),
    'Solicitudes' => $count('SELECT COALESCE(SUM(requests),0) FROM rides'),
    'Matches activos' => $count("SELECT COUNT(*) FROM matches WHERE status = 'ACTIVO'"),
    'Viajes completados' => $count("SELECT COUNT(*) FROM matches WHERE status = 'COMPLETADO'"),
    'Reportes abiertos' => $count("SELECT COUNT(*) FROM reports WHERE status = 'ABIERTO'"),
];
$avg = $pdo->query('SELECT AVG(score) FROM reviews')->fetchColumn();

$rides = $pdo->query(
    'SELECT r.*, u.full_name AS driver FROM rides r LEFT JOIN users u ON u.user_id = r.driver_id
     ORDER BY r.created_at DESC LIMIT 50'
)->fetchAll();
$reports = $pdo->query('SELECT * FROM reports ORDER BY created_at DESC LIMIT 20')->fetchAll();
$events = $pdo->query('SELECT event, payload, received_at FROM events ORDER BY id DESC LIMIT 30')->fetchAll();
$lastEvent = $events[0]['received_at'] ?? null;

$labels = [
    'user.registered' => 'Registro', 'profile.created' => 'Perfil creado', 'user.deleted' => 'Cuenta eliminada',
    'ride.created' => 'Viaje publicado', 'ride.deactivated' => 'Viaje cancelado',
    'request.created' => 'Solicitud', 'request.rejected' => 'Solicitud rechazada',
    'match.created' => 'Match', 'match.completed' => 'Viaje completado',
    'review.created' => 'Reseña', 'report.created' => 'Reporte',
];
?><!doctype html>
<html lang="es"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<meta name="robots" content="noindex"><meta http-equiv="refresh" content="60">
<title>CURides · Panel</title><link rel="stylesheet" href="../estilo.css"></head>
<body>
<header class="barra">
  <h1>CURides · Panel de administración</h1>
  <form method="post" action="logout.php"><input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>"><button>Salir</button></form>
</header>
<main>
  <p class="nota">Último evento recibido: <?= $lastEvent ? e($lastEvent) : 'ninguno aún' ?> · se actualiza cada minuto.</p>

  <section class="kpis">
    <?php foreach ($kpis as $label => $value): ?>
      <div class="kpi<?= $label === 'Reportes abiertos' && $value > 0 ? ' alerta' : '' ?>">
        <span><?= e($label) ?></span><strong><?= $value ?></strong></div>
    <?php endforeach; ?>
    <div class="kpi"><span>Calificación promedio</span><strong><?= $avg !== null && $avg !== false ? number_format((float) $avg, 1) : '—' ?></strong></div>
  </section>

  <?php if ($reports): ?>
  <section><h2>Reportes</h2>
    <table><thead><tr><th>Fecha</th><th>Categoría</th><th>Descripción</th><th>Match</th><th>Estado</th></tr></thead><tbody>
    <?php foreach ($reports as $r): ?>
      <tr><td><?= e($r['created_at']) ?></td><td><?= e($r['category']) ?></td><td><?= e($r['description']) ?></td>
      <td class="id"><?= e(substr((string) $r['match_id'], 0, 8)) ?></td><td><?= e($r['status']) ?></td></tr>
    <?php endforeach; ?></tbody></table></section>
  <?php endif; ?>

  <section><h2>Viajes</h2>
    <?php if (!$rides): ?><p class="vacio">Todavía no llegan viajes.</p><?php else: ?>
    <table><thead><tr><th>Salida</th><th>Origen → destino</th><th>Conductor</th><th>Lugares</th><th>Solicitudes</th><th>Matches</th><th>Estado</th></tr></thead><tbody>
    <?php foreach ($rides as $r): ?>
      <tr><td><?= e($r['departure_time'] ? date('d/m H:i', strtotime((string) $r['departure_time'])) : '') ?></td>
      <td><?= e($r['origin_name']) ?> → <?= e($r['destination_name']) ?></td>
      <td><?= e($r['driver'] ?: substr((string) $r['driver_id'], 0, 8)) ?></td>
      <td><?= e((string) $r['available_seats']) ?></td><td><?= (int) $r['requests'] ?></td><td><?= (int) $r['matches'] ?></td>
      <td><span class="estado <?= e(strtolower((string) $r['status'])) ?>"><?= e($r['status']) ?></span></td></tr>
    <?php endforeach; ?></tbody></table><?php endif; ?>
  </section>

  <section><h2>Actividad reciente</h2>
    <?php if (!$events): ?><p class="vacio">Sin eventos. Revisa ADMIN_WEBHOOK_URL y el secreto en el backend.</p><?php else: ?>
    <table><thead><tr><th>Recibido</th><th>Evento</th><th>Detalle</th></tr></thead><tbody>
    <?php foreach ($events as $ev): $d = json_decode((string) $ev['payload'], true) ?: []; ?>
      <tr><td><?= e($ev['received_at']) ?></td><td><?= e($labels[$ev['event']] ?? $ev['event']) ?></td>
      <td><?= e(trim(($d['origin_name'] ?? '') . (isset($d['destination_name']) ? ' → ' . $d['destination_name'] : '') . ' ' . ($d['category'] ?? '') . (isset($d['score']) ? $d['score'] . '★' : ''))) ?></td></tr>
    <?php endforeach; ?></tbody></table><?php endif; ?>
  </section>
</main>
</body></html>
