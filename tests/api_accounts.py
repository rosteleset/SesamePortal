"""Portal account and audit regressions using PHP's local server and a disposable SQLite database."""
import http.cookiejar
import json
import os
import re
import socket
import sqlite3
import subprocess
import tempfile
import time
import unittest
import urllib.error
import urllib.parse
import urllib.request
from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]


class PortalAccounts(unittest.TestCase):
    def setUp(self):
        tmp = tempfile.TemporaryDirectory()
        self.addCleanup(tmp.cleanup)
        db = Path(tmp.name) / "db"
        self.env = {
            "PATH": os.environ["PATH"], "SESAME_PORTAL_STATE_DIR": tmp.name,
            "SESAME_PORTAL_DB_DSN": "sqlite:" + str(db), "SESAME_PORTAL_UPDATE_AUTO_CHECK": "0",
        }
        self.admin("browser", "пароль")
        self.db = sqlite3.connect(db)
        self.addCleanup(self.db.close)
        with socket.socket() as sock:
            sock.bind(("127.0.0.1", 0))
            addr = "127.0.0.1:%s" % sock.getsockname()[1]
        php = subprocess.Popen(["php", "-d", "session.save_path=" + tmp.name, "-S", addr, "-t", "public"],
                               cwd=ROOT, env=self.env, stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
        self.addCleanup(php.wait)
        self.addCleanup(php.terminate)
        self.base = "http://" + addr
        self.browser = urllib.request.build_opener(urllib.request.HTTPCookieProcessor(http.cookiejar.CookieJar()))
        for _ in range(100):
            try:
                self.page("/login", login="browser", password="пароль")
                break
            except urllib.error.URLError:
                time.sleep(0.05)
        self.assertEqual(self.api("GET", "/me")["user"]["login"], "browser")

    def admin(self, login, password, expected=0):
        result = subprocess.run(["php", "bin/portal", "create-admin", login, password], cwd=ROOT,
                                env=self.env, capture_output=True)
        self.assertEqual(result.returncode, expected)

    def page(self, path, **form):
        data = urllib.parse.urlencode(form).encode() if form else None
        with self.browser.open(self.base + path, data=data, timeout=5) as response:
            return response.read().decode()

    def api(self, method, path, body=None, *, token=None, cookie=True, status=200, content_type="application/json"):
        headers = {"Content-Type": content_type}
        if token:
            headers["Authorization"] = "Bearer " + token
        request = urllib.request.Request(self.base + "/api/portal/v1" + path, method=method, headers=headers,
                                         data=None if body is None else json.dumps(body).encode())
        client = self.browser if cookie else urllib.request.build_opener()
        try:
            response = client.open(request, timeout=5)
        except urllib.error.HTTPError as error:
            response = error
        with response:
            self.assertEqual(response.status, status, (method, path))
            return json.load(response)

    def test_camera_fields_and_search_follow_the_authenticated_role(self):
        self.api("POST", "/servers", {"name": "DVR", "baseUrl": "https://dvr.invalid"}, status=201)
        for group in ({"name": "Site"}, {"name": "Floor", "parentGroupId": 1},
                      {"name": "Private"}, {"name": "Empty"}):
            self.api("POST", "/groups", group, status=201)
        self.api("POST", "/users", {"login": "viewer", "password": "abcdef", "groupIds": [1, 4]}, status=201)
        token = self.api("POST", "/users/2/static-token")["token"]
        source = "rtsp://fixture-user:fixture-pass@192.0.2.77/private-path"
        message = "DVR response with fixture-diagnostic and " + source
        camera = {"displayName": "North Gate", "dvrStreamName": "entry01", "serverId": 1,
                  "sourceUrl": source, "skipSync": True, "groupIds": [2, 3], "latitude": 51, "longitude": 3}
        created = self.api("POST", "/cameras", camera, status=201)["camera"]
        self.assertEqual(created["sourceUrl"], source)
        self.db.execute("UPDATE cameras SET last_sync_message=?, last_sync_ok=0 WHERE id=1", (message,))
        self.db.commit()
        self.api("PUT", "/favorites/1")
        self.api("PUT", "/favorites/1", token=token, cookie=False)
        for path in ("/cameras", "/cameras?scope=accessible", "/favorites", "/groups/2/cameras"):
            item = self.api("GET", path)["cameras"][0]
            self.assertEqual((item["sourceUrl"], item["lastSyncMessage"]), (source, message))
        self.assertCountEqual(self.api("GET", "/cameras/1")["camera"]["groupIds"], [2, 3])
        self.assertEqual(self.api("GET", "/cameras?scope=accessible&q=192.0.2.77")["pagination"]["total"], 1)
        self.assertIn("North Gate", self.page("/?q=192.0.2.77"))

        def check_viewer(**auth):
            for path in ("/cameras", "/cameras?scope=accessible", "/cameras?groupId=1",
                         "/cameras?filter=favorites", "/favorites", "/cameras/1", "/cameras/entry01"):
                with self.subTest(path=path):
                    result = self.api("GET", path, **auth)
                    if "camera" in result:
                        item = result["camera"]
                        self.assertEqual(item["groupIds"], [2])
                    else:
                        item, = result["cameras"]
                    self.assertNotIn("sourceUrl", item)
                    self.assertNotIn("lastSyncMessage", item)
                    self.assertNotIn("fixture-", json.dumps(result))
                    self.assertEqual(item["dvrStreamName"], "entry01")
                    self.assertIs(item["lastSyncOk"], False)
                    self.assertTrue(item["archiveEnabled"])
            for path in ("/cameras", "/favorites"):
                for term in ("192.0.2.77", "fixture-user", "fixture-pass", "private-path", "fixture-diagnostic"):
                    result = self.api("GET", path + "?q=" + term, **auth)
                    self.assertEqual((result["pagination"]["total"], result["cameras"]), (0, []))
                for term in ("north", "ENTRY01"):
                    self.assertEqual(self.api("GET", path + "?q=" + term, **auth)["pagination"]["total"], 1)
            self.assertFalse(self.api("GET", "/cameras?groupIds=3,4", **auth)["cameras"])
            self.api("GET", "/groups/3/cameras", status=403, **auth)
            playback = self.api("GET", "/cameras/1/playback", **auth)
            self.assertIn("https://dvr.invalid/entry01/", playback["urls"]["hls"])
            self.assertNotIn("fixture-", json.dumps(playback))

        check_viewer(token=token, cookie=False)
        check_viewer(token=token)  # The viewer token takes precedence over the admin cookie.
        self.browser = urllib.request.build_opener(urllib.request.HTTPCookieProcessor(http.cookiejar.CookieJar()))
        self.page("/login", login="viewer", password="abcdef")
        check_viewer()
        for path in ("/", "/viewer/map"):
            page = self.page(path + "?lang=ru&q=ENTRY01")
            self.assertIn("North Gate", page)
            self.assertIn('placeholder="Название или поток"', page)
            self.assertNotIn("fixture-", page)
            self.assertNotIn("North Gate", self.page(path + "?q=192.0.2.77"))

    def test_device_setup_requires_current_admin_and_trusted_dvr(self):
        self.admin("installer", "abcdef")
        token = self.api("POST", "/users/2/static-token")["token"]
        for auth in ({}, {"token": token, "cookie": False}):
            self.assertEqual(set(self.api("GET", "/servers", **auth)), {"servers", "pagination"})
        # A server without a token must fail locally before any network request.
        self.api("POST", "/servers", {"name": "DVR", "baseUrl": "https://dvr.invalid"}, status=201)
        route = "/servers/1/devices/status"
        body = {"provider": "sesame", "mac": "02:00:00:00:00:02"}
        for auth in ({}, {"token": token, "cookie": False}, {"content_type": "application/json; charset=UTF-8"}):
            failure = self.api("POST", route, body, status=422, **auth)
            self.assertEqual(failure["error"]["code"], "no_credential")
        self.api("POST", route, body, cookie=False, status=401)
        self.api("POST", route.replace("/1/", "/1x/"), body, status=404)
        self.api("POST", "/servers/1/devices/stream", body, status=404)
        camera = {"device": body, "serverId": 1, "displayName": "Gate"}
        self.api("POST", "/cameras", camera, content_type="text/plain", status=415)
        for extra in ({"sourceUrl": "rtsp://localhost"}, {"skipSync": True}, {"serverSelection": "auto"},
                      {"device": []}, {"groupIds": [789]}, {"archiveEnabled": 0}, {"displayName": None}):
            self.api("POST", "/cameras", {**camera, **extra}, status=422)
        failure = self.api("POST", "/cameras", camera, status=422)
        self.assertEqual(failure["error"]["code"], "no_credential")
        self.assertEqual(self.api("GET", "/cameras")["cameras"], [])
        for mime in ("text/plain", "application/x-www-form-urlencoded", "multipart/form-data; boundary=fixture",
                     "text/plain; x=application/json", "application/json,text/plain", ""):
            self.api("POST", route, body, content_type=mime, status=415)
        for invalid in ([], "bad", {"mac": "a" * 16384}):
            self.api("POST", route, invalid, status=400)

    def test_audit_uses_authenticated_actor(self):
        self.admin("integration", "abcdef")
        token = self.api("POST", "/users/2/static-token")["token"]
        self.api("POST", "/groups", {"name": "Browser"}, status=201)
        # A token must identify the caller with or without a different admin's cookie.
        self.api("POST", "/groups", {"name": "Site", "id": 7}, token=token, cookie=False, status=201)
        self.api("POST", "/groups/7/children", {"name": "Floor"}, token=token, status=201)
        self.api("POST", "/users", {"login": "viewer", "password": "abcdef"}, token=token, status=201)
        for method in ("POST", "DELETE", "PUT"):
            self.api(method, "/groups/7/users", {"userIds": [3]}, token=token)
        self.api("POST", "/servers", {"name": "DVR", "baseUrl": "https://dvr.example.org"},
                 token=token, status=201)
        self.api("POST", "/cameras", {"displayName": "Gate", "serverId": 1, "dvrControlMode": "read_only",
                                      "dvrStreamName": "gate", "skipSync": True}, token=token, status=201)
        for path in ("/cameras/1", "/servers/1", "/users/3", "/groups/7"):
            self.api("DELETE", path, token=token)
        events = self.api("GET", "/audit?actor=2")["events"]
        self.assertCountEqual([e["action"] for e in events], [
            "group.save", "group.save", "user.save", "group.members.add", "group.members.remove",
            "group.members.replace", "server.save", "camera.save", "camera.delete", "server.delete",
            "user.delete", "group.delete",
        ])
        self.assertTrue(all(e["actorUserId"] == 2 and e["actorLogin"] == "integration" for e in events))
        self.assertEqual([e["details"] for e in self.api("GET", "/audit?actor=1")["events"]
                          if e["action"] == "group.save"], ["Browser"])

    def password_hash(self, login):
        row = self.db.execute("SELECT password_hash FROM users WHERE login=?", (login,)).fetchone()
        return row[0] if row else None

    def test_api_password_length(self):
        for short in ("abcde", "три", "1234🙂"):
            self.api("POST", "/users", {"login": "viewer", "password": short}, status=422)
        self.api("POST", "/users", {"login": "viewer", "password": "12345🙂"}, status=201)
        before = self.password_hash("viewer")
        self.api("PUT", "/users/2", {"password": "три"}, status=422)
        self.api("PATCH", "/users/2", {"password": ""})
        self.api("PUT", "/users/2", {"adminComment": "Viewer"})
        self.assertEqual(self.password_hash("viewer"), before)
        self.api("PATCH", "/users/2", {"password": "пароль"})
        self.assertNotEqual(self.password_hash("viewer"), before)

    def test_cli_and_form_password_length(self):
        self.admin("short", "три", 2)
        self.assertIsNone(self.password_hash("short"))
        before = self.password_hash("browser")
        self.admin("browser", "1234🙂", 2)
        self.assertEqual(self.password_hash("browser"), before)
        path = "/admin/users"
        csrf = re.search(r'name="csrf" value="([^"]+)"', self.page(path))[1]

        def save(uid, password):
            self.page(path, csrf=csrf, action="save", id=uid, login="viewer", password=password)

        save(0, "три")
        self.assertIsNone(self.password_hash("viewer"))
        save(0, "пароль")
        before = self.password_hash("viewer")
        self.assertIsNotNone(before)
        save(2, "1234🙂")
        save(2, "")
        self.assertEqual(self.password_hash("viewer"), before)
        save(2, "12345🙂")
        self.assertNotEqual(self.password_hash("viewer"), before)


if __name__ == "__main__":
    unittest.main()
