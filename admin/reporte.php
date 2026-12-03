<?php
declare(strict_types=1);
require dirname(__DIR__) . '/app/bootstrap.php';
require dirname(__DIR__) . '/app/auth.php';
require_admin();

// Marca un reporte como resuelto o lo reabre. Solo POST con token CSRF.
if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !check_csrf()) {
    http_response_code(400);
    exit('Solicitud inválida');
}
$status = $_POST['estado'] ?? '';
$id = $_POST['id'] ?? '';
if (!in_array($status, ['ABIERTO', 'RESUELTO'], true) || !is_string($id) || $id === '') {
    http_response_code(400);
    exit('Solicitud inválida');
}
db()->prepare('UPDATE reports SET status = ?, resolved_at = ? WHERE report_id = ?')
    ->execute([$status, $status === 'RESUELTO' ? now_str() : null, $id]);
header('Location: index.php?v=reportes', true, 303);
