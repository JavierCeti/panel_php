<?php
// Tabla de actividad; la incluye index.php con $events y $p ya cargados.
if (!isset($events, $p)) {
    http_response_code(404);
    exit;
}
if (!$events): ?>
  <p class="vacio">Sin eventos. Revisa ADMIN_WEBHOOK_URL y el secreto en el backend.</p>
<?php else: ?>
  <table><thead><tr><th>Recibido</th><th>Evento</th><th>Detalle</th></tr></thead><tbody>
  <?php foreach ($events as $ev): $d = json_decode((string) $ev['payload'], true) ?: []; ?>
    <tr><td><?= e(fecha_corta($ev['received_at'])) ?></td><td><?= e(EVENT_LABELS[$ev['event']] ?? $ev['event']) ?></td>
    <td><?= e($p->describe((string) $ev['event'], $d)) ?></td></tr>
  <?php endforeach; ?></tbody></table>
<?php endif;
