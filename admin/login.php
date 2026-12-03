<?php
declare(strict_types=1);
require dirname(__DIR__) . '/app/bootstrap.php';
require dirname(__DIR__) . '/app/auth.php';
start_admin_session();
header('X-Frame-Options: DENY');

$error = '';
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    if (!check_csrf()) {
        $error = 'La sesión expiró; vuelve a intentarlo.';
    } elseif (attempt_login((string) ($_POST['user'] ?? ''), (string) ($_POST['password'] ?? ''))) {
        header('Location: index.php');
        exit;
    } else {
        $error = 'Usuario o contraseña incorrectos.';
    }
}
?><!doctype html>
<html lang="es"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<meta name="robots" content="noindex"><title>Acceso · CURides Panel</title>
<link rel="icon" type="image/png" href="<?= e(asset('assets/favicon.png')) ?>">
<link rel="preconnect" href="https://fonts.googleapis.com"><link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=swap">
<link rel="stylesheet" href="<?= e(asset('estilo.css')) ?>"></head>
<body class="acceso">
<form method="post" class="acceso-caja">
  <img src="<?= e(asset('assets/logo.png')) ?>" alt="" width="44" height="44">
  <h1>Panel de CURides</h1>
  <p>Entra para ver cómo va el piloto.</p>
  <?php if ($error): ?><p class="error"><?= e($error) ?></p><?php endif; ?>
  <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
  <label class="campo">Usuario <input name="user" autocomplete="username" required autofocus></label>
  <label class="campo">Contraseña <input name="password" type="password" autocomplete="current-password" required></label>
  <button type="submit" class="btn primario">Entrar</button>
</form>
</body></html>
