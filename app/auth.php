<?php
declare(strict_types=1);

function start_admin_session(): void
{
    if (session_status() === PHP_SESSION_ACTIVE) {
        return;
    }
    $https = ($_SERVER['HTTPS'] ?? '') === 'on'
        || ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https';
    session_name('CURIDESADMIN');
    session_set_cookie_params([
        'lifetime' => 0,
        'path' => '/admin',
        'secure' => $https,
        'httponly' => true,
        'samesite' => 'Strict',
    ]);
    session_start();
}

function csrf_token(): string
{
    start_admin_session();
    if (empty($_SESSION['csrf'])) {
        $_SESSION['csrf'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf'];
}

function check_csrf(): bool
{
    start_admin_session();
    return is_string($_POST['csrf'] ?? null)
        && !empty($_SESSION['csrf'])
        && hash_equals($_SESSION['csrf'], $_POST['csrf']);
}

function require_admin(): void
{
    start_admin_session();
    if (empty($_SESSION['admin'])) {
        header('Location: login.php');
        exit;
    }
}

function attempt_login(string $user, string $password): bool
{
    $c = config();
    $hash = (string) ($c['admin_password_hash'] ?? '');
    $ok = $hash !== ''
        && hash_equals((string) ($c['admin_user'] ?? 'admin'), $user)
        && password_verify($password, $hash);
    if (!$ok) {
        sleep(1); // frena intentos por fuerza bruta
        return false;
    }
    session_regenerate_id(true);
    $_SESSION['admin'] = true;
    return true;
}
