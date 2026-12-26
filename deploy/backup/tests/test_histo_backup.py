"""Unit tests for histo_backup.py and restore_test.py (no rclone, MySQL or root needed).

Run from anywhere:  python -m unittest discover -s deploy/backup/tests -v
The end-to-end test with a real rclone crypt remote and a real database is
e2e.py, run in a throwaway container (see its docstring).
"""

import json
import os
import sys
import tempfile
import types
import unittest
from unittest import mock

HERE = os.path.dirname(os.path.abspath(__file__))
sys.path.insert(0, os.path.dirname(HERE))
if "fcntl" not in sys.modules:  # Windows: the tools lock with fcntl, the tests never do
    sys.modules["fcntl"] = types.SimpleNamespace(flock=lambda *a: None, LOCK_EX=2, LOCK_NB=4)

import histo_backup as hb  # noqa: E402
import restore_test as rt  # noqa: E402


def write(path, text=""):
    os.makedirs(os.path.dirname(path), exist_ok=True)
    with open(path, "w", newline="\n") as f:
        f.write(text)


GOOD_CRYPT = """[histo-crypt]
type = crypt
remote = gdrive:HISTO_SERVER_BACKUP_ENC
filename_encryption = standard
directory_name_encryption = true
password = obscured-one
password2 = obscured-two
"""


class SecretsTest(unittest.TestCase):
    def test_credentials_are_secret(self):
        for rel in [".env", "backend/.env", "frontend/.env.local", ".env.production", ".env.backup",
                    "root/.ssh/id_rsa", "home/u/.ssh/id_ed25519", "etc/ssh/ssh_host_ed25519_key",
                    "etc/letsencrypt/live/x/privkey.pem", "etc/letsencrypt/archive/x/privkey3.pem",
                    "etc/letsencrypt/keys", "etc/letsencrypt/keys/0000_key-certbot.pem",
                    "etc/letsencrypt/accounts", "storage/oauth-private.key", "app/rclone.conf",
                    ".claude/.credentials.json", ".claude.json", ".claude.json.backup.1",
                    ".bash_history", "Desktop/.mysql_history", "root/.config/rclone", "etc/mysql/debian.cnf",
                    "etc/histo-backup", "x/server.p12"]:
            self.assertTrue(hb.is_secret(rel), rel)

    def test_ordinary_files_are_not_secret(self):
        for rel in [".env.example", "backend/.env.example", "root/.ssh/id_ed25519.pub",
                    "root/.ssh/authorized_keys", "root/.ssh/known_hosts", "etc/letsencrypt/live/x/fullchain.pem",
                    "etc/letsencrypt/live/x/cert.pem", "etc/nginx/nginx.conf", "app/Services/Key.php",
                    "keys/readme.md", ".claude/settings.json", "storage/app/samples/slide.svs"]:
            self.assertFalse(hb.is_secret(rel), rel)

    def test_scan_withholds_credentials_and_leaves_them_out_of_the_fingerprint(self):
        with tempfile.TemporaryDirectory() as d:
            write(os.path.join(d, "app", "a.php"), "<?php")
            write(os.path.join(d, ".env"), "APP_KEY=x")
            write(os.path.join(d, "storage", "oauth-private.key"), "k")
            write(os.path.join(d, "storage", "app", "rclone.conf"), "[gdrive]")
            withheld = []
            entries, fp, nfiles, _ = hb.scan(d, ["app", ".env", "storage"], withheld=withheld)
            self.assertEqual(sorted(withheld), [".env", "storage/app/rclone.conf", "storage/oauth-private.key"])
            self.assertEqual(nfiles, 1)
            self.assertNotIn(".env", entries)
            write(os.path.join(d, ".env"), "APP_KEY=changed")
            self.assertEqual(hb.scan(d, ["app", ".env", "storage"])[1], fp)

    def test_restore_check_finds_a_credential_in_an_extracted_tree(self):
        with tempfile.TemporaryDirectory() as d:
            write(os.path.join(d, "x", "backend", ".env"), "secret")
            with mock.patch.object(rt, "run"):
                with self.assertRaisesRegex(rt.Failed, r"credentials found in the backup: backend/\.env"):
                    rt.check_archive("ignored.tar.zst", os.path.join(d, "x"), 1)


class PortalTest(unittest.TestCase):
    def test_portal_units(self):
        ids = {"7", "12"}
        self.assertEqual(hb.portal_reason("demo/storage", ids), "the portal's own files")
        self.assertEqual(hb.portal_reason("demo/private/uploads", ids), "the portal's own files")
        self.assertEqual(hb.portal_reason("demo/old-20261007-storage", ids), "the portal's own files")
        self.assertIsNone(hb.portal_reason("demo/old-20261007", ids))
        self.assertIsNone(hb.portal_reason("demo/code", ids))
        self.assertIsNotNone(hb.portal_reason("app/v2_diagnose/7", ids))
        self.assertIsNotNone(hb.portal_reason("app/v2_diagnose/12.attempt1", ids))
        self.assertIsNone(hb.portal_reason("app/v2_diagnose/71", ids))
        self.assertIsNone(hb.portal_reason("app/v2_diagnose/_files", ids))
        p = "claude/projects/-var-www-html-histopathology-ai-management-storage-app-v2-diagnose-"
        self.assertIsNotNone(hb.portal_reason(p + "7", ids))
        self.assertIsNotNone(hb.portal_reason(p + "12-typecheck-r2", ids))
        self.assertIsNone(hb.portal_reason(p + "120", ids))
        self.assertIsNone(hb.portal_reason("claude/projects/-root", ids))

    def test_unknown_origin_holds_every_run_back(self):
        self.assertIsNotNone(hb.portal_reason("app/v2_diagnose/5", None))
        self.assertIsNotNone(hb.portal_reason("claude/projects/-x-storage-app-v2-diagnose-5", None))
        self.assertIsNone(hb.portal_reason("app/code", None))


class CryptConfTest(unittest.TestCase):
    def setUp(self):
        self.d = tempfile.mkdtemp()
        self.path = os.path.join(self.d, "crypt.conf")

    def check(self, text):
        write(self.path, text)
        if os.name == "posix":
            os.chmod(self.path, 0o600)
        return hb.check_crypt_conf(self.path)

    def test_good_conf(self):
        self.assertEqual(self.check(GOOD_CRYPT)["remote"], "gdrive:HISTO_SERVER_BACKUP_ENC")

    def test_refusals(self):
        with self.assertRaisesRegex(RuntimeError, "missing"):
            hb.check_crypt_conf(os.path.join(self.d, "none.conf"))
        cases = {
            "not crypt": GOOD_CRYPT.replace("type = crypt", "type = drive"),
            "password2": GOOD_CRYPT.replace("password2 = obscured-two\n", ""),
            "old unencrypted folder": GOOD_CRYPT.replace("HISTO_SERVER_BACKUP_ENC", "HISTO_SERVER_BACKUP/enc"),
            "folder of gdrive": GOOD_CRYPT.replace("gdrive:HISTO_SERVER_BACKUP_ENC", "other:x"),
            "no \\[histo-crypt\\]": GOOD_CRYPT.replace("[histo-crypt]", "[other]"),
        }
        for why, text in cases.items():
            with self.subTest(why), self.assertRaisesRegex(RuntimeError, why):
                self.check(text)

    @unittest.skipUnless(os.name == "posix", "file modes")
    def test_readable_by_others_is_refused(self):
        write(self.path, GOOD_CRYPT)
        os.chmod(self.path, 0o644)
        with self.assertRaisesRegex(RuntimeError, "root only"):
            hb.check_crypt_conf(self.path)

    def test_run_config_joins_site_login_and_crypt(self):
        site = os.path.join(self.d, "site.conf")
        write(site, "[gdrive]\ntype = drive\ntoken = {\"a\":1}\n")
        write(self.path, GOOD_CRYPT)
        if os.name == "posix":
            os.chmod(self.path, 0o600)
        run_conf = os.path.join(self.d, "state", "rclone.conf")
        with mock.patch.multiple(hb, RCLONE_SRC_CONF=site, CRYPT_CONF=self.path,
                                 STATE_DIR=os.path.join(self.d, "state"), RCLONE_CONF=run_conf):
            self.assertEqual(hb.prepare_rclone_conf(), "gdrive:HISTO_SERVER_BACKUP_ENC")
            conf = hb.read_conf(run_conf)
            self.assertEqual(set(conf), {"gdrive", "histo-crypt"})
            os.unlink(self.path)
            with self.assertRaises(RuntimeError):
                hb.prepare_rclone_conf()
            self.assertFalse(os.path.exists(run_conf), "a stale run config must not survive a failed check")


class GrantsTest(unittest.TestCase):
    def test_password_clauses_are_stripped(self):
        for stmt in [
            "GRANT USAGE ON *.* TO `app`@`localhost` IDENTIFIED BY PASSWORD '*6BB4837EB74329105EE4568DDA7DC67ED2CA2AD9'",
            "CREATE USER `app`@`%` IDENTIFIED WITH 'caching_sha2_password' AS '$A$005$abc\\'def' REQUIRE NONE",
            "CREATE USER `app`@`%` IDENTIFIED WITH 'caching_sha2_password' AS 0x2441243030350A",
            "CREATE USER `app`@`%` IDENTIFIED BY 'plain'",
        ]:
            out = hb.AUTH_CLAUSE.sub("", stmt)
            self.assertNotIn("IDENTIFIED", out, stmt)
            self.assertFalse(rt.PASSWORD_IN_GRANTS.search(out.encode()), stmt)
        self.assertTrue(rt.PASSWORD_IN_GRANTS.search(b"GRANT USAGE ON *.* TO a IDENTIFIED BY PASSWORD '*x';"))

    def test_grants_dump_has_no_password(self):
        rows = {
            "SELECT": ["'app'@'localhost'"],
            "SHOW GRANTS": ["GRANT USAGE ON *.* TO `app`@`localhost` IDENTIFIED BY PASSWORD '*ABC'",
                            "GRANT ALL PRIVILEGES ON `histo`.* TO `app`@`localhost`"],
        }

        def fake_query(sql):
            return rows["SELECT"] if sql.startswith("SELECT") else rows["SHOW GRANTS"]

        captured = {}

        def fake_run(cmd, input=None, capture_output=None):
            captured["text"] = input.decode()
            return types.SimpleNamespace(returncode=0, stderr=b"")

        with mock.patch.object(hb, "mysql_query", fake_query), mock.patch.object(hb.subprocess, "run", fake_run):
            hb.dump_users("out.sql.zst", with_passwords=False)
        self.assertIn("GRANT ALL PRIVILEGES ON `histo`.* TO `app`@`localhost`;", captured["text"])
        self.assertNotIn("PASSWORD '*ABC'", captured["text"])


class StateTest(unittest.TestCase):
    def test_state_of_the_plain_backup_is_set_aside(self):
        with tempfile.TemporaryDirectory() as d:
            sf = os.path.join(d, "state.json")
            write(sf, json.dumps({"archives": {"app/code": {"md5": "x"}}, "snapshots": {}, "files": {}}))
            with mock.patch.object(hb, "STATE_FILE", sf):
                s = hb.load_state()
                self.assertEqual(s["archives"], {})
                self.assertEqual(s["remote"], "histo-crypt:HISTO_SERVER_BACKUP")
                self.assertTrue(os.path.exists(sf + ".previous"))
                hb.save_state(s)
                s["archives"]["x"] = 1
                hb.save_state(s)
                self.assertEqual(hb.load_state()["archives"], {"x": 1})


class OnlyThroughCryptTest(unittest.TestCase):
    """Every rclone command that writes goes to the crypt remote."""

    def test_archive_upload_targets(self):
        with tempfile.TemporaryDirectory() as d:
            base = os.path.join(d, "app")
            write(os.path.join(base, "a.txt"), "hello")
            write(os.path.join(base, ".env"), "APP_KEY=x")
            calls, streamed = [], []

            def fake_rclone(args, check=True, timeout=None):
                calls.append(args)
                out = "[]"
                if args[0] == "lsjson":
                    out = json.dumps([{"Path": "x", "Size": 5}])
                return types.SimpleNamespace(returncode=0, stdout=out, stderr="")

            def fake_stream(b, entries, tag, remote_path):
                streamed.append((remote_path, list(entries)))
                return "md5", 5

            state = {"archives": {}, "snapshots": {}, "files": {}, "local": {}}
            stats = {"uploaded": [], "failed": [], "unchanged": 0, "bytes_uploaded": 0,
                     "local_only": [], "withheld": 0}
            archives = [dict(name="app/code", base=base),
                        dict(name="demo/storage", base=base, portal=True)]
            with mock.patch.multiple(hb, ARCHIVES=archives, rclone=fake_rclone, stream_to_drive=fake_stream,
                                     remote_md5=lambda p: "md5", portal_run_ids=lambda: set(),
                                     save_state=lambda s: None, STATE_FILE=os.path.join(d, "s.json")):
                hb.run_archives(state, {}, "2026-12-16", stats, False, [])
            self.assertEqual(stats["failed"], [])
            self.assertEqual(stats["uploaded"], ["app/code"])
            self.assertEqual(stats["local_only"], ["demo/storage"])
            self.assertEqual(stats["withheld"], 1)
            self.assertEqual(streamed[0][1], ["a.txt"])
            for args in calls:
                for a in args[1:]:
                    if ":" in a and not a.startswith("-"):
                        self.assertTrue(a.startswith("histo-crypt:"), args)

    def test_portal_lookup_failure_holds_runs_back(self):
        stats = {"uploaded": [], "failed": [], "unchanged": 0, "bytes_uploaded": 0,
                 "local_only": [], "withheld": 0}

        def broken():
            raise RuntimeError("mysql failed")

        units = [("app/v2_diagnose/1", "/x", ["1"], []), ("app/code", "/x", ["a"], [])]
        with mock.patch.multiple(hb, expand_units=lambda only: units, portal_run_ids=broken,
                                 scan=lambda *a, **k: ([], "fp", 0, 0)):
            hb.run_archives({"archives": {}}, {}, "2026-12-16", stats, True, [])
        self.assertEqual(stats["local_only"], ["app/v2_diagnose/1"])
        self.assertTrue(any("portal runs" in f for f in stats["failed"]))


class DumpRewriteTest(unittest.TestCase):
    def test_import_never_names_the_live_database(self):
        s = "restore_test_histo_training"
        self.assertEqual(rt.rewrite(b"CREATE DATABASE /*!32312 IF NOT EXISTS*/ `histo_training`;\n", s), b"")
        self.assertEqual(rt.rewrite(b"USE `histo_training`;\n", s), b"USE `restore_test_histo_training`;\n")
        ev = (b"/*!50106 CREATE*/ /*!50117 DEFINER=`root`@`localhost`*/ /*!50106 EVENT `purge` ON SCHEDULE "
              b"EVERY 1 DAY STARTS '2026-01-01 00:00:00' ON COMPLETION NOT PRESERVE ENABLE DO DELETE FROM t */ ;;\n")
        self.assertIn(b"NOT PRESERVE DISABLE DO DELETE", rt.rewrite(ev, s))
        ev2 = ev.replace(b"ENABLE DO", b"ENABLE COMMENT 'nightly' DO")
        self.assertIn(b"DISABLE COMMENT 'nightly' DO", rt.rewrite(ev2, s))
        line = b"INSERT INTO `t` VALUES (1,'ENABLE DO');\n"
        self.assertEqual(rt.rewrite(line, s), line)

    def test_scratch_names(self):
        self.assertEqual(rt.scratch_name("histopathology_demo"), "restore_test_histopathology_demo")
        self.assertTrue(rt.scratch_name("x" * 80).startswith(hb.SCRATCH_PREFIX))
        self.assertLessEqual(len(rt.scratch_name("x" * 80)), 64)


class SplitTest(unittest.TestCase):
    def test_reading_logs_are_one_archive_per_day(self):
        with tempfile.TemporaryDirectory() as base:
            for day in ["2026/12/19", "2026/12/20", "2027/01/01"]:
                write(os.path.join(base, *day.split("/"), "rollout.jsonl"), "{}")
            write(os.path.join(base, "2026", "index.txt"), "loose")
            dirs, loose = hb.split_dirs(base, sorted(os.listdir(base)), 3, [])
            self.assertEqual(dirs, ["2026/12/19", "2026/12/20", "2027/01/01"])
            self.assertEqual(loose, ["2026/index.txt"])
            # One level, as split=True always meant: every top folder its own archive.
            self.assertEqual(hb.split_dirs(base, sorted(os.listdir(base)), 1, []), (["2026", "2027"], []))

    def test_the_reading_logs_unit_is_listed(self):
        unit = [a for a in hb.ARCHIVES if a["name"] == "codex/sessions"]
        self.assertEqual(len(unit), 1)
        self.assertEqual(unit[0]["split"], 3)


if __name__ == "__main__":
    unittest.main()
