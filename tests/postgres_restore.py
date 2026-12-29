"""Run as a non-root user with the PostgreSQL server tools and PHP pdo_pgsql."""
import os
import subprocess
import tempfile
import unittest
from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]
TABLES = ("users", "portal_groups", "dvr_servers", "cameras", "video_walls", "audit_logs")


class PostgresRestore(unittest.TestCase):
    def setUp(self):
        # A short, private socket path also works on systems with a long TMPDIR.
        tmp = tempfile.TemporaryDirectory(prefix="portal-pg-", dir="/tmp")
        self.addCleanup(tmp.cleanup)
        self.root = Path(tmp.name)
        bindir = subprocess.check_output(["pg_config", "--bindir"], text=True).strip()
        if not (Path(bindir) / "postgres").is_file():
            self.fail("Put the PostgreSQL server's bin directory first in PATH")
        # Never inherit a developer's database, service file or Portal configuration.
        self.env = {
            "PATH": bindir + os.pathsep + os.environ["PATH"], "LC_ALL": "C", "HOME": tmp.name,
            "PGHOST": tmp.name, "PGUSER": "portaltest", "PGDATA": str(self.root / "data"),
            "SESAME_PORTAL_STATE_DIR": tmp.name, "SESAME_PORTAL_DB_USER": "portaltest",
            "SESAME_PORTAL_UPDATE_AUTO_CHECK": "0",
        }
        self.cmd("initdb", "-U", "portaltest", "--auth-local=trust", "--auth-host=reject",
                 "--encoding=UTF8", "-L", self.cmd("pg_config", "--sharedir"))
        self.cmd("pg_ctl", "-l", self.root / "postgres.log", "-o",
                 f"-k {tmp.name} -c listen_addresses='' -c unix_socket_permissions=0700", "-w", "start")
        self.addCleanup(self.cmd, "pg_ctl", "-m", "fast", "-w", "stop")

    def cmd(self, *args):
        return subprocess.check_output(args, cwd=ROOT, env=self.env, text=True, timeout=60).strip()

    def database(self, name):
        self.cmd("createdb", name)
        self.env["PGDATABASE"] = name
        self.env["SESAME_PORTAL_DB_DSN"] = f"pgsql:host={self.root};dbname={name}"

    def sql(self, query):
        return self.cmd("psql", "-XAt", "-v", "ON_ERROR_STOP=1", "-c", query)

    def write_rows(self, label):
        self.cmd("php", "bin/portal", "create-admin", label, "test-password")
        self.cmd("php", "-r", r'require "app/Portal.php"; \SesamePortal\Audit::log("test.restore");')
        self.sql(f"""
            INSERT INTO portal_groups(name, description, created_at) VALUES ('{label}', '', now());
            INSERT INTO dvr_servers(name, base_url, created_at)
                VALUES ('{label}', 'https://dvr.example.org', now());
            INSERT INTO cameras(name, source_url, dvr_stream_name, created_at, updated_at)
                VALUES ('{label}', 'rtsp://camera.example.org/live', '{label}', now(), now());
            INSERT INTO video_walls(user_id, name, camera_ids, created_at, updated_at)
                SELECT id, '{label}', '[]', now(), now() FROM users WHERE login = '{label}';
        """)

    def test_next_insert_after_restore(self):
        self.database("source")
        self.cmd("php", "bin/portal", "backup", self.root / "empty.json")
        self.write_rows("original")
        # Explicit group IDs may be sparse. The next ID must follow the maximum, not the row count.
        self.sql("UPDATE portal_groups SET id = 41")
        self.cmd("php", "bin/portal", "backup", self.root / "populated.json")

        for snapshot in ("empty", "populated"):
            with self.subTest(snapshot=snapshot):
                self.database(snapshot)
                if snapshot == "empty":
                    # An empty restore must also reset the destination's existing sequences.
                    self.write_rows("replaced")
                self.cmd("php", "bin/portal", "restore", self.root / f"{snapshot}.json")
                self.write_rows("new")
                for table in TABLES:
                    expected = ["1"] if snapshot == "empty" else ["1", "2"]
                    if table == "portal_groups" and snapshot == "populated":
                        expected = ["41", "42"]
                    self.assertEqual(self.sql(f"SELECT id FROM {table} ORDER BY id").splitlines(),
                                     expected, table)


if __name__ == "__main__":
    unittest.main()
