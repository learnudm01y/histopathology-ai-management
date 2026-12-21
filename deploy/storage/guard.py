#!/usr/bin/env python3
"""Read-only on Drive. Remove only verified, idle transcripts and retired Next builds."""
import argparse
import collections
import hashlib
import json
import os
from pathlib import Path
import re
import shutil
import stat
import subprocess
import tempfile
import time

BACKUP = Path("/var/lib/histo-backup")
ROOT = Path("/var/lib/histo-claude/.claude/projects")
PORTAL = Path("/var/www/histopathology-demo")
STATE = Path("/var/lib/hcma-storage")
SESSION = re.compile(r"-var-www-html-histopathology-ai-management-storage-app-v2-diagnose-\d+(?:-typecheck(?:-r\d+)?)?")
BUILD = re.compile(r"\.next-(?:before|pre)-[a-zA-Z0-9._-]+")
WEEK = 7 * 86400
GIB = 1024**3


def plain(path):
    return path.resolve() == path and path.is_dir() and not path.is_mount()


def busy(path):
    prefix = str(path) + "/"
    for pid in Path("/proc").glob("[0-9]*"):
        for link in (pid / "cwd", *(pid / "fd").glob("*")):
            try:
                target = os.readlink(link)
            except FileNotFoundError:
                continue
            if target == str(path) or target.startswith(prefix):
                return True
    return False


def inventory(folder, cutoff):
    """Reproduce the backup manifest fingerprint, rejecting links and special files."""
    if not SESSION.fullmatch(folder.name) or not plain(folder):
        return None
    digest = hashlib.sha256()
    count = size = 0

    def visit(p):
        nonlocal count, size
        s = p.lstat()
        m = s.st_mode
        rel = p.relative_to(folder.parent).as_posix()
        if stat.S_ISDIR(m) and s.st_dev == folder.stat().st_dev:
            kind, n, stamp = "d", 0, 0
        elif (stat.S_ISREG(m) and s.st_nlink == 1 and s.st_mtime < cutoff
              and p.suffix in (".jsonl", ".json")):
            kind, n, stamp = "f", s.st_size, s.st_mtime_ns
            count += 1
            size += n
        else:
            raise ValueError("Not an idle transcript")
        digest.update(f"{rel}\0{kind}\0{n}\0{stamp}\0{m}\0{s.st_uid}\0{s.st_gid}\0\n".encode("utf-8","surrogateescape"))
        if kind == "d":
            for child in sorted(p.iterdir()):
                visit(child)
    try:
        visit(folder)
    except (ValueError, FileNotFoundError):
        return None
    return (digest.hexdigest(), count, size) if count else None


def eligible(path, records, cutoff):
    fingerprint = inventory(path, cutoff)
    key = "claude/projects/" + path.name
    saved = records.get(key, {})
    if not fingerprint or fingerprint != (saved.get("fingerprint"), saved.get("files"), saved.get("bytes")):
        return None
    if saved.get("remote") != "current/" + key + ".tar.zst":
        return None
    if not saved.get("archive_size") or not saved.get("md5"):
        return None
    return saved


def verify_tar(archive, folder, saved):
    if archive.stat().st_size != saved["archive_size"]:
        return False
    with archive.open("rb") as stream:
        if hashlib.file_digest(stream, "md5").hexdigest() != saved["md5"]:
            return False
    return subprocess.run(["tar", "--zstd", "--compare", "--file", str(archive),
                           "--directory", str(folder.parent)], stdout=subprocess.DEVNULL,
                          stderr=subprocess.DEVNULL, timeout=600).returncode == 0


def retire(folder, same):
    """Freeze a directory on the same volume and recheck before removing anything."""
    if busy(folder) or not plain(folder) or not same(folder):
        return False
    if not shutil.rmtree.avoids_symlink_attacks:
        raise RuntimeError("Need fd-safe deletion")
    holding = Path(tempfile.mkdtemp(prefix="holding-", dir=STATE))
    frozen = holding / folder.name
    if folder.stat().st_dev != holding.stat().st_dev:
        holding.rmdir()
        return False
    folder.rename(frozen)
    if not same(frozen) or busy(frozen):
        if not os.path.lexists(folder):
            frozen.rename(folder)
            holding.rmdir()
        raise RuntimeError("Changed during retirement. Check holding directory.")
    shutil.rmtree(frozen)
    holding.rmdir()
    return True


def sessions(apply):
    if not plain(ROOT):
        raise RuntimeError("Session volume unavailable")
    status = Path("/var/www/html/histopathology-ai-management/storage/app/backup-status.json")
    if apply:
        last = json.loads(status.read_text())
        if (time.time() - status.stat().st_mtime > 36*3600 or last.get("result") != "ok"
                or last.get("dry_run", True) or last.get("failed", True)):
            raise RuntimeError("No recent successful backup")
    records = json.loads((BACKUP / "state.json").read_text())["archives"]
    cutoff = time.time() - WEEK
    candidates = [(p, record) for p in ROOT.iterdir() if (record := eligible(p, records, cutoff))]
    print("Idle archived session directories:", len(candidates), flush=True)
    if not apply or not candidates:
        return
    rc = ["rclone", "--config", str(BACKUP / "rclone.conf"), "--retries", "2", "--low-level-retries", "2"]
    remote = "gdrive:HISTO_SERVER_BACKUP/"
    listing = subprocess.run(rc + ["lsjson", "--files-only", "--hash", remote+"current/claude/projects"],
                             capture_output=True, check=True, timeout=180)
    sizes = collections.defaultdict(list)
    for item in json.loads(listing.stdout):
        sizes[item["Path"]].append((item["Size"], (item.get("Hashes") or {}).get("md5")))
    done = skipped = 0
    for p, rec in candidates:
        if sizes[p.name+".tar.zst"] != [(rec["archive_size"], rec["md5"])]:
            skipped += 1
            continue
        if shutil.disk_usage(STATE).free < 4 * GIB + rec["archive_size"]:
            raise RuntimeError("Insufficient verification workspace")
        with tempfile.TemporaryDirectory(dir=STATE) as work:
            archive = Path(work) / "verify.tar.zst"
            subprocess.run(rc + ["copyto", remote+rec["remote"], str(archive)],
                           check=True, timeout=900, stderr=subprocess.DEVNULL)
            if not verify_tar(archive, p, rec):
                skipped += 1
                continue
        if retire(p, lambda f: eligible(f, records, cutoff) == rec):
            done += 1
            with (STATE / "retired.jsonl").open("a") as log:
                print(json.dumps({"at": int(time.time()), "archive": rec["remote"],
                                  "bytes": rec["bytes"], "md5": rec["md5"]}), file=log)
        else:
            skipped += 1
    print("Verified and retired:", done, "retained for review:", skipped)


def build_id(p):
    if not BUILD.fullmatch(p.name) or not plain(p):
        return None
    marker = p / "BUILD_ID"
    if not marker.is_file() or marker.is_symlink() or not (p / "server").is_dir():
        return None
    return marker.stat().st_mtime_ns, marker.read_text().strip()


def builds(apply):
    live = PORTAL / "frontend/.next"
    if not plain(PORTAL) or not plain(live) or not (live / "BUILD_ID").is_file():
        return
    active = (live / "BUILD_ID").read_text().strip()
    if not active:
        return
    old = sorted(((key, p) for p in PORTAL.iterdir() if (key := build_id(p))), reverse=True)
    print("Rollback builds:", len(old), "keep the newest two")
    for i, (key, p) in enumerate(old):
        if not apply or not key[1] or key[1] == active or busy(p):
            continue
        if i < 2:
            cache = p / "cache/webpack"
            if plain(cache):
                for pack in cache.glob("*/*.pack*"):
                    if (pack.resolve() == pack and pack.is_file() and pack.stat().st_nlink == 1
                            and re.fullmatch(r"(?:index|\d+)\.pack(?:\.(?:gz|br|old))*",pack.name)):
                        pack.unlink()
        elif (live / "BUILD_ID").read_text().strip() == active:
            retire(p, lambda f: build_id(f) == key)


def main():
    parser = argparse.ArgumentParser()
    parser.add_argument("--apply", action="store_true")
    parser.add_argument("--only", choices=["sessions","builds"])
    args = parser.parse_args()
    os.umask(0o077)
    if args.apply:
        STATE.mkdir(mode=0o700, exist_ok=True)
        if not plain(STATE) or STATE.stat().st_uid != 0 or STATE.stat().st_mode & 0o077:
            raise RuntimeError("Unsafe holding directory")
    if args.only != "sessions":
        builds(args.apply)
    if args.only != "builds":
        sessions(args.apply)


if __name__ == "__main__":
    main()
