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
            ("ride.created", {"id": "r1", "driver_id": "u1", "origin_name": "CUCEI", "destination_name": "Tonalá Centro",
                              "departure_time": "2026-12-03T14:00:00+00:00", "available_seats": 1, "recurring": "NONE"}),
            ("request.created", {"request_id": "q1", "ride_id": "r1", "status": "PENDING"}),
            ("match.created", {"match_id": "m1", "request_id": "q1", "ride_id": "r1", "available_seats": 0}),
            ("report.created", {"report_id": "p1", "match_id": "m1", "category": "CONDUCTA", "description": "Llegó tarde <b>"}),
            ("match.completed", {"match_id": "m1"}),
            ("review.created", {"review_id": "v1", "match_id": "m1", "score": 4}),
        ]:
            status, _ = self.send(event, data)
            self.assertEqual(status, 201, event)

        ride = self.query("SELECT * FROM rides WHERE ride_id='r1'")[0]
        self.assertEqual((ride["status"], ride["requests"], ride["matches"], ride["available_seats"]), ("LLENO", 1, 1, 0))
        self.assertEqual(self.query("SELECT status FROM matches WHERE match_id='m1'")[0]["status"], "COMPLETADO")
        self.assertEqual(self.query("SELECT full_name FROM users WHERE user_id='u1'")[0]["full_name"], "Ana López")
        self.assertEqual(self.query("SELECT category FROM reports")[0]["category"], "CONDUCTA")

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
        self.assertIn("CUCEI", html)
        self.assertIn("Llegó tarde &lt;b&gt;", html)
        self.assertNotIn("Llegó tarde <b>", html)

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
