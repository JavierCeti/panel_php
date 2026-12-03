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
        project_event($pdo, $payload['event'], $payload['data'], date('Y-m-d H:i:s', $payload['occurred_at']));
        $pdo->commit();
        return 'stored';
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
}

/** Refleja cada tipo de evento en las tablas de estado. Los desconocidos solo quedan en la bitácora. */
function project_event(PDO $pdo, string $event, array $d, string $at): void
{
    $s = fn ($key) => isset($d[$key]) ? (string) $d[$key] : null;

    switch ($event) {
        case 'user.registered':
            upsert($pdo, 'users', 'user_id', [
                'user_id' => $s('user_id'),
                'role' => $s('role'),
                'registered_at' => $at,
            ]);
            break;

        case 'profile.created':
            $pdo->prepare('INSERT INTO users (user_id) SELECT ? WHERE NOT EXISTS (SELECT 1 FROM users WHERE user_id = ?)')
                ->execute([$s('user_id'), $s('user_id')]);
            $pdo->prepare('UPDATE users SET full_name = ?, major = ?, is_driver = ? WHERE user_id = ?')
                ->execute([$s('full_name'), $s('major'), empty($d['is_driver']) ? 0 : 1, $s('user_id')]);
            break;

        case 'user.deleted':
            // Se conserva solo el identificador para que las cifras cuadren.
            $pdo->prepare('UPDATE users SET deleted_at = ?, full_name = NULL, major = NULL WHERE user_id = ?')
                ->execute([$at, $s('user_id')]);
            break;

        case 'ride.created':
            upsert($pdo, 'rides', 'ride_id', [
                'ride_id' => $s('id'),
                'driver_id' => $s('driver_id'),
                'origin_name' => $s('origin_name'),
                'destination_name' => $s('destination_name'),
                'departure_time' => $s('departure_time'),
                'available_seats' => isset($d['available_seats']) ? (int) $d['available_seats'] : null,
                'recurring' => $s('recurring'),
                'status' => 'ACTIVO',
                'created_at' => $at,
                'updated_at' => $at,
            ]);
            break;

        case 'ride.deactivated':
            $pdo->prepare("UPDATE rides SET status = 'CANCELADO', updated_at = ? WHERE ride_id = ?")
                ->execute([$at, $s('ride_id')]);
            break;

        case 'request.created':
            $pdo->prepare('UPDATE rides SET requests = requests + 1, updated_at = ? WHERE ride_id = ?')
                ->execute([$at, $s('ride_id')]);
            break;

        case 'match.created':
            upsert($pdo, 'matches', 'match_id', [
                'match_id' => $s('match_id'),
                'ride_id' => $s('ride_id'),
                'request_id' => $s('request_id'),
                'status' => 'ACTIVO',
                'created_at' => $at,
                'updated_at' => $at,
            ]);
            $seats = isset($d['available_seats']) ? (int) $d['available_seats'] : null;
            $pdo->prepare('UPDATE rides SET matches = matches + 1, updated_at = ? WHERE ride_id = ?')
                ->execute([$at, $s('ride_id')]);
            if ($seats !== null) {
                // El estado se decide aquí y no en SQL: SQLite no compara '0' con 0.
                $pdo->prepare('UPDATE rides SET available_seats = ?, status = ? WHERE ride_id = ?')
                    ->execute([$seats, $seats === 0 ? 'LLENO' : 'ACTIVO', $s('ride_id')]);
            }
            break;

        case 'match.completed':
            $pdo->prepare("UPDATE matches SET status = 'COMPLETADO', updated_at = ? WHERE match_id = ?")
                ->execute([$at, $s('match_id')]);
            break;

        case 'review.created':
            upsert($pdo, 'reviews', 'review_id', [
                'review_id' => $s('review_id'),
                'match_id' => $s('match_id'),
                'score' => isset($d['score']) ? (int) $d['score'] : null,
                'created_at' => $at,
            ]);
            break;

        case 'report.created':
            upsert($pdo, 'reports', 'report_id', [
                'report_id' => $s('report_id'),
                'match_id' => $s('match_id'),
                'category' => $s('category'),
                'description' => $s('description'),
                'created_at' => $at,
            ]);
            break;
    }
}
