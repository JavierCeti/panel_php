"""Pruebas de punta a punta del panel con PHP real en Docker.

- PanelTests: servidor integrado de PHP con SQLite o MariaDB, firmando los
  eventos igual que el backend de CURides (HMAC-SHA256 sobre el cuerpo).
- HtaccessTests: Apache con el .htaccess del repo, como en Hostinger, y la
  configuración fuera de la carpeta pública.

Requiere Docker y Python 3.10+, sin dependencias extra:

    python3 tests/test_integracion.py
    PANEL_DB=mysql PHP_VERSION=7.4 python3 tests/test_integracion.py
"""

import hashlib
import hmac
import http.cookiejar
import json
import os
import re
import shutil
import sqlite3
import subprocess
import tempfile
import time
import unittest
import urllib.error
import urllib.parse
import urllib.request
import uuid
from pathlib import Path

REPO = Path(__file__).resolve().parents[1]
SECRET = "secreto-integracion"
PASSWORD = "clave-de-prueba"
USE_MYSQL = os.environ.get("PANEL_DB") == "mysql"
PHP_VERSION = os.environ.get("PHP_VERSION", "8.3")
NET = "curides-panel-test"
MYSQL = "curides-panel-mariadb"
MYSQL_PW = "clave-mysql-prueba"


# ── Protocolo del webhook (igual que backend/core/webhooks.py) ──────────────

def build_payload(event, data, delivery_id=None, now=None):
    payload = {
        "id": delivery_id or str(uuid.uuid4()),
        "event": event,
        "occurred_at": int(now if now is not None else time.time()),
        "data": data,
    }
    return json.dumps(payload, ensure_ascii=False, separators=(",", ":")).encode()


def sign(body):
    return "sha256=" + hmac.new(SECRET.encode(), body, hashlib.sha256).hexdigest()


class _NoRedirect(urllib.request.HTTPRedirectHandler):
    def redirect_request(self, *args, **kwargs):
        return None


def request(base, opener, path, data=None, headers=None):
    req = urllib.request.Request(base + path, data=data, headers=headers or {})
    try:
        with opener.open(req, timeout=10) as resp:
            return resp.status, dict(resp.headers), resp.read().decode()
    except urllib.error.HTTPError as err:
        return err.code, dict(err.headers), err.read().decode()


def wait_until_up(url):
    # Cualquier respuesta HTTP (incluida la redirección a https) indica que ya arrancó.
    opener = urllib.request.build_opener(_NoRedirect())
    for _ in range(100):
        try:
            opener.open(url, timeout=1)
            return
        except urllib.error.HTTPError:
            return
        except Exception:
            time.sleep(0.2)
    raise RuntimeError(f"No respondió {url}")


def config_php(dsn, user, pw):
    return f"""<?php return [
  'db' => ['dsn' => '{dsn}', 'user' => {user}, 'password' => {pw}],
  'webhook_secret' => '{SECRET}',
  'admin_user' => 'admin',
  'admin_password_hash' => password_hash('{PASSWORD}', PASSWORD_DEFAULT),
  'apk' => ['file' => 'no-existe.apk', 'version' => '9.9.9', 'sha256' => ''],
  'timezone' => 'America/Mexico_City',
];"""


class PanelTests(unittest.TestCase):
    PORT = 18765
    BASE = f"http://127.0.0.1:{PORT}"

    @classmethod
    def setUpClass(cls):
        cls.tmp = tempfile.TemporaryDirectory()
        cfg = Path(cls.tmp.name)
        cfg.chmod(0o777)
        if USE_MYSQL:
            subprocess.run(["docker", "network", "create", NET], capture_output=True)
            subprocess.check_call(
                [
                    "docker", "run", "-d", "--rm", "--name", MYSQL, "--network", NET,
                    "-e", f"MARIADB_ROOT_PASSWORD={MYSQL_PW}",
                    "-e", "MARIADB_DATABASE=curides",
                    "-e", "MARIADB_USER=curides",
                    "-e", f"MARIADB_PASSWORD={MYSQL_PW}",
                    "mariadb:10.11",
                ],
                stdout=subprocess.DEVNULL,
            )
            for _ in range(90):
                ready = subprocess.run(
                    ["docker", "exec", MYSQL, "mariadb", "-ucurides", f"-p{MYSQL_PW}",
                     "-e", "SELECT 1", "curides"],
                    capture_output=True,
                )
                if ready.returncode == 0:
                    break
                time.sleep(1)
            image = f"curides-php-mysql:{PHP_VERSION}"
            subprocess.check_call(
                ["docker", "build", "-q", "-t", image, "--build-arg",
                 f"PHP_VERSION={PHP_VERSION}", str(REPO / "tests")],
                stdout=subprocess.DEVNULL,
            )
            network = ["--network", NET]
            config = config_php(f"mysql:host={MYSQL};dbname=curides;charset=utf8mb4",
                                "'curides'", f"'{MYSQL_PW}'")
        else:
            image, network = f"php:{PHP_VERSION}-cli", []
            config = config_php("sqlite:/cfg/panel.sqlite", "null", "null")
        (cfg / "config.php").write_text(config)
        cls.db_path = cfg / "panel.sqlite"
        cls.container = subprocess.check_output(
            [
                "docker", "run", "-d", "--rm", *network,
                "-p", f"127.0.0.1:{cls.PORT}:8000",
                "-v", f"{REPO}:/srv:ro",
                "-v", f"{cfg}:/cfg",
                "-e", "CURIDES_CONFIG=/cfg/config.php",
                image, "php", "-S", "0.0.0.0:8000", "-t", "/srv",
            ],
            text=True,
        ).strip()
        wait_until_up(cls.BASE + "/")

    @classmethod
    def tearDownClass(cls):
        subprocess.run(["docker", "rm", "-f", cls.container], capture_output=True)
        if USE_MYSQL:
            subprocess.run(["docker", "rm", "-f", MYSQL], capture_output=True)
            subprocess.run(["docker", "network", "rm", NET], capture_output=True)
        cls.tmp.cleanup()

    def post(self, body, signature=None):
        return request(
            self.BASE, urllib.request.build_opener(), "/webhook.php", body,
            {"Content-Type": "application/json", "X-CURides-Signature": signature or sign(body)},
        )

    def send(self, event, data, now=None, delivery_id=None):
        body = build_payload(event, data, delivery_id, now)
        status, _, _ = self.post(body)
        return status, body

    def query(self, sql):
        if USE_MYSQL:
            out = subprocess.run(
                ["docker", "exec", MYSQL, "mariadb", "-ucurides", f"-p{MYSQL_PW}",
                 "--batch", "-e", sql, "curides"],
                capture_output=True, text=True,
            )
            if out.returncode != 0:
                if "doesn't exist" in out.stderr:
                    return []
                raise RuntimeError(out.stderr)
            lines = out.stdout.splitlines()
            if not lines:
                return []
            cols = lines[0].split("\t")

            def conv(v):
                if v == "NULL":
                    return None
                return int(v) if v.lstrip("-").isdigit() else v

            return [dict(zip(cols, map(conv, ln.split("\t")))) for ln in lines[1:]]
        con = sqlite3.connect(self.db_path)
        con.row_factory = sqlite3.Row
        try:
            return [dict(r) for r in con.execute(sql)]
        except sqlite3.OperationalError as err:
            if "no such table" in str(err):
                return []
            raise
        finally:
            con.close()

    # ── Webhook ─────────────────────────────────────────────

    def test_1_rejects_get_and_bad_signature(self):
        status, _, _ = request(self.BASE, urllib.request.build_opener(), "/webhook.php")
        self.assertEqual(status, 405)
        status, _, text = self.post(build_payload("ride.created", {"id": "x"}), "sha256=" + "0" * 64)
        self.assertEqual(status, 401)
        self.assertIn("firma", text)

    def test_2_rejects_old_events(self):
        status, _ = self.send("ride.created", {"id": "viejo"}, now=time.time() - 3600)
        self.assertEqual(status, 400)
        self.assertEqual(self.query("SELECT * FROM rides WHERE ride_id='viejo'"), [])

    def test_3_full_flow_updates_panel_tables(self):
        for event, data in [
            ("user.registered", {"user_id": "u1", "role": "DRIVER"}),
            ("profile.created", {"user_id": "u1", "full_name": "Ana López", "major": "Computación", "is_driver": True}),
            ("user.registered", {"user_id": "u2", "role": "PASSENGER"}),
            ("profile.created", {"user_id": "u2", "full_name": "Beto Ruiz", "major": "Física", "is_driver": False}),
            ("ride.created", {"id": "r1", "driver_id": "u1", "origin_name": "CUCEI", "destination_name": "Tonalá Centro",
                              "origin_lat": 20.657, "origin_lon": -103.325, "destination_lat": 20.624, "destination_lon": -103.244,
                              "departure_time": "2099-12-03T14:00:00+00:00", "available_seats": 1, "recurring": "NONE",
                              "is_active": True}),
            ("request.created", {"request_id": "q1", "ride_id": "r1", "passenger_id": "u2", "status": "PENDING"}),
            ("match.created", {"match_id": "m1", "request_id": "q1", "ride_id": "r1", "driver_id": "u1",
                               "passenger_id": "u2", "status": "ACTIVE", "available_seats": 0}),
            ("report.created", {"report_id": "p1", "match_id": "m1", "reporter_id": "u2", "reported_user_id": "u1",
                                "category": "BEHAVIOR", "description": "Llegó tarde <b>"}),
            ("match.completed", {"match_id": "m1"}),
            ("review.created", {"review_id": "v1", "match_id": "m1", "reviewer_id": "u2", "reviewee_id": "u1",
                                "score": 4, "comment": "Puntual"}),
        ]:
            status, _ = self.send(event, data)
            self.assertEqual(status, 201, event)

        ride = self.query("SELECT * FROM rides WHERE ride_id='r1'")[0]
        self.assertEqual((ride["status"], ride["available_seats"]), ("LLENO", 0))
        self.assertAlmostEqual(float(ride["origin_lat"]), 20.657)
        self.assertEqual(self.query("SELECT status FROM requests WHERE request_id='q1'")[0]["status"], "ACCEPTED")
        match = self.query("SELECT * FROM matches WHERE match_id='m1'")[0]
        self.assertEqual((match["status"], match["driver_id"], match["passenger_id"]), ("COMPLETADO", "u1", "u2"))
        self.assertEqual(self.query("SELECT full_name FROM users WHERE user_id='u1'")[0]["full_name"], "Ana López")
        report = self.query("SELECT * FROM reports")[0]
        self.assertEqual((report["category"], report["reported_user_id"], report["status"]), ("BEHAVIOR", "u1", "ABIERTO"))
        self.assertEqual(self.query("SELECT comment FROM reviews WHERE review_id='v1'")[0]["comment"], "Puntual")

    def test_3b_sync_keeps_original_dates_and_state(self):
        for event, data in [
            ("sync.user", {"user_id": "s1", "role": "DRIVER", "at": "2026-11-20T18:30:00"}),
            ("sync.profile", {"user_id": "s1", "full_name": "Carla Sync", "major": "Química", "is_driver": True}),
            ("sync.ride", {"id": "sr1", "driver_id": "s1", "origin_name": "CUCS", "destination_name": "Zapopan",
                           "departure_time": "2026-11-21T13:00:00+00:00", "available_seats": 2, "recurring": "NONE",
                           "is_active": False, "at": "2026-11-20T19:00:00"}),
            ("sync.request", {"request_id": "sq1", "ride_id": "sr1", "passenger_id": "u2", "status": "REJECTED",
                              "at": "2026-11-20T20:00:00"}),
        ]:
            status, _ = self.send(event, data)
            self.assertEqual(status, 201, event)
        # 18:30 UTC = 12:30 en Ciudad de México.
        user = self.query("SELECT * FROM users WHERE user_id='s1'")[0]
        self.assertEqual((user["registered_at"], user["full_name"], user["is_driver"]), ("2026-11-20 12:30:00", "Carla Sync", 1))
        ride = self.query("SELECT status, created_at FROM rides WHERE ride_id='sr1'")[0]
        self.assertEqual((ride["status"], ride["created_at"]), ("CANCELADO", "2026-11-20 13:00:00"))
        self.assertEqual(self.query("SELECT status FROM requests WHERE request_id='sq1'")[0]["status"], "REJECTED")
        # Repetir la sincronización no duplica nada.
        self.send("sync.ride", {"id": "sr1", "driver_id": "s1", "is_active": False, "available_seats": 2})
        self.assertEqual(len(self.query("SELECT * FROM rides WHERE ride_id='sr1'")), 1)

    def test_9_reset_empties_panel(self):
        self.send("ride.created", {"id": "antes-reset", "driver_id": "u1", "origin_name": "X", "destination_name": "Y"})
        status, _ = self.send("panel.reset", {})
        self.assertEqual(status, 201)
        for table in ("users", "rides", "requests", "matches", "reviews", "reports"):
            self.assertEqual(self.query(f"SELECT * FROM {table}"), [], table)
        self.assertEqual([r["event"] for r in self.query("SELECT event FROM events")], ["panel.reset"])

    def test_4_duplicate_delivery_is_stored_once(self):
        status1, body = self.send("ride.created", {"id": "r2", "origin_name": "CUCS"}, delivery_id="dup-1")
        status2, _, _ = self.post(body)
        self.assertEqual((status1, status2), (201, 200))
        self.assertEqual(len(self.query("SELECT * FROM events WHERE delivery_id='dup-1'")), 1)

    def test_5_user_deleted_erases_name(self):
        self.send("user.registered", {"user_id": "u9", "role": "PASSENGER"})
        self.send("profile.created", {"user_id": "u9", "full_name": "Borrar Me", "major": "X"})
        self.send("user.deleted", {"user_id": "u9"})
        row = self.query("SELECT full_name, deleted_at FROM users WHERE user_id='u9'")[0]
        self.assertIsNone(row["full_name"])
        self.assertIsNotNone(row["deleted_at"])

    # ── Páginas ─────────────────────────────────────────────

    def test_6_public_page_without_apk(self):
        status, _, html = request(self.BASE, urllib.request.build_opener(), "/")
        self.assertEqual(status, 200)
        self.assertIn("Comparte el camino", html)
        self.assertIn("Muy pronto en Android", html)  # sin APK no hay enlace de descarga
        self.assertNotIn('href="apk/', html)

    def test_7_admin_requires_login_and_shows_data(self):
        jar = http.cookiejar.CookieJar()
        opener = urllib.request.build_opener(urllib.request.HTTPCookieProcessor(jar), _NoRedirect())

        status, headers, _ = request(self.BASE, opener, "/admin/index.php")
        self.assertEqual((status, headers.get("Location")), (302, "login.php"))

        _, _, html = request(self.BASE, opener, "/admin/login.php")
        csrf = re.search(r'name="csrf" value="([0-9a-f]+)"', html).group(1)
        bad = urllib.parse.urlencode({"csrf": csrf, "user": "admin", "password": "mal"}).encode()
        _, _, html = request(self.BASE, opener, "/admin/login.php", bad)
        self.assertIn("incorrectos", html)

        _, _, html = request(self.BASE, opener, "/admin/login.php")
        csrf = re.search(r'name="csrf" value="([0-9a-f]+)"', html).group(1)
        good = urllib.parse.urlencode({"csrf": csrf, "user": "admin", "password": PASSWORD}).encode()
        status, headers, _ = request(self.BASE, opener, "/admin/login.php", good)
        self.assertEqual((status, headers.get("Location")), (302, "index.php"))

        status, _, html = request(self.BASE, opener, "/admin/index.php")
        self.assertEqual(status, 200)
        self.assertIn("Viajes activos", html)
        self.assertIn("Mapa de viajes activos", html)
        self.assertIn('id="mapa-datos"', html)
        self.assertIn("Tonalá Centro", html)
        self.assertIn("Ana López con Beto Ruiz", html)  # actividad con nombres, no con ids

        _, _, html = request(self.BASE, opener, "/admin/index.php?v=viajes&f=LLENO")
        self.assertIn("CUCEI", html)
        self.assertIn("Beto Ruiz", html)  # pasajeros del viaje
        _, _, html = request(self.BASE, opener, "/admin/index.php?v=viajes&f=CANCELADO")
        self.assertNotIn("Tonalá Centro</td>", html)

        _, _, html = request(self.BASE, opener, "/admin/index.php?v=usuarios&f=conductores")
        self.assertIn("Ana López", html)
        self.assertNotIn("Beto Ruiz", html)
        self.assertIn("Pasajeros llevados", html)
        _, _, html = request(self.BASE, opener, "/admin/index.php?v=usuarios&f=pasajeros")
        self.assertIn("Beto Ruiz", html)
        self.assertNotIn("Ana López", html)

        _, _, html = request(self.BASE, opener, "/admin/index.php?v=reportes")
        self.assertIn("Llegó tarde &lt;b&gt;", html)
        self.assertNotIn("Llegó tarde <b>", html)
        self.assertIn("Puntual", html)
        csrf = re.search(r'name="csrf" value="([0-9a-f]+)"', html).group(1)

        # Resolver un reporte exige el token CSRF.
        data = urllib.parse.urlencode({"id": "p1", "estado": "RESUELTO"}).encode()
        status, _, _ = request(self.BASE, opener, "/admin/reporte.php", data)
        self.assertEqual(status, 400)
        data = urllib.parse.urlencode({"csrf": csrf, "id": "p1", "estado": "RESUELTO"}).encode()
        status, headers, _ = request(self.BASE, opener, "/admin/reporte.php", data)
        self.assertEqual((status, headers.get("Location")), (303, "index.php?v=reportes"))
        self.assertEqual(self.query("SELECT status FROM reports WHERE report_id='p1'")[0]["status"], "RESUELTO")
        # Una nueva sincronización no reabre el reporte.
        self.send("sync.report", {"report_id": "p1", "match_id": "m1", "category": "BEHAVIOR", "status": "OPEN"})
        self.assertEqual(self.query("SELECT status FROM reports WHERE report_id='p1'")[0]["status"], "RESUELTO")

        for view in ("resumen", "viajes", "usuarios", "matches", "reportes", "actividad"):
            status, _, html = request(self.BASE, opener, f"/admin/index.php?v={view}")
            self.assertEqual(status, 200, view)
            self.assertNotIn("Warning", html, view)
            self.assertNotIn("Deprecated", html, view)

        for internal in ("/admin/_eventos.php", "/admin/_ui.php"):
            status, _, _ = request(self.BASE, opener, internal)
            self.assertEqual(status, 404, internal)

        # Los viajes recurrentes muestran su siguiente salida, no la original.
        self.send("ride.created", {"id": "rec1", "driver_id": "u1", "origin_name": "Recurrente", "destination_name": "Diario",
                                   "departure_time": "2020-01-06T14:00:00+00:00", "available_seats": 2,
                                   "recurring": "DAILY", "is_active": True})
        _, _, html = request(self.BASE, opener, "/admin/index.php?v=viajes&f=ACTIVO")
        self.assertIn("Recurrente", html)
        self.assertNotIn("06/01", html)
        # La hoja de estilos lleva versión para que el navegador no use una copia vieja.
        self.assertRegex(html, r'estilo\.css\?v=\d+')

    def test_8_login_without_csrf_is_rejected(self):
        data = urllib.parse.urlencode({"user": "admin", "password": PASSWORD}).encode()
        status, _, html = request(self.BASE, urllib.request.build_opener(_NoRedirect()), "/admin/login.php", data)
        self.assertEqual(status, 200)
        self.assertIn("expiró", html)


class HtaccessTests(unittest.TestCase):
    """Apache + .htaccess, con el repo como public_html (como lo clona Hostinger)."""

    PORT = 18766
    BASE = f"http://127.0.0.1:{PORT}"
    HTTPS = {"X-Forwarded-Proto": "https"}

    @classmethod
    def setUpClass(cls):
        cls.tmp = tempfile.TemporaryDirectory()
        tmp = Path(cls.tmp.name)
        tmp.chmod(0o777)
        # La configuración va FUERA de la carpeta pública, como en Hostinger.
        (tmp / "curides-panel-config.php").write_text(config_php("sqlite:/data/panel.sqlite", "null", "null"))
        (tmp / "data").mkdir()
        (tmp / "data").chmod(0o777)
        # Copia del repo (con .git) como public_html, más un archivo de validación SSL.
        site = tmp / "public_html"
        shutil.copytree(REPO, site, symlinks=True)
        (site / ".well-known" / "acme-challenge").mkdir(parents=True)
        (site / ".well-known" / "acme-challenge" / "token").write_text("ok-ssl")
        cls.container = subprocess.check_output(
            [
                "docker", "run", "-d", "--rm",
                "-p", f"127.0.0.1:{cls.PORT}:80",
                "-v", f"{site}:/var/www/html:ro",
                "-v", f"{tmp / 'curides-panel-config.php'}:/var/www/curides-panel-config.php:ro",
                "-v", f"{tmp / 'data'}:/data",
                f"php:{PHP_VERSION}-apache",
                "sh", "-c", "a2enmod rewrite >/dev/null && apache2-foreground",
            ],
            text=True,
        ).strip()
        wait_until_up(cls.BASE + "/")

    @classmethod
    def tearDownClass(cls):
        subprocess.run(["docker", "rm", "-f", cls.container], capture_output=True)
        cls.tmp.cleanup()

    def get(self, path, headers=None):
        return request(self.BASE, urllib.request.build_opener(_NoRedirect()), path, headers=headers or self.HTTPS)

    def test_internal_files_are_not_served(self):
        for path in [
            "/.git/config", "/.git/HEAD", "/.gitignore", "/.htaccess",
            "/app/config.example.php", "/app/bootstrap.php", "/app/",
            "/tests/test_integracion.py", "/tests/Dockerfile", "/README.md",
        ]:
            status, _, body = self.get(path)
            # 404 por nuestras reglas o 403 por las de Apache: en ambos casos no se sirve.
            self.assertIn(status, (403, 404), path)
            self.assertNotIn("<?php", body, path)

    def test_ssl_validation_path_is_allowed(self):
        status, _, body = self.get("/.well-known/acme-challenge/token")
        self.assertEqual((status, body), (200, "ok-ssl"))

    def test_public_pages_work_with_config_outside_public_folder(self):
        status, _, html = self.get("/")
        self.assertEqual(status, 200)
        self.assertIn("CURides", html)
        status, headers, _ = self.get("/admin/index.php")
        self.assertEqual((status, headers.get("Location")), (302, "login.php"))
        body = build_payload("ride.created", {"id": "apache-1", "origin_name": "CUCEI"})
        status, _, _ = request(
            self.BASE, urllib.request.build_opener(), "/webhook.php", body,
            {**self.HTTPS, "Content-Type": "application/json", "X-CURides-Signature": sign(body)},
        )
        self.assertEqual(status, 201)

    def test_plain_http_redirects_to_https(self):
        status, headers, _ = self.get("/admin/login.php", headers={"Host": "panel.ejemplo.com"})
        self.assertEqual(status, 301)
        self.assertEqual(headers.get("Location"), "https://panel.ejemplo.com/admin/login.php")

    def test_directory_listing_is_disabled(self):
        status, _, _ = self.get("/apk/")
        self.assertIn(status, (403, 404))


if __name__ == "__main__":
    unittest.main(verbosity=2)
