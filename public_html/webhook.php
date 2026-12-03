<?php
declare(strict_types=1);
// Receptor de eventos del backend de CURides (firmados con HMAC-SHA256).
require dirname(__DIR__) . '/app/bootstrap.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

function respond(int $code, string $message): void
{
    http_response_code($code);
    echo json_encode(['status' => $message], JSON_UNESCAPED_UNICODE);
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    header('Allow: POST');
    respond(405, 'solo POST');
}

$body = (string) file_get_contents('php://input', false, null, 0, MAX_BODY_BYTES + 1);
[$code, $message, $payload] = verify_webhook(
    $body,
    $_SERVER['HTTP_X_CURIDES_SIGNATURE'] ?? '',
    (string) (config()['webhook_secret'] ?? ''),
    time(),
);
if ($payload === null) {
    respond($code, $message);
}

try {
    $result = store_event(db(), $payload);
} catch (Throwable $e) {
    error_log('CURides webhook: ' . $e->getMessage());
    respond(500, 'error al guardar');
}
respond($result === 'duplicate' ? 200 : 201, $result === 'duplicate' ? 'duplicado' : 'guardado');
