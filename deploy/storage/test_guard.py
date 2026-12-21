import os
import sys
from pathlib import Path
from tempfile import TemporaryDirectory
import unittest
from unittest.mock import patch

sys.path.insert(0, str(Path(__file__).resolve().parent))
import guard


class GuardTest(unittest.TestCase):
    def setUp(self):
        tmp = TemporaryDirectory()
        self.addCleanup(tmp.cleanup)
        self.root = Path(tmp.name).resolve()
        self.p = self.root / "-var-www-html-histopathology-ai-management-storage-app-v2-diagnose-22"
        self.p.mkdir()
        self.src = self.p / "log.jsonl"
        self.src.write_bytes(b"test")
        os.utime(self.src, (10,10))

    def test_only_old_regular_transcripts(self):
        self.assertIsNone(guard.inventory(self.p, 9))
        self.assertEqual(guard.inventory(self.p, 11)[1:], (1,4))
        (self.p / "source.svs").touch()
        self.assertIsNone(guard.inventory(self.p, 11))
        self.assertIsNone(guard.inventory(self.root, 11))

    def test_changed_transcript_is_preserved(self):
        key = "claude/projects/" + self.p.name
        fp, count, size = guard.inventory(self.p, 11)
        record = {key: dict(fingerprint=fp, files=count, bytes=size, md5="x",
                            archive_size=1, remote="current/" + key + ".tar.zst")}
        self.assertIsNotNone(guard.eligible(self.p, record, 11))
        self.src.write_bytes(b"another")
        self.assertIsNone(guard.eligible(self.p, record, 11))
        self.assertIsNone(guard.eligible(self.p, {}, 11))

    def test_bad_archive_never_compares(self):
        with patch.object(guard.subprocess, "run") as run:
            self.assertFalse(guard.verify_tar(self.src, self.p, dict(archive_size=4, md5="wrong")))
            run.assert_not_called()

    def test_rollbacks(self):
        for i in range(4):
            p = self.root / (".next-before-release-" + str(i))
            (p / "server").mkdir(parents=True)
            (p / "BUILD_ID").write_text(str(i))
            os.utime(p / "BUILD_ID", (10+i,10+i))
        live = self.root / "frontend/.next"
        live.mkdir(parents=True)
        (live / "BUILD_ID").write_text("current")
        (self.root / ".next-before-unrelated").mkdir()
        with patch.object(guard, "PORTAL", self.root), patch.object(guard, "busy", return_value=False), patch.object(guard, "retire") as retire:
            guard.builds(False)
            retire.assert_not_called()
            guard.builds(True)
            self.assertEqual({a.args[0].name for a in retire.call_args_list},
                             {".next-before-release-0",".next-before-release-1"})
            self.assertTrue(live.is_dir())


if __name__ == "__main__":
    unittest.main()
