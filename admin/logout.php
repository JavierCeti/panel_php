<?php
declare(strict_types=1);
require dirname(__DIR__) . '/app/bootstrap.php';
require dirname(__DIR__) . '/app/auth.php';
start_admin_session();
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && check_csrf()) {
    $_SESSION = [];
    session_destroy();
}
header('Location: login.php');
