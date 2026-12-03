<?php
declare(strict_types=1);

// Configuración, en este orden:
// 1. la ruta en CURIDES_CONFIG (pruebas);
// 2. curides-panel-config.php FUERA de public_html (recomendado en Hostinger:
//    domains/TU-DOMINIO/curides-panel-config.php), así ningún secreto queda
//    dentro de la carpeta pública;
// 3. app/config.php (protegido por app/.htaccess).
$configPath = getenv('CURIDES_CONFIG') ?: null;
if ($configPath === null) {
    foreach ([dirname(__DIR__, 2) . '/curides-panel-config.php', __DIR__ . '/config.php'] as $candidate) {
        if (is_file($candidate)) {
            $configPath = $candidate;
            break;
        }
    }
}
if ($configPath === null || !is_file($configPath)) {
    http_response_code(500);
    exit('Falta la configuración: copia app/config.example.php como '
        . 'curides-panel-config.php junto a public_html.');
}
$config = require $configPath;
date_default_timezone_set($config['timezone'] ?? 'America/Mexico_City');

require_once __DIR__ . '/schema.php';
require_once __DIR__ . '/events.php';

function config(): array
{
    global $config;
    return $config;
}

function db(): PDO
{
    static $pdo = null;
    if ($pdo === null) {
        $c = config()['db'];
        $pdo = new PDO($c['dsn'], $c['user'] ?? null, $c['password'] ?? null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
        ensure_schema($pdo);
    }
    return $pdo;
}

/** Escapa texto para HTML. */
function e(?string $value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/** URL de un archivo propio con su versión, para que el navegador no use una copia vieja. */
function asset(string $path): string
{
    $file = dirname(__DIR__) . '/' . $path;
    return '../' . $path . (is_file($file) ? '?v=' . filemtime($file) : '');
}

function now_str(): string
{
    return date('Y-m-d H:i:s');
}

/** Inserta o actualiza una fila por su llave primaria (MySQL/MariaDB y SQLite). */
function upsert(PDO $pdo, string $table, string $key, array $row): void
{
    $cols = array_keys($row);
    $place = implode(',', array_map(fn ($c) => ':' . $c, $cols));
    $list = implode(',', $cols);
    $updates = array_filter($cols, fn ($c) => $c !== $key);
    if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') {
        $set = implode(',', array_map(fn ($c) => "$c = excluded.$c", $updates));
        $sql = "INSERT INTO $table ($list) VALUES ($place) ON CONFLICT($key) DO UPDATE SET $set";
    } else {
        $set = implode(',', array_map(fn ($c) => "$c = VALUES($c)", $updates));
        $sql = "INSERT INTO $table ($list) VALUES ($place) ON DUPLICATE KEY UPDATE $set";
    }
    $pdo->prepare($sql)->execute($row);
}
