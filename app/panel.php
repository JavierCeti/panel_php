<?php
declare(strict_types=1);

/**
 * Datos del panel ya cruzados (nombres, rutas, cifras por persona).
 * El piloto es pequeño: se carga todo una vez y se cruza en PHP, igual en
 * MySQL que en SQLite.
 */
final class PanelData
{
    /** @var array<string,array> */
    public $users = [];
    /** @var array<string,array> */
    public $rides = [];
    /** @var array<string,array> */
    public $requests = [];
    /** @var array<string,array> */
    public $matches = [];
    /** @var array[] */
    public $reviews = [];
    /** @var array[] */
    public $reports = [];
    /** @var int */
    private $now;

    public function __construct(PDO $pdo, ?int $now = null)
    {
        $this->now = $now ?? time();
        $all = fn (string $sql) => $pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC);
        foreach ($all('SELECT * FROM users') as $u) {
            $this->users[$u['user_id']] = $u;
        }
        foreach ($all('SELECT * FROM rides ORDER BY departure_time DESC') as $r) {
            $r['salida'] = $this->nextDeparture($r);
            $r['estado'] = $this->rideState($r);
            $this->rides[$r['ride_id']] = $r;
        }
        foreach ($all('SELECT * FROM requests ORDER BY created_at DESC') as $q) {
            $this->requests[$q['request_id']] = $q;
        }
        foreach ($all('SELECT * FROM matches ORDER BY created_at DESC') as $m) {
            // Matches anteriores a esta versión no traían conductor ni pasajero.
            $ride = $this->rides[$m['ride_id']] ?? null;
            $request = $this->requests[$m['request_id'] ?? ''] ?? null;
            $m['driver_id'] = $m['driver_id'] ?: ($ride['driver_id'] ?? null);
            $m['passenger_id'] = $m['passenger_id'] ?: ($request['passenger_id'] ?? null);
            $this->matches[$m['match_id']] = $m;
        }
        $this->reviews = $all('SELECT * FROM reviews ORDER BY created_at DESC');
        $this->reports = $all('SELECT * FROM reports ORDER BY created_at DESC');
    }

    /**
     * Próxima salida: la fecha publicada o, en los recurrentes que ya
     * pasaron, la siguiente repetición (diaria, semanal o de lunes a viernes).
     */
    private function nextDeparture(array $r): ?int
    {
        $t = $r['departure_time'] ? strtotime((string) $r['departure_time']) : false;
        if ($t === false) {
            return null;
        }
        $recurring = $r['recurring'] ?? 'NONE';
        if ($recurring === 'NONE' || $recurring === null || $t >= $this->now) {
            return $t;
        }
        $step = $recurring === 'WEEKLY' ? 7 * 86400 : 86400;
        $t += (int) ceil(($this->now - $t) / $step) * $step;
        if ($recurring === 'MON_FRI') {
            while ((int) date('N', $t) >= 6) {
                $t += 86400;
            }
        }
        return $t;
    }

    /** ACTIVO/LLENO pasan a PASADO cuando ya salieron (salvo los recurrentes). */
    private function rideState(array $r): string
    {
        $status = (string) $r['status'];
        if (in_array($status, ['ACTIVO', 'LLENO'], true) && ($r['recurring'] ?? 'NONE') === 'NONE') {
            $departure = $r['departure_time'] ? strtotime((string) $r['departure_time']) : false;
            if ($departure !== false && $departure < $this->now) {
                return 'PASADO';
            }
        }
        return $status;
    }

    public function name(?string $userId): string
    {
        if ($userId === null || $userId === '') {
            return 'Desconocido';
        }
        $u = $this->users[$userId] ?? null;
        if ($u && $u['deleted_at']) {
            return 'Cuenta eliminada';
        }
        return $u && $u['full_name'] ? (string) $u['full_name'] : 'Usuario ' . substr($userId, 0, 6);
    }

    public function route(?string $rideId): string
    {
        $r = $this->rides[$rideId ?? ''] ?? null;
        return $r ? $r['origin_name'] . ' → ' . $r['destination_name'] : '';
    }

    /** Solicitudes y matches de un viaje. */
    public function rideStats(string $rideId): array
    {
        $req = array_filter($this->requests, fn ($q) => $q['ride_id'] === $rideId);
        $passengers = [];
        foreach ($this->matches as $m) {
            if ($m['ride_id'] === $rideId) {
                $passengers[] = $this->name($m['passenger_id']);
            }
        }
        return [
            'requests' => count($req),
            'pending' => count(array_filter($req, fn ($q) => $q['status'] === 'PENDING')),
            'passengers' => $passengers,
        ];
    }

    /** Cifras de cada persona, como conductor y como pasajero. */
    public function userStats(string $userId): array
    {
        $rides = array_filter($this->rides, fn ($r) => $r['driver_id'] === $userId);
        $sent = array_filter($this->requests, fn ($q) => $q['passenger_id'] === $userId);
        $asDriver = array_filter($this->matches, fn ($m) => $m['driver_id'] === $userId);
        $asPassenger = array_filter($this->matches, fn ($m) => $m['passenger_id'] === $userId);
        $scores = array_column(array_filter($this->reviews, fn ($v) => $v['reviewee_id'] === $userId), 'score');
        return [
            'rides' => count($rides),
            'seats' => array_sum(array_map(fn ($r) => (int) $r['available_seats'], $rides)) + count($asDriver),
            'carried' => count($asDriver),
            'sent' => count($sent),
            'accepted' => count(array_filter($sent, fn ($q) => $q['status'] === 'ACCEPTED')),
            'trips' => count($asPassenger),
            'rating' => $scores ? array_sum($scores) / count($scores) : null,
            'ratings' => count($scores),
            'reported' => count(array_filter($this->reports, fn ($p) => $p['reported_user_id'] === $userId)),
        ];
    }

    public function kpis(): array
    {
        $alive = array_filter($this->users, fn ($u) => !$u['deleted_at']);
        $drivers = count(array_filter($alive, fn ($u) => (int) $u['is_driver'] === 1));
        $accepted = count(array_filter($this->requests, fn ($q) => $q['status'] === 'ACCEPTED'));
        $scores = array_filter(array_column($this->reviews, 'score'), fn ($v) => $v !== null);
        return [
            'users' => count($alive),
            'drivers' => $drivers,
            'passengers' => count($alive) - $drivers,
            'active_rides' => count(array_filter($this->rides, fn ($r) => in_array($r['estado'], ['ACTIVO', 'LLENO'], true))),
            'rides' => count($this->rides),
            'requests' => count($this->requests),
            'pending' => count(array_filter($this->requests, fn ($q) => $q['status'] === 'PENDING')),
            'acceptance' => $this->requests ? (int) round(100 * $accepted / count($this->requests)) : null,
            'active_matches' => count(array_filter($this->matches, fn ($m) => $m['status'] === 'ACTIVO')),
            'completed' => count(array_filter($this->matches, fn ($m) => $m['status'] === 'COMPLETADO')),
            'open_reports' => count(array_filter($this->reports, fn ($p) => $p['status'] === 'ABIERTO')),
            'rating' => $scores ? array_sum($scores) / count($scores) : null,
            'ratings' => count($scores),
        ];
    }

    /** Viajes publicados, solicitudes y matches por día (últimos $days días). */
    public function daily(int $days = 14): array
    {
        $series = [];
        for ($k = $days - 1; $k >= 0; $k--) {
            $series[date('Y-m-d', strtotime("-$k days", $this->now))] = ['rides' => 0, 'requests' => 0, 'matches' => 0];
        }
        foreach (['rides' => $this->rides, 'requests' => $this->requests, 'matches' => $this->matches] as $key => $rows) {
            foreach ($rows as $row) {
                $day = substr((string) $row['created_at'], 0, 10);
                if (isset($series[$day])) {
                    $series[$day][$key]++;
                }
            }
        }
        return $series;
    }

    /** Rutas más publicadas. */
    public function topRoutes(int $limit = 5): array
    {
        $counts = [];
        foreach ($this->rides as $r) {
            $key = $r['origin_name'] . ' → ' . $r['destination_name'];
            $counts[$key] = ($counts[$key] ?? 0) + 1;
        }
        arsort($counts);
        return array_slice($counts, 0, $limit, true);
    }

    /** Próximas salidas activas, de la más cercana a la más lejana. */
    public function upcoming(int $limit = 6): array
    {
        $rows = array_filter($this->rides, fn ($r) => in_array($r['estado'], ['ACTIVO', 'LLENO'], true));
        usort($rows, fn ($a, $b) => (int) $a['salida'] <=> (int) $b['salida']);
        return array_slice($rows, 0, $limit);
    }

    /** Viajes con coordenadas para el mapa. */
    public function mapRides(array $rides): array
    {
        $out = [];
        foreach ($rides as $r) {
            if ($r['origin_lat'] === null || $r['destination_lat'] === null) {
                continue;
            }
            $st = $this->rideStats($r['ride_id']);
            $driver = $this->users[$r['driver_id']] ?? null;
            $out[] = [
                'id' => (string) $r['ride_id'],
                'from' => [(float) $r['origin_lat'], (float) $r['origin_lon']],
                'to' => [(float) $r['destination_lat'], (float) $r['destination_lon']],
                'origin' => (string) $r['origin_name'],
                'destination' => (string) $r['destination_name'],
                'driver' => $this->name($r['driver_id']),
                'when' => fecha_salida($r['salida']),
                'seats' => (int) $r['available_seats'],
                'state' => $r['estado'],
                'major' => $driver['major'] ?? null,
                'repeats' => ($r['recurring'] ?? 'NONE') !== 'NONE',
                'requests' => $st['requests'],
                'pending' => $st['pending'],
                'passengers' => $st['passengers'],
            ];
        }
        return $out;
    }

    /** Texto legible de un evento de la bitácora. */
    public function describe(string $event, array $d): string
    {
        $match = $this->matches[$d['match_id'] ?? ''] ?? null;
        $request = $this->requests[$d['request_id'] ?? ''] ?? null;
        $rideId = $d['ride_id'] ?? ($d['id'] ?? ($match['ride_id'] ?? ($request['ride_id'] ?? null)));
        $ride = $this->rides[$rideId ?? ''] ?? null;
        $route = $ride ? $this->route($rideId) : trim(($d['origin_name'] ?? '') . ' → ' . ($d['destination_name'] ?? ''), ' →');
        switch ($event) {
            case 'user.registered':
                return $this->name($d['user_id'] ?? null);
            case 'profile.created':
                return $this->name($d['user_id'] ?? null) . ' · ' . ($d['major'] ?? '')
                    . (empty($d['is_driver']) ? ' · pasajero' : ' · conductor');
            case 'profile.updated':
                return $this->name($d['user_id'] ?? null);
            case 'user.deleted':
                return 'Usuario ' . substr((string) ($d['user_id'] ?? ''), 0, 6);
            case 'ride.created':
                return $this->name($d['driver_id'] ?? ($ride['driver_id'] ?? null)) . ' · ' . $route
                    . (isset($d['departure_time']) ? ' · ' . fecha_salida($d['departure_time']) : '');
            case 'ride.deactivated':
                return $route;
            case 'request.created':
            case 'request.rejected':
                return $this->name($d['passenger_id'] ?? ($request['passenger_id'] ?? null)) . ' → ' . $route;
            case 'match.created':
            case 'match.completed':
                return $this->name($match['driver_id'] ?? ($d['driver_id'] ?? null)) . ' con '
                    . $this->name($match['passenger_id'] ?? ($d['passenger_id'] ?? null)) . ' · ' . $route;
            case 'review.created':
                return str_repeat('★', (int) ($d['score'] ?? 0)) . ' '
                    . $this->name($d['reviewer_id'] ?? null) . ' → ' . $this->name($d['reviewee_id'] ?? null);
            case 'report.created':
                return categoria($d['category'] ?? null) . ' · ' . $this->name($d['reporter_id'] ?? null)
                    . ' reportó a ' . $this->name($d['reported_user_id'] ?? null);
        }
        return '';
    }
}

const EVENT_LABELS = [
    'user.registered' => 'Registro', 'profile.created' => 'Perfil creado', 'profile.updated' => 'Perfil editado',
    'user.deleted' => 'Cuenta eliminada', 'ride.created' => 'Viaje publicado', 'ride.deactivated' => 'Viaje cancelado',
    'request.created' => 'Solicitud', 'request.rejected' => 'Solicitud rechazada',
    'match.created' => 'Match', 'match.completed' => 'Viaje completado',
    'review.created' => 'Reseña', 'report.created' => 'Reporte', 'panel.reset' => 'Datos de prueba reiniciados',
];

const REQUEST_LABELS = ['PENDING' => 'Pendiente', 'ACCEPTED' => 'Aceptada', 'REJECTED' => 'Rechazada'];

function categoria(?string $code): string
{
    $labels = ['SAFETY' => 'Seguridad', 'BEHAVIOR' => 'Conducta', 'NO_SHOW' => 'No se presentó', 'OTHER' => 'Otro'];
    return $labels[(string) $code] ?? (string) $code;
}

/** @param int|string|null $value marca de tiempo o fecha ISO */
function fecha_salida($value): string
{
    $t = is_int($value) ? $value : ($value ? strtotime((string) $value) : false);
    if ($t === false) {
        return '';
    }
    $dias = ['dom', 'lun', 'mar', 'mié', 'jue', 'vie', 'sáb'];
    return $dias[(int) date('w', $t)] . ' ' . date('d/m H:i', $t);
}

function fecha_corta($value): string
{
    $t = is_int($value) ? $value : ($value ? strtotime((string) $value) : false);
    return $t === false ? '' : date('d/m H:i', $t);
}

/** Iniciales para el avatar. */
function iniciales(string $name): string
{
    $parts = preg_split('/\s+/u', trim($name)) ?: [];
    $out = '';
    foreach (array_slice($parts, 0, 2) as $part) {
        $out .= mb_strtoupper(mb_substr($part, 0, 1));
    }
    return $out !== '' ? $out : '?';
}
