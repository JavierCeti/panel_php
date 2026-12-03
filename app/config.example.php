<?php
// Copia este archivo como curides-panel-config.php en la carpeta que contiene
// a public_html (en Hostinger: domains/TU-DOMINIO/) y llena los valores.
// Así los secretos quedan fuera de la carpeta pública. Nunca se sube a git.
return [
    // Hostinger: hPanel → Bases de datos → MySQL. Usa utf8mb4.
    'db' => [
        'dsn' => 'mysql:host=localhost;dbname=u000000000_curides;charset=utf8mb4',
        'user' => 'u000000000_curides',
        'password' => '',
    ],

    // El mismo valor que ADMIN_WEBHOOK_SECRET en el .env del backend.
    // Genera uno con: php -r "echo bin2hex(random_bytes(32));"
    'webhook_secret' => '',

    // Acceso al panel. Genera el hash con:
    // php -r "echo password_hash('tu-contraseña', PASSWORD_DEFAULT);"
    'admin_user' => 'admin',
    'admin_password_hash' => '',

    // APK publicado en public_html/apk/
    'apk' => [
        'file' => 'CURides-piloto-1.3.0.apk',
        'version' => '1.3.0',
        'sha256' => '',
    ],

    'timezone' => 'America/Mexico_City',
];
