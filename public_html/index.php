<?php
declare(strict_types=1);
require dirname(__DIR__) . '/app/bootstrap.php';
$apk = config()['apk'] ?? [];
$file = basename((string) ($apk['file'] ?? ''));
$available = $file !== '' && is_file(__DIR__ . '/apk/' . $file);
$sizeMb = $available ? round(filesize(__DIR__ . '/apk/' . $file) / 1048576, 1) : null;
?><!doctype html>
<html lang="es"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>CURides · Descargar app</title><link rel="stylesheet" href="estilo.css"></head>
<body class="centro">
<main class="tarjeta descarga">
  <h1>CURides</h1>
  <p>Movilidad universitaria compartida. Piloto para Android.</p>
  <?php if ($available): ?>
    <a class="boton" href="apk/<?= e(rawurlencode($file)) ?>" download>Descargar versión <?= e((string) ($apk['version'] ?? '')) ?> (<?= e((string) $sizeMb) ?> MB)</a>
    <?php if (!empty($apk['sha256'])): ?><p class="nota">SHA-256: <code><?= e((string) $apk['sha256']) ?></code></p><?php endif; ?>
  <?php else: ?>
    <p class="vacio">La descarga estará disponible pronto.</p>
  <?php endif; ?>
  <h2>Cómo instalar</h2>
  <ol>
    <li>Abre el archivo descargado y permite instalar desde tu navegador cuando Android lo pida.</li>
    <li>Si aparece el aviso de <em>desarrollador no verificado</em>, elige permitir: es una versión de prueba firmada por el equipo.</li>
    <li>Al terminar, desactiva de nuevo <em>Instalar apps desconocidas</em> para tu navegador en Ajustes.</li>
  </ol>
  <p class="nota">Piloto académico: usa tu correo universitario y no compartas domicilios en notas ni chat.</p>
</main>
</body></html>
