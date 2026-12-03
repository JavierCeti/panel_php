"""Prueba de punta a punta del sitio PHP con el emisor real del backend.

Levanta PHP 8.3 en Docker con SQLite y envía eventos con core.webhooks.
Ejecutar desde la raíz del repositorio:

    DATABASE_URL=sqlite+aiosqlite:// SECRET_KEY=x ADMIN_PASSWORD=x \\
      uv run --project backend python admin-php/tests/test_integracion.py

Variables opcionales:
    PANEL_DB=mysql      usa MariaDB (como Hostinger) en lugar de SQLite
    PHP_VERSION=7.4     versión de PHP a probar (por defecto 8.3)
"""

import asyncio
import http.cookiejar
import json
import os
import re
import sqlite3
import subprocess
import sys
import tempfile
import time
import unittest
import urllib.error
import urllib.parse
import urllib.request
from pathlib import Path

ROOT = Path(__file__).resolve().parents[2]
sys.path.insert(0, str(ROOT / "backend"))

from core import webhooks  # noqa: E402

SECRET = "secreto-integracion"
PASSWORD = "clave-de-prueba"
PORT = 18765
USE_MYSQL = os.environ.get("PANEL_DB") == "mysql"
PHP_VERSION = os.environ.get("PHP_VERSION", "8.3")
NET = "curides-panel-test"
MYSQL = "curides-panel-mariadb"
MYSQL_PW = "clave-mysql-prueba"
BASE = f"http://127.0.0.1:{PORT}"


class _NoRedirect(urllib.request.HTTPRedirectHandler):
    def redirect_request(self, *args, **kwargs):
        return None


def request(opener, path, data=None, headers=None):
    req = urllib.request.Request(BASE + path, data=data, headers=headers or {})
    try:
        with opener.open(req, timeout=10) as resp:
            return resp.status, dict(resp.headers), resp.read().decode()
    except urllib.error.HTTPError as err:
        return err.code, dict(err.headers), err.read().decode()


class AdminPhpTests(unittest.TestCase):
    @classmethod
    def setUpClass(cls):
        cls.tmp = tempfile.TemporaryDirectory()
        cfg = Path(cls.tmp.name)
        cfg.chmod(0o777)
        if USE_MYSQL:
            dsn = f"mysql:host={MYSQL};dbname=curides;charset=utf8mb4"
            user, pw = "'curides'", f"'{MYSQL_PW}'"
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
                    ["docker", "exec", MYSQL, "mariadb", "-ucurides",
                     f"-p{MYSQL_PW}", "-e", "SELECT 1", "curides"],
                    capture_output=True,
                )
                if ready.returncode == 0:
                    break
                time.sleep(1)
            image = f"curides-php-mysql:{PHP_VERSION}"
            subprocess.check_call(
                ["docker", "build", "-q", "-t", image, "--build-arg", f"PHP_VERSION={PHP_VERSION}",
                 str(ROOT / "admin-php" / "tests")],
                stdout=subprocess.DEVNULL,
            )
            network = ["--network", NET]
        else:
            dsn, user, pw = "sqlite:/cfg/panel.sqlite", "null", "null"
            image, network = f"php:{PHP_VERSION}-cli", []
        (cfg / "config.php").write_text(
            f"""<?php return [
  'db' => ['dsn' => '{dsn}', 'user' => {user}, 'password' => {pw}],
  'webhook_secret' => '{SECRET}',
  'admin_user' => 'admin',
  'admin_password_hash' => password_hash('{PASSWORD}', PASSWORD_DEFAULT),
  'apk' => ['file' => 'no-existe.apk', 'version' => '9.9.9', 'sha256' => ''],
  'timezone' => 'America/Mexico_City',
];"""
        )
        cls.db_path = cfg / "panel.sqlite"
        cls.container = subprocess.check_output(
            [
                "docker", "run", "-d", "--rm", *network,
                "-p", f"127.0.0.1:{PORT}:8000",
                "-v", f"{ROOT / 'admin-php'}:/srv:ro",
                "-v", f"{cfg}:/cfg",
                "-e", "CURIDES_CONFIG=/cfg/config.php",
                image,
                "php", "-S", "0.0.0.0:8000", "-t", "/srv/public_html",
            ],
            text=True,
        ).strip()
        for _ in range(50):
            try:
                urllib.request.urlopen(BASE + "/", timeout=1)
                break
            except Exception:
                time.sleep(0.2)
        cls.url = BASE + "/webhook.php"

    @classmethod
    def tearDownClass(cls):
        subprocess.run(["docker", "rm", "-f", cls.container], capture_output=True)
        if USE_MYSQL:
            subprocess.run(["docker", "rm", "-f", MYSQL], capture_output=True)
            subprocess.run(["docker", "network", "rm", NET], capture_output=True)
        cls.tmp.cleanup()

    def send(self, event, data, now=None, delivery_id=None):
        body = webhooks.build_payload(event, data, delivery_id, now=now)
        webhooks.RETRY_DELAYS = (0,)
        return asyncio.run(webhooks.deliver(self.url, SECRET, event, body)), body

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
                return []  # la base aún no se creó: nada se guardó
            raise
        finally:
            con.close()

    # ── Webhook ─────────────────────────────────────────────

    def test_1_rejects_get_and_bad_signature(self):
        opener = urllib.request.build_opener()
        status, _, _ = request(opener, "/webhook.php")
        self.assertEqual(status, 405)
        body = webhooks.build_payload("ride.created", {"id": "x"})
        status, _, text = request(
            opener,
            "/webhook.php",
            body,
            {"X-CURides-Signature": "sha256=" + "0" * 64, "Content-Type": "application/json"},
        )
        self.assertEqual(status, 401)
        self.assertIn("firma", text)

    def test_2_rejects_old_events(self):
        ok, _ = self.send("ride.created", {"id": "viejo"}, now=time.time() - 3600)
        self.assertFalse(ok)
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
            ok, _ = self.send(event, data)
            self.assertTrue(ok, event)

        ride = self.query("SELECT * FROM rides WHERE ride_id='r1'")[0]
        self.assertEqual((ride["status"], ride["requests"], ride["matches"], ride["available_seats"]), ("LLENO", 1, 1, 0))
        self.assertEqual(self.query("SELECT status FROM matches WHERE match_id='m1'")[0]["status"], "COMPLETADO")
        self.assertEqual(self.query("SELECT full_name FROM users WHERE user_id='u1'")[0]["full_name"], "Ana López")
        self.assertEqual(self.query("SELECT category FROM reports")[0]["category"], "CONDUCTA")

    def test_4_duplicate_delivery_is_stored_once(self):
        ok1, body = self.send("ride.created", {"id": "r2", "origin_name": "CUCS"}, delivery_id="dup-1")
        ok2 = asyncio.run(webhooks.deliver(self.url, SECRET, "ride.created", body))
        self.assertTrue(ok1 and ok2)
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
        status, _, html = request(urllib.request.build_opener(), "/")
        self.assertEqual(status, 200)
        self.assertIn("La descarga estará disponible pronto", html)

    def test_7_admin_requires_login_and_shows_data(self):
        jar = http.cookiejar.CookieJar()
        opener = urllib.request.build_opener(urllib.request.HTTPCookieProcessor(jar), _NoRedirect())

        status, headers, _ = request(opener, "/admin/index.php")
        self.assertEqual((status, headers.get("Location")), (302, "login.php"))

        status, _, html = request(opener, "/admin/login.php")
        csrf = re.search(r'name="csrf" value="([0-9a-f]+)"', html).group(1)

        bad = urllib.parse.urlencode({"csrf": csrf, "user": "admin", "password": "mal"}).encode()
        status, _, html = request(opener, "/admin/login.php", bad)
        self.assertIn("incorrectos", html)

        status, _, html = request(opener, "/admin/login.php")
        csrf = re.search(r'name="csrf" value="([0-9a-f]+)"', html).group(1)
        good = urllib.parse.urlencode({"csrf": csrf, "user": "admin", "password": PASSWORD}).encode()
        status, headers, _ = request(opener, "/admin/login.php", good)
        self.assertEqual((status, headers.get("Location")), (302, "index.php"))

        status, _, html = request(opener, "/admin/index.php")
        self.assertEqual(status, 200)
        self.assertIn("Viajes activos", html)
        self.assertIn("CUCEI", html)
        self.assertIn("Llegó tarde &lt;b&gt;", html)  # escapado, sin HTML inyectado
        self.assertNotIn("Llegó tarde <b>", html)

    def test_8_login_without_csrf_is_rejected(self):
        opener = urllib.request.build_opener(_NoRedirect())
        data = urllib.parse.urlencode({"user": "admin", "password": PASSWORD}).encode()
        status, _, html = request(opener, "/admin/login.php", data)
        self.assertEqual(status, 200)
        self.assertIn("expiró", html)


if __name__ == "__main__":
    unittest.main(verbosity=2)
