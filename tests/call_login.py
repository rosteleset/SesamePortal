"""HTTP login and settings integration with an isolated, TLS-verified ISDN fixture."""
import http.cookiejar
import os
import re
import socket
import sqlite3
import ssl
import subprocess
import tempfile
import threading
import time
import unittest
import urllib.error
import urllib.parse
import urllib.request
from concurrent.futures import ThreadPoolExecutor
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer
from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]
PASSWORD = "local-test-password"
PHONE = "+12025550123"
DEST = "+12025550199"


class Fixture(BaseHTTPRequestHandler):
    def do_GET(self):
        target = urllib.parse.urlsplit(self.path)
        params = dict(urllib.parse.parse_qsl(target.query))
        self.server.calls.append((target.path, params))
        code, reply = self.server.reply
        self.send_response(code)
        self.send_header("Content-Length", str(len(reply)))
        self.end_headers()
        self.wfile.write(reply)

    def log_message(self, *_):
        pass


class Browser:
    def __init__(self, base):
        self.base = base
        self.jar = http.cookiejar.CookieJar()
        self.client = urllib.request.build_opener(urllib.request.HTTPCookieProcessor(self.jar))

    def req(self, path, **form):
        data = urllib.parse.urlencode(form).encode() if form else None
        with self.client.open(self.base + path, data=data, timeout=10) as r:
            return r.read().decode()

    def login(self, name):
        return self.req("/login", login=name, password=PASSWORD, remember="1")


def field(html, name):
    return re.search(r'name="' + name + r'" value="([^"]+)"', html)[1]


class CallLogin(unittest.TestCase):
    def setUp(self):
        d = tempfile.TemporaryDirectory()
        self.addCleanup(d.cleanup)
        tmp = Path(d.name)
        cert, key = tmp / "cert.pem", tmp / "key.pem"
        subprocess.run(["openssl", "req", "-x509", "-nodes", "-newkey", "rsa:2048",
                        "-subj", "/CN=localhost", "-addext", "subjectAltName=IP:127.0.0.1",
                        "-days", "1", "-keyout", key, "-out", cert], check=True, stderr=subprocess.DEVNULL)
        self.isdn = ThreadingHTTPServer(("127.0.0.1", 0), Fixture)
        ctx = ssl.SSLContext(ssl.PROTOCOL_TLS_SERVER)
        ctx.load_cert_chain(cert, key)
        self.isdn.socket = ctx.wrap_socket(self.isdn.socket, server_side=True)
        self.isdn.reply, self.isdn.calls = (200, b""), []
        threading.Thread(target=self.isdn.serve_forever, daemon=True).start()
        self.addCleanup(self.isdn.server_close)
        self.addCleanup(self.isdn.shutdown)
        self.endpoint = "https://127.0.0.1:%s/isdn_api.php" % self.isdn.server_port
        env = dict(os.environ, SESAME_PORTAL_STATE_DIR=str(tmp), SESAME_PORTAL_DB_DSN="sqlite:" + str(tmp / "db"),
                   SESAME_PORTAL_CONFIG=str(tmp / "unused"), SESAME_PORTAL_SECRET="call-test",
                   SESAME_PORTAL_UPDATE_AUTO_CHECK="0")
        for name in ("admin", "member"):
            subprocess.run(["php", "bin/portal", "create-admin", name, PASSWORD],
                           cwd=ROOT, env=env, check=True, stdout=subprocess.DEVNULL)
        self.db = sqlite3.connect(tmp / "db")
        self.addCleanup(self.db.close)
        self.db.execute("UPDATE users SET role='user' WHERE login='member'")
        self.db.commit()
        self.uid = self.scalar("SELECT id FROM users WHERE login='member'")
        self.php_options = ["php", "-d", "curl.cainfo=" + str(cert), "-d", "openssl.cafile=" + str(cert),
                            "-d", "session.save_path=" + str(tmp)]
        self.env = env
        self.base = self.start_portal()
        self.admin, self.member = Browser(self.base), Browser(self.base)
        self.admin.login("admin")

    def start_portal(self):
        with socket.socket() as sock:
            sock.bind(("127.0.0.1", 0))
            port = sock.getsockname()[1]
        php = subprocess.Popen(self.php_options + ["-S", f"127.0.0.1:{port}", "-t", "public"], cwd=ROOT, env=self.env,
                               stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
        self.addCleanup(php.wait)
        self.addCleanup(php.terminate)
        base = f"http://127.0.0.1:{port}"
        for _ in range(100):
            try:
                Browser(base).req("/login")
                return base
            except urllib.error.URLError:
                time.sleep(0.05)
        self.fail("Local portal did not start")

    def scalar(self, query):
        return self.db.execute(query).fetchone()[0]

    def settings(self, **args):
        path = "/admin/settings"
        return self.admin.req(path, csrf=field(self.admin.req(path), "csrf"), action="save_call_settings",
                              **dict(dict(isdn_endpoint=self.endpoint, isdn_token="fixture-token", isdn_number=DEST), **args))

    def protect(self, name, uid, phone):
        path = "/admin/users"
        return self.admin.req(path, csrf=field(self.admin.req(path), "csrf"), action="save", login=name, id=uid,
                              call_policy="1", call_required="on", call_phone=phone)

    def confirm(self, page):
        return self.member.req("/login", action="call_check", csrf=field(page, "csrf"), attempt=field(page, "attempt"))

    def test_password_then_call(self):
        self.assertNotIn('name="call_required"', self.admin.req("/admin/users"))
        self.member.login("member")
        count = "SELECT COUNT(*) FROM portal_sessions WHERE user_id=" + str(self.uid)
        saved = "SELECT COUNT(*) FROM remembered_logins WHERE user_id=" + str(self.uid)
        self.assertEqual((self.scalar(count), self.scalar(saved)), (1, 1))
        self.assertNotIn("fixture-token", self.settings(isdn_enabled="on"))
        self.assertEqual(self.scalar("SELECT setting_value FROM portal_settings WHERE setting_key='isdn_token'"), "fixture-token")
        self.protect("member", self.uid, PHONE)
        self.assertEqual((self.scalar(count), self.scalar(saved)), (0, 0))
        self.assertIn('name="password"', self.member.req("/"))
        self.settings()  # Cannot silently downgrade enrolled users to password only.
        self.assertEqual(self.scalar("SELECT setting_value FROM portal_settings WHERE setting_key='isdn_enabled'"), "1")
        self.assertNotIn('name="attempt"', self.member.req("/login", login="member", password="incorrect"))
        page = self.member.login("member")
        self.assertIn(DEST, page)
        self.assertNotIn(PHONE, page)
        self.assertNotIn("fixture-token", page)
        self.assertFalse(any(c.name == "sesame_portal_remember" for c in self.member.jar))
        self.assertEqual(self.isdn.calls, [])
        self.isdn.reply = (503, b"1")
        self.assertIn('name="attempt"', self.confirm(page))
        self.assertEqual(self.scalar(count), 0)
        page = self.member.login("member")
        self.isdn.reply = (200, b"")
        self.assertIn('name="attempt"', self.confirm(page))
        self.assertEqual((self.scalar(count), self.scalar(saved)), (0, 0))
        page = self.member.login("member")
        self.isdn.reply = (200, b"1")
        calls = len(self.isdn.calls)
        self.assertNotIn('name="attempt"', self.confirm(page))
        self.assertEqual(self.isdn.calls[calls:], [("/isdn_api.php",
                         {"action": "checkIncoming", "secret": "fixture-token", "mobile": PHONE})])
        self.assertEqual((self.scalar(count), self.scalar(saved)), (1, 1))
        with self.assertRaises(urllib.error.HTTPError) as err:
            self.confirm(page)
        self.assertEqual(err.exception.code, 419)
        err.exception.close()
        self.assertEqual(self.scalar(count), 1)

    def test_russian_caller_id_uses_full_numbers(self):
        self.settings(isdn_enabled="on")
        self.protect("member", self.uid, "8 (999) 123-45-67")
        self.assertEqual(self.scalar("SELECT call_phone FROM users WHERE login='member'"), "+79991234567")
        page = self.member.login("member")
        self.isdn.reply = (200, b"0")
        self.assertIn('name="attempt"', self.confirm(page))
        self.assertEqual([params["mobile"] for _, params in self.isdn.calls],
                         ["+79991234567", "79991234567", "89991234567"])

    def test_changed_credentials_and_cancel(self):
        self.settings(isdn_enabled="on")
        self.protect("member", self.uid, PHONE)
        page = self.member.login("member")
        with self.assertRaises(urllib.error.HTTPError) as err:
            self.member.req("/login", action="call_check", attempt=field(page, "attempt"))
        self.assertEqual(err.exception.code, 419)
        err.exception.close()
        self.protect("member", self.uid, "+12025550130")
        self.assertIn('name="password"', self.confirm(page))
        page = self.member.login("member")
        self.member.req("/login", csrf=field(page, "csrf"), action="call_cancel")
        self.assertIn('name="password"', self.confirm(page))
        page = self.member.login("member")
        self.settings(isdn_enabled="on", isdn_token="", isdn_number="+12025550180")
        self.assertIn('name="password"', self.confirm(page))
        self.assertEqual(self.isdn.calls, [])

    def test_enrollment_disable_race(self):
        self.settings(isdn_enabled="on")
        # Two independent admin sessions, so PHP's session lock does not serialize them.
        admin2 = Browser(self.start_portal())
        admin2.login("admin")
        user_csrf = field(self.admin.req("/admin/users"), "csrf")
        settings_csrf = field(admin2.req("/admin/settings"), "csrf")
        start = threading.Barrier(2)
        def enroll():
            start.wait()
            return self.admin.req("/admin/users", csrf=user_csrf, action="save", login="member",
                                  id=self.uid, call_policy="1", call_required="on", call_phone=PHONE)
        def disable():
            start.wait()
            return admin2.req("/admin/settings", csrf=settings_csrf, action="save_call_settings",
                              isdn_endpoint=self.endpoint, isdn_number=DEST, isdn_token="")
        with ThreadPoolExecutor(2) as pool:
            tasks = [pool.submit(f) for f in (enroll, disable)]
            for task in tasks:
                task.result(timeout=15)
        enabled = self.scalar("SELECT setting_value FROM portal_settings WHERE setting_key='isdn_enabled'")
        phone = self.scalar("SELECT call_phone FROM users WHERE login='member'")
        self.assertIn((enabled, phone), [("1", PHONE), ("0", None)])


if __name__ == "__main__":
    unittest.main()
