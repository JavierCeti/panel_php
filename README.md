# Panel de administración de CURides (PHP)

PHP puro, sin framework ni Composer. Funciona en hosting compartido de
Hostinger con **PHP 7.4 o superior** (probado en 7.4 y 8.3) y **MySQL/MariaDB**
(probado en MariaDB 10.11). Solo usa extensiones que Hostinger trae activas:
PDO MySQL, sesiones y hash.

Incluye:
- `public_html/index.php`: página pública para descargar el APK.
- `public_html/webhook.php`: recibe los eventos firmados del backend.
- `public_html/admin/`: panel con acceso por contraseña (viajes, matches,
  reportes, reseñas y actividad reciente; se actualiza cada minuto).

## Instalar en Hostinger

1. **Base de datos.** hPanel → Bases de datos → MySQL: crea una base y un
   usuario. Las tablas se crean solas en la primera petición.
2. **Archivos.** Con el Administrador de archivos o FTP, dentro de
   `domains/TU-DOMINIO/`:
   - sube el contenido de `public_html/` a `public_html/`;
   - sube la carpeta `app/` **al lado** de `public_html/`, no dentro. Así sus
     archivos (incluida la configuración con secretos) no quedan expuestos.
3. **Configuración.** En `app/`, copia `config.example.php` como `config.php`
   y llena:
   - `db`: los datos de la base del paso 1;
   - `webhook_secret`: un secreto largo (`php -r "echo bin2hex(random_bytes(32));"`);
   - `admin_password_hash`: `php -r "echo password_hash('tu-contraseña', PASSWORD_DEFAULT);"`.
     Si no tienes PHP a mano, usa la Terminal de hPanel (planes con SSH).
4. **APK.** Sube el archivo a `public_html/apk/` y pon su nombre, versión y
   SHA-256 en `config.php` (`apk`).
5. **SSL.** hPanel → Seguridad → SSL: actívalo para el dominio. El
   `.htaccess` redirige todo a HTTPS.
6. **Backend.** En el `.env` del servidor del backend pon:
   ```
   ADMIN_WEBHOOK_URL=https://TU-DOMINIO/webhook.php
   ADMIN_WEBHOOK_SECRET=el mismo webhook_secret del paso 3
   ```
   y reinicia la API. Desde ese momento cada registro, viaje, solicitud,
   match, reseña y reporte aparece en el panel.

## Seguridad

- Cada evento llega firmado con HMAC-SHA256 sobre el cuerpo exacto; sin la
  firma correcta se rechaza (401).
- Se rechazan eventos con más de 5 minutos de antigüedad y se descartan los
  duplicados por su `id` (el backend reintenta hasta 3 veces).
- El panel usa sesión con cookie `HttpOnly`/`Secure`/`SameSite=Strict`,
  token CSRF en el login y la salida, espera de 1 s tras un intento fallido
  y escapa todo el texto que viene de usuarios.
- Al eliminar una cuenta en la app, el panel borra su nombre y carrera y solo
  conserva el identificador para que las cifras cuadren.

## Eventos que envía el backend

`user.registered`, `profile.created`, `user.deleted`, `ride.created`,
`ride.deactivated`, `request.created`, `request.rejected`, `match.created`,
`match.completed`, `review.created`, `report.created`.

Formato: `{"id": "<uuid>", "event": "...", "occurred_at": <unix>, "data": {...}}`
con la cabecera `X-CURides-Signature: sha256=<hmac>`.

## Pruebas

Desde la raíz del repositorio (requiere Docker):

```
DATABASE_URL=sqlite+aiosqlite:// SECRET_KEY=x ADMIN_PASSWORD=x \
  uv run --project backend python admin-php/tests/test_integracion.py
```

Con `PANEL_DB=mysql` usa MariaDB y con `PHP_VERSION=7.4` cambia de versión.
