#!/usr/bin/env python3
"""restore_test — prove that the encrypted backup restores.

A backup nobody has restored is a hope. This restores the newest copies from
the crypt remote, using only what a rebuilt server would have (the Drive
login, the crypt remote, status/manifest.json on Drive), into a temporary
folder and scratch databases, and checks them:

  1. Every file downloads and decrypts. Crypt authenticates every block, so a
     changed or truncated file fails here. Its md5 and size must equal the
     ones recorded when it was uploaded (status/manifest.json).
  2. Every archive extracts with tar, holds about the number of files it was
     made from, and holds no credential (histo_backup.is_secret): proof that
     .env files, private keys and logins did not reach the cloud.
  3. Every database dump decompresses and imports into a scratch database
     (restore_test_<db>) on the local MySQL; its tables are counted, then the
     scratch database is dropped. CREATE DATABASE and USE lines are rewritten
     to the scratch name and events are created disabled, so the import can
     never write to the live database. The grants dump is only checked, never
     run (it would change live accounts), and must hold no password.
  4. The local-only dumps (the portal database, the MySQL accounts) are
     checked the same way from LOCAL_DIR.

Nothing outside the temporary folder and the restore_test_* databases is
written. Exit status 0 only when every check passed. The report goes to
/var/lib/histo-backup/restore-test.json and to status/restore-test.json on Drive.

Usage:
  restore_test.py                      every database, the system snapshot,
                                       app/code and 3 other archives at random
  restore_test.py --archives all       every archive (needs room for the largest)
  restore_test.py --archives models/ --archives app/code
  restore_test.py --sample 0           databases and system snapshot only
  restore_test.py --keep               keep the folder and scratch databases to look at
  restore_test.py --tmp /var/tmp       where to restore (default /var/tmp; not a tmpfs)
"""

import argparse
import datetime as dt
import fcntl
import json
import os
import random
import re
import shutil
import socket
import subprocess
import sys
import tempfile
import threading
import time

sys.path.insert(0, os.path.dirname(os.path.realpath(__file__)))
import histo_backup as hb  # noqa: E402  (same folder: /usr/local/lib/histo-backup)

REPORT = os.path.join(hb.STATE_DIR, "restore-test.json")
CREATE_TABLE = re.compile(rb"^CREATE TABLE `")
EVENT_ENABLE = re.compile(rb"\bENABLE(\s+(?:COMMENT\s+'(?:[^'\\]|\\.)*'\s+)?DO\b)")
PASSWORD_IN_GRANTS = re.compile(rb"IDENTIFIED\s+(?:(?:WITH\s+\S+\s+)?(?:BY|AS)\s|VIA\s)", re.I)


class Failed(Exception):
    pass


def log(msg):
    hb.log(msg)


def run(cmd, timeout=None, **kw):
    p = subprocess.run(cmd, capture_output=True, timeout=timeout, **kw)
    if p.returncode != 0:
        err = p.stderr.decode("utf-8", "replace") if isinstance(p.stderr, bytes) else p.stderr
        raise Failed(f"{cmd[0]} failed ({p.returncode}): {err.strip()[-500:]}")
    return p


# ── Fetching ─────────────────────────────────────────────────────────────────

def fetch(remote_path, dest):
    """Download one file through the crypt remote (decrypting and authenticating it)."""
    os.makedirs(os.path.dirname(dest), exist_ok=True)
    p = hb.rclone(["copyto", hb.remote(remote_path), dest], check=False, timeout=12 * 3600)
    if p.returncode != 0 or not os.path.isfile(dest):
        raise Failed(f"could not download and decrypt {remote_path}: {p.stderr.strip()[-400:]}")


def check_file(path, want_md5, want_size):
    size = os.path.getsize(path)
    if want_size is not None and size != want_size:
        raise Failed(f"size {size} differs from the recorded {want_size}")
    got = hb.file_md5(path)
    if want_md5 and got != want_md5:
        raise Failed(f"md5 {got} differs from the recorded {want_md5}")
    return got


# ── Archives ─────────────────────────────────────────────────────────────────

def check_archive(path, into, recorded_files):
    """Extract, count regular files, and look for credentials. Returns details."""
    os.makedirs(into, exist_ok=True)
    run(["tar", "--zstd", "-xf", path, "-C", into, "--no-same-owner"], timeout=12 * 3600)
    files, secrets = 0, []
    for root, dirs, names in os.walk(into):
        for n in dirs + names:
            full = os.path.join(root, n)
            rel = os.path.relpath(full, into).replace(os.sep, "/")
            if hb.is_secret(rel):
                secrets.append(rel)
            if n in names and os.path.isfile(full) and not os.path.islink(full):
                files += 1
    if secrets:
        raise Failed(f"credentials found in the backup: {', '.join(sorted(secrets)[:10])}")
    if recorded_files and files == 0:
        raise Failed(f"extracted no files, {recorded_files} were recorded")
    note = None
    if recorded_files is not None and files != recorded_files:
        # tar skips a file that vanished while it was read; a few is normal.
        note = f"{files} files extracted, {recorded_files} recorded"
    return {"files": files, "recorded_files": recorded_files, "note": note}


# ── Databases ────────────────────────────────────────────────────────────────

def scratch_name(label):
    name = hb.SCRATCH_PREFIX + re.sub(r"[^A-Za-z0-9_]", "_", label)
    return name[:64]


def rewrite(line, scratch):
    """One line of a dump, aimed at the scratch database."""
    if line.startswith(b"CREATE DATABASE "):
        return b""
    if line.startswith(b"USE `"):
        return b"USE `" + scratch.encode() + b"`;\n"
    if b"EVENT" in line:
        line = EVENT_ENABLE.sub(rb"DISABLE\1", line)
    return line


def import_dump(path, label, original):
    """Import a .sql.zst into restore_test_<label>; returns tables and rows."""
    scratch = scratch_name(label)
    if scratch == original or not scratch.startswith(hb.SCRATCH_PREFIX):
        raise Failed(f"refusing to import into {scratch}")
    hb.mysql_query(f"DROP DATABASE IF EXISTS `{scratch}`")
    hb.mysql_query(f"CREATE DATABASE `{scratch}` CHARACTER SET utf8mb4")
    unz = subprocess.Popen(["zstd", "-dc", path], stdout=subprocess.PIPE, stderr=subprocess.PIPE)
    sql = subprocess.Popen(["mysql", "--binary-mode", "--default-character-set=utf8mb4", scratch],
                           stdin=subprocess.PIPE, stdout=subprocess.DEVNULL, stderr=subprocess.PIPE)
    created, broken = 0, False
    errs = {}

    def drain(name, stream):
        errs[name] = stream.read()

    threads = [threading.Thread(target=drain, args=(n, s)) for n, s in (("zstd", unz.stderr), ("mysql", sql.stderr))]
    for t in threads:
        t.start()
    try:
        for line in iter(unz.stdout.readline, b""):
            if CREATE_TABLE.match(line):
                created += 1
            out = rewrite(line, scratch)
            if out:
                sql.stdin.write(out)
    except BrokenPipeError:
        broken = True
    finally:
        try:
            sql.stdin.close()
        except OSError:
            pass
    rc_unz, rc_sql = unz.wait(), sql.wait()
    for t in threads:
        t.join()
    if rc_unz != 0:
        raise Failed(f"zstd failed ({rc_unz}): {errs.get('zstd', b'').decode('utf-8', 'replace')[-300:]}")
    if rc_sql != 0 or broken:
        raise Failed(f"import failed ({rc_sql}): {errs.get('mysql', b'').decode('utf-8', 'replace')[-500:]}")
    tables = hb.mysql_query(f"SELECT table_name FROM information_schema.tables "
                            f"WHERE table_schema = '{scratch}' AND table_type = 'BASE TABLE'")
    if len(tables) != created:
        raise Failed(f"{created} tables in the dump, {len(tables)} in the scratch database")
    rows = 0
    for t in tables:
        rows += int(hb.mysql_query(f"SELECT COUNT(*) FROM `{scratch}`.`{t}`")[0])
    info = {"scratch": scratch, "tables": len(tables), "rows": rows}
    try:
        live = set(hb.mysql_query(f"SELECT table_name FROM information_schema.tables "
                                  f"WHERE table_schema = '{original}' AND table_type = 'BASE TABLE'"))
        if live:
            missing = sorted(live - set(tables))
            if missing:
                info["note"] = f"tables in the live database but not in the backup: {', '.join(missing[:10])}"
    except Exception:  # noqa: BLE001 — the comparison is information only
        pass
    return info


def check_grants(path, with_passwords):
    p = run(["zstd", "-dc", path], timeout=600)
    text = p.stdout
    if b"GRANT " not in text:
        raise Failed("no GRANT statement in the accounts dump")
    if not with_passwords and PASSWORD_IN_GRANTS.search(text):
        raise Failed("the grants dump that goes to the cloud contains a password")
    return {"statements": text.count(b";\n")}


# ── Main ─────────────────────────────────────────────────────────────────────

def main():
    ap = argparse.ArgumentParser(description="Restore the newest backup into a temporary folder and check it.")
    ap.add_argument("--archives", action="append", default=[],
                    help='archive unit prefix to restore, or "all" (default: app/code and --sample more)')
    ap.add_argument("--sample", type=int, default=3, help="archives picked at random besides app/code")
    ap.add_argument("--tmp", default="/var/tmp", help="where the temporary folder is made")
    ap.add_argument("--keep", action="store_true", help="keep the folder and the scratch databases")
    args = ap.parse_args()

    os.makedirs(hb.STATE_DIR, exist_ok=True)
    lock = open(os.path.join(hb.STATE_DIR, "lock"), "w")
    try:
        fcntl.flock(lock, fcntl.LOCK_EX | fcntl.LOCK_NB)
    except BlockingIOError:
        print("a backup run is in progress; try again when it has finished", file=sys.stderr)
        return 75

    os.makedirs(hb.LOG_DIR, exist_ok=True)
    started = hb.now()
    hb._log_fh = open(os.path.join(hb.LOG_DIR, f"restore-test-{started.date()}.log"), "a")
    log(f"=== restore test start on {socket.gethostname()} ===")
    work = tempfile.mkdtemp(prefix="histo-restore-test-", dir=args.tmp)
    os.chmod(work, 0o700)
    items, scratches = [], []
    cloud = False

    def step(kind, name, fn):
        t0 = time.time()
        item = {"kind": kind, "name": name}
        try:
            item.update(fn() or {})
            item["result"] = "ok"
            extra = ", ".join(f"{k} {v}" for k, v in item.items()
                              if k in ("files", "tables", "rows", "statements") and v is not None)
            log(f"  [ok]   {kind} {name}{': ' + extra if extra else ''}"
                f"{' (' + item['note'] + ')' if item.get('note') else ''}")
        except Exception as e:  # noqa: BLE001 — every failure is reported, none stops the test
            item["result"] = "failed"
            item["error"] = str(e)
            log(f"  [FAIL] {kind} {name}: {e}")
        item["seconds"] = round(time.time() - t0, 1)
        items.append(item)
        return item

    try:
        hb.prepare_rclone_conf()
        cloud = True
        man_path = os.path.join(work, "manifest.json")
        fetch("status/manifest.json", man_path)
        with open(man_path) as f:
            manifest = json.load(f)
        log(f"  manifest of {manifest.get('generated_at')} from {hb.remote()}")

        # Databases (cloud): the newest dump of each, which is what the manifest lists.
        for key, snap in sorted(manifest.get("snapshots", {}).items()):
            if not key.startswith("db:"):
                continue
            label = key[len("db:"):]
            dest = os.path.join(work, "db", os.path.basename(snap["remote"]))

            def db_check(snap=snap, label=label, dest=dest):
                fetch(snap["remote"], dest)
                md5 = check_file(dest, snap.get("md5"), snap.get("size"))
                if label == "_grants":
                    return {"md5": md5, **check_grants(dest, with_passwords=False)}
                if label == "_users":
                    raise Failed("the accounts dump with password hashes is on the cloud; it must stay local")
                scratches.append(scratch_name(label))
                return {"md5": md5, **import_dump(dest, label, label)}
            step("database", label, db_check)

        # System snapshot.
        snap = manifest.get("snapshots", {}).get("system")

        def sys_check(snap=snap):
            if not snap:
                raise Failed("no system snapshot in the manifest")
            dest = os.path.join(work, "system", os.path.basename(snap["remote"]))
            fetch(snap["remote"], dest)
            md5 = check_file(dest, snap.get("md5"), snap.get("size"))
            return {"md5": md5, **check_archive(dest, os.path.join(work, "system", "x"), None)}
        step("system", "system", sys_check)

        # Archives: the chosen ones that fit in the free space.
        archives = manifest.get("archives", {})
        if "all" in args.archives:
            chosen = sorted(archives)
        elif args.archives:
            chosen = sorted(n for n in archives if any(n.startswith(p) for p in args.archives))
        else:
            free = shutil.disk_usage(work).free
            fits = [n for n, a in archives.items()
                    if n != "app/code" and (a.get("archive_size") or 0) + (a.get("bytes") or 0) < free / 2]
            chosen = (["app/code"] if "app/code" in archives else []) + \
                random.sample(sorted(fits), min(max(args.sample, 0), len(fits)))
        for name in chosen:
            a = archives[name]

            def arc_check(a=a, name=name):
                need = (a.get("archive_size") or 0) + (a.get("bytes") or 0)
                if shutil.disk_usage(work).free < need * 1.1:
                    raise Failed(f"not enough room in {args.tmp} for {hb.human(need)}")
                dest = os.path.join(work, "archives", name + ".tar.zst")
                fetch(a["remote"], dest)
                md5 = check_file(dest, a.get("md5"), a.get("archive_size"))
                info = check_archive(dest, os.path.join(work, "x", name), a.get("files"))
                if not args.keep:
                    shutil.rmtree(os.path.join(work, "x", name), ignore_errors=True)
                    os.unlink(dest)
                return {"md5": md5, **info}
            step("archive", name, arc_check)

        # Local-only copies (not on the cloud): the newest of each.
        for key, loc in sorted(manifest.get("local", {}).items()):
            label = key[len("db:"):] if key.startswith("db:") else key

            def local_check(loc=loc, label=label):
                path = loc["path"]
                if not os.path.isfile(path):
                    raise Failed(f"{path} is missing")
                md5 = check_file(path, loc.get("md5"), loc.get("size"))
                if label == "_users":
                    return {"md5": md5, **check_grants(path, with_passwords=True)}
                scratches.append(scratch_name(label))
                return {"md5": md5, **import_dump(path, label, label)}
            step("local database", label, local_check)
    except Exception as e:  # noqa: BLE001
        items.append({"kind": "run", "name": "restore test", "result": "failed", "error": str(e)})
        log(f"[FAIL] restore test aborted: {e}")
    finally:
        if not args.keep:
            for s in scratches:
                try:
                    hb.mysql_query(f"DROP DATABASE IF EXISTS `{s}`")
                except Exception as e:  # noqa: BLE001
                    log(f"  [warn] could not drop {s}: {e}")
            shutil.rmtree(work, ignore_errors=True)
        else:
            log(f"  kept: {work} and databases {', '.join(scratches) or '(none)'}")

    failed = [i for i in items if i["result"] != "ok"]
    result = "ok" if items and not failed else "failed"
    finished = hb.now()
    report = {
        "host": socket.gethostname(), "result": result,
        "started_at": started.isoformat(timespec="seconds"),
        "finished_at": finished.isoformat(timespec="seconds"),
        "duration_seconds": int((finished - started).total_seconds()),
        "checked": len(items), "failed": len(failed), "items": items,
    }
    with open(REPORT, "w") as f:
        json.dump(report, f, indent=1)
    if cloud:
        hb.rclone(["copyto", REPORT, hb.remote("status/restore-test.json")], check=False, timeout=600)
    log(f"=== restore test done: {result}; {len(items)} checked, {len(failed)} failed, "
        f"{report['duration_seconds']}s ===")
    return 0 if result == "ok" else 1


if __name__ == "__main__":
    sys.exit(main())
