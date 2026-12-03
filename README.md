# Panel de administración de CURides

Panel en **PHP puro** (sin framework ni Composer) para Hostinger:

- `index.php`: página pública para descargar el APK.
- `webhook.php`: recibe los eventos firmados del backend de CURides.
- `admin/`: panel con contraseña, por secciones:
  - **Resumen**: cifras, actividad de 14 días, mapa de viajes activos,
    próximas salidas, rutas más publicadas y actividad reciente.
  - **Viajes**: filtros (activos, llenos, ya salieron, cancelados), mapa con
    las rutas por calle, conductor, solicitudes y pasajeros de cada viaje.
  - **Usuarios**: vista de conductores (viajes publicados, pasajeros llevados)
    y de pasajeros (solicitudes, viajes hechos), con calificación y reportes.
  - **Matches**, **Reportes y reseñas** (marcar reportes como resueltos) y
    **Actividad** (bitácora con nombres).

Requisitos: **PHP 7.4 o superior** y **MySQL/MariaDB**. Probado en PHP 7.4 y
8.3, con MariaDB 10.11, y con Apache aplicando el `.htaccess`.

## Publicar en Hostinger con Git

La raíz de este repositorio es la raíz del sitio: Hostinger lo clona dentro de
`public_html`. El `.htaccess` bloquea `.git`, `app/`, `tests/` y este README.

1. **Base de datos.** hPanel → Bases de datos → MySQL: crea una base y un
   usuario. Las tablas se crean solas en la primera visita.
2. **Configuración (fuera de `public_html`).** Con el Administrador de
   archivos, en `domains/TU-DOMINIO/` (la carpeta que **contiene** a
   `public_html`) crea `curides-panel-config.php` con el contenido de
   [`app/config.example.php`](app/config.example.php) y llena:
   - `db`: los datos del paso 1;
   - `webhook_secret`: un secreto largo y aleatorio;
   - `admin_password_hash`: el hash de tu contraseña del panel.

   Para generar los dos últimos sin instalar nada, abre la Terminal de hPanel
   (planes con SSH) y ejecuta:
   ```
   php -r "echo bin2hex(random_bytes(32)), PHP_EOL;"
   php -r "echo password_hash('TU-CONTRASEÑA', PASSWORD_DEFAULT), PHP_EOL;"
   ```
3. **Git.** hPanel → Avanzado → **GIT**:
   - Repositorio: `https://github.com/JavierCeti/panel_php.git`
   - Rama: `main`
   - Directorio: vacío (= `public_html`). Debe estar vacío la primera vez:
     borra el `default.php` que crea Hostinger.

   Pulsa **Crear** y después **Desplegar**.
4. **Despliegue automático (opcional).** En esa misma sección activa
   *Auto Deployment*, copia la URL del webhook que muestra Hostinger y pégala
   en GitHub → Settings → Webhooks → Add webhook (tipo `application/json`).
   Cada `git push` a `main` actualizará el sitio.
5. **SSL.** hPanel → Seguridad → SSL: actívalo. El `.htaccess` redirige todo a
   HTTPS.
6. **APK.** Súbelo a `public_html/apk/` con el Administrador de archivos y
   pon su nombre, versión y SHA-256 en la configuración (`apk`). Git no lo
   toca: está en `.gitignore`.
7. **Conectar el backend.** En el `.env` del servidor de CURides:
   ```
   ADMIN_WEBHOOK_URL=https://TU-DOMINIO/webhook.php
   ADMIN_WEBHOOK_SECRET=el mismo webhook_secret del paso 2
   ```
   y reinicia la API. Desde ese momento la actividad aparece en el panel.
8. **Datos anteriores.** El panel solo recibe lo que pasa después de conectar
   el webhook. Para mandarle lo que ya existía (usuarios, viajes, matches…),
   en el servidor corre una vez:
   ```
   docker compose exec api python -m core.panel_sync
   ```
   Se puede repetir sin duplicar nada: el panel actualiza cada registro.

> Si no usas Git, también puedes subir los archivos por FTP a `public_html`.
> La configuración puede ir en `app/config.php` (protegido por
> `app/.htaccess`), pero fuera de `public_html` es más seguro.

## Seguridad

- Cada evento llega firmado con HMAC-SHA256 sobre el cuerpo exacto; sin la
  firma correcta se rechaza (401).
- Se rechazan eventos con más de 5 minutos de antigüedad y los duplicados se
  descartan por su `id` (el backend reintenta hasta 3 veces).
- El panel usa sesión con cookie `HttpOnly`/`Secure`/`SameSite=Strict`, token
  CSRF en el acceso y la salida, espera de 1 s tras un intento fallido, y
  escapa todo el texto que viene de usuarios.
- Al eliminar una cuenta en la app, el panel borra su nombre y carrera y solo
  conserva el identificador.
- El repositorio es público y no contiene secretos: la configuración real
  nunca se sube (`.gitignore`).

## Protocolo del webhook

`POST /webhook.php` con cabecera `X-CURides-Signature: sha256=<hmac>` y cuerpo:

```json
{"id": "<uuid>", "event": "ride.created", "occurred_at": 1764000000, "data": {...}}
```

Eventos: `user.registered`, `profile.created`, `profile.updated`,
`user.deleted`, `ride.created`, `ride.deactivated`, `request.created`,
`request.rejected`, `match.created`, `match.completed`, `review.created`,
`report.created`.

Sincronización: `sync.user`, `sync.profile`, `sync.ride`, `sync.request`,
`sync.match`, `sync.review` y `sync.report` traen el estado completo de cada
registro y su fecha original en `data.at` (UTC). No aparecen en la actividad.

El mapa usa Leaflet (unpkg, con SRI), mosaicos de OpenStreetMap y rutas de
OSRM desde el navegador del administrador; la página fija una política CSP
que solo permite esos orígenes.

Respuestas: `201` guardado, `200` duplicado, `400` formato o antigüedad,
`401` firma, `405` método, `413` cuerpo grande, `500` error al guardar.

## Pruebas

Requieren Docker y Python 3.10+ (sin dependencias extra):

```
python3 tests/test_integracion.py
PANEL_DB=mysql PHP_VERSION=7.4 python3 tests/test_integracion.py
```

Cubren el webhook, el panel con login, la página pública, y Apache con el
`.htaccess` y la configuración fuera de la carpeta pública.
