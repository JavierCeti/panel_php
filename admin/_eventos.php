<?php
// Tabla de actividad; la incluye index.php con $events y $p ya cargados.
if (!isset($events, $p)) {
    http_response_code(404);
    exit;
}
$eventTones = [
    'user.registered' => 'azul', 'profile.created' => 'azul', 'profile.updated' => 'gris', 'user.deleted' => 'gris',
    'ride.created' => 'verde', 'ride.deactivated' => 'gris', 'request.created' => 'rosa', 'request.rejected' => 'gris',
    'match.created' => 'morado', 'match.completed' => 'morado', 'review.created' => 'ambar', 'report.created' => 'rojo',
];
if (!$events): ?>
  <?= vacio('Sin eventos todavía. Revisa ADMIN_WEBHOOK_URL y el secreto en el backend.') ?>
<?php else: ?>
  <div class="tabla"><table data-buscable class="eventos"><thead><tr><th>Evento</th><th>Detalle</th><th>Cuándo</th></tr></thead><tbody>
  <?php foreach ($events as $ev): $d = json_decode((string) $ev['payload'], true) ?: []; ?>
    <tr><td><span class="chip <?= e($eventTones[$ev['event']] ?? 'gris') ?>"><?= e(EVENT_LABELS[$ev['event']] ?? $ev['event']) ?></span></td>
    <td><?= e($p->describe((string) $ev['event'], $d)) ?></td>
    <td class="nowrap suave"><?= e(fecha_corta($ev['received_at'])) ?></td></tr>
  <?php endforeach; ?></tbody></table></div>
<?php endif;
