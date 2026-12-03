<?php
declare(strict_types=1);

const MAX_BODY_BYTES = 65536;
// Tolerancia de reloj: un evento más viejo que esto se rechaza (anti-reenvío).
const MAX_EVENT_AGE_SECONDS = 300;

/**
 * Valida firma, formato y antigüedad de un webhook.
 *
 * @return array{0:int,1:string,2:?array} [código HTTP, mensaje, payload]
 */
function verify_webhook(string $body, string $signature, string $secret, int $now): array
{
    if ($secret === '') {
        return [500, 'webhook_secret sin configurar', null];
    }
    if (strlen($body) > MAX_BODY_BYTES) {
        return [413, 'cuerpo demasiado grande', null];
    }
    $expected = 'sha256=' . hash_hmac('sha256', $body, $secret);
    if (!hash_equals($expected, $signature)) {
        return [401, 'firma inválida', null];
    }
    $payload = json_decode($body, true);
    if (
        !is_array($payload)
        || !is_string($payload['id'] ?? null)
        || !is_string($payload['event'] ?? null)
        || !is_int($payload['occurred_at'] ?? null)
        || !is_array($payload['data'] ?? null)
    ) {
        return [400, 'formato inválido', null];
    }
    if (abs($now - $payload['occurred_at']) > MAX_EVENT_AGE_SECONDS) {
        return [400, 'evento vencido', null];
    }
    return [200, 'ok', $payload];
}

/**
 * Guarda el evento y actualiza las tablas del panel en una transacción.
 * Devuelve 'stored' o 'duplicate' (el backend reintenta y puede repetirlo).
 */
function store_event(PDO $pdo, array $payload): string
{
    $pdo->beginTransaction();
    try {
        $exists = $pdo->prepare('SELECT 1 FROM events WHERE delivery_id = ?');
        $exists->execute([$payload['id']]);
        if ($exists->fetchColumn()) {
            $pdo->rollBack();
            return 'duplicate';
        }
        $pdo->prepare(
            'INSERT INTO events (delivery_id, event, payload, occurred_at, received_at)
             VALUES (?, ?, ?, ?, ?)'
        )->execute([
            $payload['id'],
            $payload['event'],
            json_encode($payload['data'], JSON_UNESCAPED_UNICODE),
            $payload['occurred_at'],
            now_str(),
        ]);
        project_event($pdo, $payload['event'], $payload['data'], event_time($payload['data'], $payload['occurred_at']));
        $pdo->commit();
        return 'stored';
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
}

/**
 * Fecha del hecho en la zona del panel. Las sincronizaciones traen la fecha
 * original en `at` (UTC); los eventos en vivo usan `occurred_at`.
 */
function event_time(array $d, int $occurredAt): string
{
    if (isset($d['at']) && is_string($d['at']) && $d['at'] !== '') {
        try {
            $t = new DateTimeImmutable($d['at'], new DateTimeZone('UTC'));
            return $t->setTimezone(new DateTimeZone(date_default_timezone_get()))->format('Y-m-d H:i:s');
        } catch (Exception $e) {
            // Fecha ilegible: se usa la del evento.
        }
    }
    return date('Y-m-d H:i:s', $occurredAt);
}

/** Quita los valores nulos para no borrar datos que ya se conocían. */
function known(array $row): array
{
    return array_filter($row, fn ($v) => $v !== null);
}

/** Estado del viaje según el backend: lleno y cancelado se ven igual allá (inactivo). */
function ride_status(array $d): string
{
    if (!array_key_exists('is_active', $d) || $d['is_active']) {
        return 'ACTIVO';
    }
    return isset($d['available_seats']) && (int) $d['available_seats'] === 0 ? 'LLENO' : 'CANCELADO';
}

const MATCH_STATUS = ['ACTIVE' => 'ACTIVO', 'COMPLETED' => 'COMPLETADO'];

/**
 * Refleja cada tipo de evento en las tablas de estado. Los `sync.*` traen el
 * estado completo de una entidad. Los desconocidos solo quedan en la bitácora.
 */
function project_event(PDO $pdo, string $event, array $d, string $at): void
{
    $s = fn ($key) => isset($d[$key]) && $d[$key] !== '' ? (string) $d[$key] : null;
    $f = fn ($key) => isset($d[$key]) && is_numeric($d[$key]) ? (float) $d[$key] : null;
    $i = fn ($key) => isset($d[$key]) && is_numeric($d[$key]) ? (int) $d[$key] : null;
    $ensureUser = function (?string $id) use ($pdo) {
        if ($id !== null) {
            $pdo->prepare('INSERT INTO users (user_id) SELECT ? WHERE NOT EXISTS (SELECT 1 FROM users WHERE user_id = ?)')
                ->execute([$id, $id]);
        }
    };

    switch ($event) {
        case 'panel.reset':
            // Viene firmado del backend tras limpiar los datos de prueba:
            // vacía el estado y la bitácora (queda solo este evento).
            foreach (['users', 'rides', 'requests', 'matches', 'reviews', 'reports'] as $table) {
                $pdo->exec("DELETE FROM $table");
            }
            $pdo->prepare('DELETE FROM events WHERE event <> ?')->execute(['panel.reset']);
            break;

        case 'user.registered':
        case 'sync.user':
            upsert($pdo, 'users', 'user_id', known([
                'user_id' => $s('user_id'),
                'role' => $s('role'),
                'registered_at' => $at,
            ]));
            break;

        case 'profile.created':
        case 'profile.updated':
        case 'sync.profile':
            $ensureUser($s('user_id'));
            $pdo->prepare('UPDATE users SET full_name = ?, major = ?, is_driver = ? WHERE user_id = ?')
                ->execute([$s('full_name'), $s('major'), empty($d['is_driver']) ? 0 : 1, $s('user_id')]);
            break;

        case 'user.deleted':
            // Se conserva solo el identificador para que las cifras cuadren.
            $pdo->prepare('UPDATE users SET deleted_at = ?, full_name = NULL, major = NULL WHERE user_id = ?')
                ->execute([$at, $s('user_id')]);
            break;

        case 'ride.created':
        case 'sync.ride':
            upsert($pdo, 'rides', 'ride_id', known([
                'ride_id' => $s('id'),
                'driver_id' => $s('driver_id'),
                'origin_name' => $s('origin_name'),
                'origin_lat' => $f('origin_lat'),
                'origin_lon' => $f('origin_lon'),
                'destination_name' => $s('destination_name'),
                'destination_lat' => $f('destination_lat'),
                'destination_lon' => $f('destination_lon'),
                'departure_time' => $s('departure_time'),
                'available_seats' => $i('available_seats'),
                'recurring' => $s('recurring'),
                'status' => ride_status($d),
                'created_at' => $at,
                'updated_at' => $at,
            ]));
            break;

        case 'ride.deactivated':
            $pdo->prepare("UPDATE rides SET status = 'CANCELADO', updated_at = ? WHERE ride_id = ?")
                ->execute([$at, $s('ride_id')]);
            break;

        case 'request.created':
        case 'sync.request':
            upsert($pdo, 'requests', 'request_id', known([
                'request_id' => $s('request_id'),
                'ride_id' => $s('ride_id'),
                'passenger_id' => $s('passenger_id'),
                'status' => $s('status') ?? 'PENDING',
                'created_at' => $at,
            ]));
            break;

        case 'request.rejected':
            upsert($pdo, 'requests', 'request_id', known([
                'request_id' => $s('request_id'),
                'ride_id' => $s('ride_id'),
                'passenger_id' => $s('passenger_id'),
                'status' => 'REJECTED',
            ]));
            break;

        case 'match.created':
        case 'sync.match':
            $status = $s('status');
            upsert($pdo, 'matches', 'match_id', known([
                'match_id' => $s('match_id'),
                'ride_id' => $s('ride_id'),
                'request_id' => $s('request_id'),
                'driver_id' => $s('driver_id'),
                'passenger_id' => $s('passenger_id'),
                'status' => $status === null ? 'ACTIVO' : (MATCH_STATUS[$status] ?? $status),
                'created_at' => $at,
                'updated_at' => $at,
            ]));
            if ($s('request_id') !== null) {
                $pdo->prepare("UPDATE requests SET status = 'ACCEPTED' WHERE request_id = ?")
                    ->execute([$s('request_id')]);
            }
            $seats = $i('available_seats');
            if ($seats !== null) {
                // El estado se decide aquí y no en SQL: SQLite no compara '0' con 0.
                $pdo->prepare("UPDATE rides SET available_seats = ?, updated_at = ?,
                    status = CASE WHEN status = 'CANCELADO' THEN status ELSE ? END WHERE ride_id = ?")
                    ->execute([$seats, $at, $seats === 0 ? 'LLENO' : 'ACTIVO', $s('ride_id')]);
            }
            break;

        case 'match.completed':
            $pdo->prepare("UPDATE matches SET status = 'COMPLETADO', updated_at = ? WHERE match_id = ?")
                ->execute([$at, $s('match_id')]);
            break;

        case 'review.created':
        case 'sync.review':
            upsert($pdo, 'reviews', 'review_id', known([
                'review_id' => $s('review_id'),
                'match_id' => $s('match_id'),
                'reviewer_id' => $s('reviewer_id'),
                'reviewee_id' => $s('reviewee_id'),
                'score' => $i('score'),
                'comment' => $s('comment'),
                'created_at' => $at,
            ]));
            break;

        case 'report.created':
        case 'sync.report':
            // El estado (abierto/resuelto) lo lleva el panel: no se toca aquí.
            upsert($pdo, 'reports', 'report_id', known([
                'report_id' => $s('report_id'),
                'match_id' => $s('match_id'),
                'reporter_id' => $s('reporter_id'),
                'reported_user_id' => $s('reported_user_id'),
                'category' => $s('category'),
                'description' => $s('description'),
                'created_at' => $at,
            ]));
            break;
    }
}
