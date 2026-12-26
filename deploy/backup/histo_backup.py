#!/usr/bin/env python3
"""histo-backup — daily, change-only, encrypted backup of the histopathology server to Google Drive.

Each run:
  1. Databases  every user database is dumped in one consistent transaction.
                A new dated copy is uploaded only when the dump's content differs
                from the last one uploaded. Grants are dumped too, without the
                password hashes; the full account dump stays on this server.
  2. System     server configuration (nginx, supervisor, systemd units, TLS
                certificates, PHP, MySQL, cron, SSH public keys, package lists,
                Python package versions) as one dated archive, only when it changed.
  3. Archives   application data, trained model heads, research folders, every
                diagnosis run and the reading logs (one archive per day), each as
                a .tar.zst. A unit is re-archived only when
                one of its files changed (size, mtime, mode, owner). The previous
                archive is moved to history/<date>/ — never overwritten — so any
                day in the last HISTORY_DAYS can be restored.
  4. Drive      checkpoints the GPU trainer writes straight to Drive (training/,
                the CLAM heads) are copied into the backup folder, encrypted.
  5. Self-heal  an archive missing from Drive or of the wrong size is uploaded
                again on the same run.

Encryption. Everything this tool uploads goes through the rclone "crypt" remote
REMOTE, defined in CRYPT_CONF (root only, written once by the owner with his own
passwords: RUNBOOK.md). Contents and names are encrypted on this server before
they reach Google. The run refuses to start without that remote, so nothing is
ever uploaded in the clear. The crypt passwords are not on Drive and not in any
archive: without them the backup cannot be read, so they are kept offline too.

What never goes to the cloud, encrypted or not:
  - Credentials (SECRET_NAMES, SECRET_PATHS): .env files, SSH and TLS private
    keys, the Drive login, the Claude login, shell histories, MySQL password
    hashes. A restore issues new ones (RESTORE.md). Each run logs how many
    files it withheld.
  - The demo portal's data, while PORTAL_DATA_TO_CLOUD is False: its database,
    its uploaded slides and results, its logs, and the V2 runs and Claude
    transcripts of analyses the portal started. The portal tells its users that
    nothing leaves without approval; these stay on this server until management
    approves a destination. Its database is kept as dated dumps in LOCAL_DIR.

Layout inside the crypt remote, folder ROOT (on Drive every name is encrypted):
  current/<unit>.tar.zst              newest archive of every unit
  history/<YYYY-MM-DD>/<unit>.tar.zst archives replaced that day
  snapshots/databases/<db>/<db>_<stamp>.sql.zst
  snapshots/system/system_<stamp>.tar.zst
  drive-copies/training/...           copy of the CLAM checkpoints
  status/last-run.json, status/manifest.json, logs/<date>.log, RESTORE.md
On this server only (LOCAL_DIR):
  databases/<db>/<db>_<stamp>.sql.zst the portal database and the MySQL accounts

Every archive restores with:  tar --zstd -xpf <file> -C <base>
where <base> is listed for that unit in status/manifest.json. restore_test.py
proves it: it restores the newest copies into a temporary folder and a scratch
database and checks them.

Usage:
  histo_backup.py                 normal run (what the daily timer starts)
  histo_backup.py --dry-run       show what would be uploaded, upload nothing
  histo_backup.py --only app/     limit archives to units starting with a prefix
                                  ("db", "system", "drive" select those steps)
"""

import argparse
import configparser
import datetime as dt
import fcntl
import fnmatch
import glob
import hashlib
import json
import os
import re
import shutil
import socket
import stat
import subprocess
import sys
import tempfile
import threading
import time
import traceback
from concurrent.futures import ThreadPoolExecutor, as_completed

# ── Configuration ────────────────────────────────────────────────────────────

APP = "/var/www/html/histopathology-ai-management"
DEMO = "/var/www/histopathology-demo"

RCLONE = "/usr/bin/rclone"
# The site's own Drive login. It is copied, never used in place: rclone rewrites
# the file it reads when it refreshes a token, and a root-owned rewrite of the
# site's copy would lock the web server out of Drive.
RCLONE_SRC_CONF = f"{APP}/storage/app/rclone.conf"
# The plain Drive remote in that login. This tool never writes to it directly:
# it is only the storage under the crypt remote, and the source of DRIVE_COPIES.
BASE_REMOTE = "gdrive"
# The encrypted remote everything is uploaded through: an rclone "crypt" remote
# over BASE_REMOTE, in a root-only file the owner writes once (RUNBOOK.md, step
# 2). Its passwords are never in the site's login, in an archive, or on Drive.
CRYPT_CONF = "/etc/histo-backup/crypt.conf"
REMOTE = "histo-crypt"
ROOT = "HISTO_SERVER_BACKUP"
# The folder this tool used to upload to in the clear. The crypt remote must
# not point into it: the old copies are dealt with separately (RUNBOOK.md, step 6).
LEGACY_PLAIN_FOLDER = "HISTO_SERVER_BACKUP"

STATE_DIR = "/var/lib/histo-backup"
WORK_DIR = f"{STATE_DIR}/work"
SYSINFO_DIR = f"{STATE_DIR}/sysinfo"
RCLONE_CONF = f"{STATE_DIR}/rclone.conf"
STATE_FILE = f"{STATE_DIR}/state.json"
LOG_DIR = "/var/log/histo-backup"
STATUS_FOR_APP = f"{APP}/storage/app/backup-status.json"
RESTORE_GUIDE = "/usr/local/lib/histo-backup/RESTORE.md"
# Dated copies of what must not go to the cloud (the portal database, the MySQL
# accounts with their password hashes). Root only. They protect against a bad
# migration or a deleted row, not against losing the server: RUNBOOK.md, step 7.
LOCAL_DIR = "/var/backups/histo-backup"

# The demo portal's data stays on this server unless management approves a
# cloud destination for it. When True it is uploaded like everything else:
# through the crypt remote, so Google holds only ciphertext.
PORTAL_DATA_TO_CLOUD = False
PORTAL_DATABASES = {"histopathology_demo"}

HISTORY_DAYS = 90         # replaced archives are kept this long
SNAPSHOT_DAILY_DAYS = 45  # every dated DB/system snapshot kept this long,
                          # after that the first snapshot of each month, forever
LOCAL_DAYS = 14           # local-only dumps kept this long (the newest always)
LOG_DAYS = 60
WORKERS = 3               # archives uploaded in parallel
UPLOAD_ATTEMPTS = 3
# Uploads up to this size are read back through the crypt remote (downloaded,
# decrypted, md5 compared) before they count. rclone already checks the
# encrypted bytes against Drive's own md5 on the way up; larger archives are
# checked by size here and read back in full by restore_test.py.
READBACK_MAX = 1024 ** 3

RCLONE_COMMON = [
    "--drive-chunk-size", "64M",
    "--low-level-retries", "20",
    "--retries", "3",
    "--stats", "0",
    "--log-level", "ERROR",
]

SYSTEM_DATABASES = {"information_schema", "performance_schema", "sys", "mysql"}
# Scratch databases restore_test.py imports into (and drops); never backed up.
SCRATCH_PREFIX = "restore_test_"
# Laravel tables whose rows are disposable: structure is kept, rows are not,
# so an unchanged database produces an identical dump and is not re-uploaded.
TRANSIENT_TABLES = {"cache", "cache_locks", "sessions"}

# Credentials never leave the server in a backup, encrypted or not: a backup
# must not be a second place a stolen key works from. A file or link whose
# name matches SECRET_NAMES, or whose path relative to its archive base
# matches SECRET_PATHS (a directory: all of it), is left out of every archive
# and snapshot and counted in the log. SECRET_ALLOWED names are kept.
SECRET_NAMES = [
    ".env", ".env.*",                                       # Laravel / Next.js settings: passwords, APP_KEY, tokens
    "id_rsa", "id_dsa", "id_ecdsa", "id_ed25519", "id_ecdsa_sk", "id_ed25519_sk",  # SSH private keys
    "ssh_host_*_key",                                       # SSH host private keys
    "*.key", "privkey*.pem", "*_key.pem", "*-key.pem", "private_key.json",
    "*.p12", "*.pfx",                                       # TLS and signing private keys
    "rclone.conf", "crypt.conf",                            # the Drive login, the crypt passwords
    ".credentials.json", ".claude.json", ".claude.json.backup*",   # the Claude login and account
    ".bash_history", ".mysql_history", ".python_history", ".psql_history", ".lesshst", ".viminfo",
    ".git-credentials", ".netrc", ".my.cnf", "debian.cnf", ".pgpass", "auth.json",
]
SECRET_ALLOWED = [".env.example"]
SECRET_PATHS = ["*etc/letsencrypt/keys", "*etc/letsencrypt/accounts", "*.config/rclone",
                "*etc/histo-backup"]

# Archive units. `base` is where the archive restores to. `split` makes every
# sub-directory its own archive (one diagnosis run, one research folder), so a
# change to one run re-uploads that run only; `split=N` does so N levels down
# (files met on the way go into one `_files` archive). `include` limits the unit
# to the listed top-level names; `exclude` patterns match paths relative to `base`.
# `portal` marks the demo portal's own data (PORTAL_DATA_TO_CLOUD). The V2 runs
# and transcripts of portal analyses are found per run (portal_reason).
ARCHIVES = [
    dict(name="app/code", base=APP,
         exclude=["vendor", "node_modules", "venv", "storage", "bootstrap/cache/*.php"]),
    # Uploaded files, evidence, thumbnails. The two v2 caches are rebuilt from
    # the slides on Drive; logs and diagnosis runs are below. The Drive login
    # in app/rclone.conf is a credential and is withheld.
    dict(name="app/storage", base=f"{APP}/storage",
         exclude=["app/v2_diagnose", "app/v2_prepared", "app/v2_slides", "app/temp",
                  "framework/cache", "framework/sessions", "framework/views", "logs",
                  # written by this tool every run; it would make the unit
                  # look changed every day
                  "app/backup-status.json"]),
    dict(name="app/logs", base=f"{APP}/storage/logs"),
    dict(name="app/v2_diagnose", base=f"{APP}/storage/app/v2_diagnose", split=True),
    # The deployed IDC/ILC logistic-regression head, its familiarity probe,
    # evaluation, splits and the scripts that use them.
    dict(name="models/histo-idc-ilc", base="/opt/histo-idc-ilc",
         exclude=["__pycache__", "*/__pycache__"]),
    dict(name="research/HISTO_AI", base="/var/www/HISTO_AI", split=True),
    # The Claude CLI home the diagnosis worker runs under: settings and skills
    # (its login is withheld: log in again after a restore); and the full
    # transcript of every diagnosis session.
    dict(name="claude/home", base="/var/lib/histo-claude",
         exclude=[".cache", ".local", "speedtest", ".claude/projects"]),
    dict(name="claude/projects", base="/var/lib/histo-claude/.claude/projects", split=True),
    # The full log of every Diagnostic 3 reading. Its CLI files them under
    # <year>/<month>/<day>, so split=3 makes one archive per day and a
    # finished day is never uploaded again.
    dict(name="codex/sessions", base="/var/lib/histo-codex/sessions", split=3),
    dict(name="demo/code", base=DEMO,
         exclude=["frontend/node_modules", "frontend/.next", "backend/vendor", "backend/storage",
                  "*/node_modules"]),
    # The portal's storage: its logs, its hand-over copies of slides (app/handoff)
    # and, split per folder, its users' uploads and results.
    dict(name="demo/storage", base=f"{DEMO}/backend/storage", portal=True,
         exclude=["app/private", "framework/cache", "framework/sessions", "framework/views"]),
    dict(name="demo/private", base=f"{DEMO}/backend/storage/app/private", split=True, portal=True),
    dict(name="demo/old-20261007", base="/var/www/histopathology-demo-old-20261007-064247",
         exclude=["node_modules", "*/node_modules", "vendor", "*/vendor", ".next", "*/.next",
                  "backend/storage"]),
    dict(name="demo/old-20261007-storage",
         base="/var/www/histopathology-demo-old-20261007-064247/backend/storage", portal=True,
         exclude=["framework/cache", "framework/sessions", "framework/views"]),
    dict(name="root/histo_backup_20260812", base="/root/histo_backup_20260812_221403"),
    dict(name="home/histo-rdb", base="/home/histo-rdb",
         include=["Desktop", "Documents", "Downloads", "QuPath", "Pictures"]),
]

# Shell histories, the Drive login and root's own Claude login and sessions
# are no longer listed: they are credentials, or hold them (passwords typed on
# a command line, files pasted into a session). SSH folders stay for their
# public parts (authorized_keys, known_hosts, *.pub, config); the private keys
# in them, and the TLS private keys, are withheld by SECRET_NAMES.
SYSTEM_PATHS = [
    "/etc/nginx", "/etc/supervisor", "/etc/systemd/system", "/etc/letsencrypt",
    "/etc/mysql", "/etc/php", "/etc/redis", "/etc/fail2ban", "/etc/ufw",
    "/etc/cron.d", "/etc/crontab", "/var/spool/cron/crontabs", "/etc/logrotate.d",
    "/etc/hosts", "/etc/hostname", "/etc/fstab", "/etc/environment", "/etc/passwd", "/etc/group",
    "/etc/ssh/sshd_config", "/etc/ssh/sshd_config.d", "/etc/sudoers.d", "/etc/netplan",
    "/etc/apt/sources.list", "/etc/apt/sources.list.d", "/etc/xrdp",
    "/usr/local/bin", "/usr/local/sbin", "/usr/local/lib/histo-backup",
    "/root/.ssh", "/root/.gitconfig", "/root/.histo_last_backup",
    "/home/*/.ssh",
    SYSINFO_DIR,
]
SYSTEM_EXCLUDE = []
SYSTEM_MAX_FILE = 50 * 1024 * 1024   # binaries above this are reinstalled, not backed up

# Captured into SYSINFO_DIR: what is installed, so the server can be rebuilt.
SYSINFO_COMMANDS = {
    "dpkg-selections.txt": "dpkg --get-selections",
    "apt-manual.txt": "apt-mark showmanual",
    "pip-opt-histo-venv.txt": "/opt/histo-venv/bin/pip freeze",
    "pip-app-venv.txt": f"{APP}/venv/bin/pip freeze",
    "systemd-enabled.txt": "systemctl list-unit-files --state=enabled --no-pager --no-legend",
    "crontab-root.txt": "crontab -l",
    "block-devices.txt": "lsblk -o NAME,SIZE,TYPE,FSTYPE,MOUNTPOINT",
    "app-git.txt": f"git -C {APP} rev-parse HEAD && git -C {APP} status --short",
    "demo-git.txt": f"git -C {DEMO} rev-parse HEAD && git -C {DEMO} status --short",
    "versions.txt": "cat /etc/os-release; uname -r; php -v | head -1; mysql --version; "
                    "nginx -v 2>&1; node -v; python3 -V; rclone version | head -1; "
                    "composer --version 2>/dev/null | head -1",
}

# Folders on the plain Drive copied into the encrypted backup (never deleted from it).
DRIVE_COPIES = [("training", "drive-copies/training")]

# ── Logging ──────────────────────────────────────────────────────────────────

_log_lock = threading.Lock()
_log_fh = None


def now():
    return dt.datetime.now(dt.timezone.utc)


def log(msg):
    line = f"{now():%Y-%m-%d %H:%M:%S} {msg}"
    with _log_lock:
        print(line, flush=True)
        if _log_fh:
            _log_fh.write(line + "\n")
            _log_fh.flush()


def human(n):
    for unit in ("B", "KB", "MB", "GB", "TB"):
        if abs(n) < 1024 or unit == "TB":
            return f"{n:.1f} {unit}" if unit != "B" else f"{n} B"
        n /= 1024


# ── rclone ───────────────────────────────────────────────────────────────────

def remote(path=""):
    return f"{REMOTE}:{ROOT}/{path}" if path else f"{REMOTE}:{ROOT}"


def rclone(args, check=True, timeout=None):
    cmd = [RCLONE, "--config", RCLONE_CONF, *RCLONE_COMMON, *args]
    p = subprocess.run(cmd, capture_output=True, text=True, timeout=timeout)
    if check and p.returncode != 0:
        raise RuntimeError(f"rclone {args[0]} failed ({p.returncode}): {p.stderr.strip()[-600:]}")
    return p


def read_conf(path):
    """An rclone config file as {section: {key: value}}."""
    cp = configparser.ConfigParser(interpolation=None, delimiters=("=",), strict=False)
    with open(path) as f:
        cp.read_file(f)
    return {s: dict(cp.items(s)) for s in cp.sections()}


def check_crypt_conf(path=None):
    """The crypt remote's section, after checking it is one: type crypt, both
    passwords set, stored under BASE_REMOTE, outside the old plain folder.
    Raises otherwise, which aborts the run before anything is uploaded."""
    path = path or CRYPT_CONF
    if not os.path.isfile(path):
        raise RuntimeError(f"{path} is missing: create the encrypted remote first (RUNBOOK.md, step 2); "
                           "nothing was uploaded")
    if os.name == "posix" and os.stat(path).st_mode & 0o077:
        raise RuntimeError(f"{path} must be readable by root only (chmod 600); nothing was uploaded")
    sec = read_conf(path).get(REMOTE)
    if not sec:
        raise RuntimeError(f"{path} has no [{REMOTE}] remote; nothing was uploaded")
    if sec.get("type") != "crypt":
        raise RuntimeError(f"[{REMOTE}] in {path} is of type {sec.get('type')!r}, not crypt; nothing was uploaded")
    if not sec.get("password") or not sec.get("password2"):
        raise RuntimeError(f"[{REMOTE}] in {path} needs both password and password2; nothing was uploaded")
    target = sec.get("remote", "")
    folder = target.split(":", 1)[1].strip("/") if ":" in target else ""
    if not target.startswith(f"{BASE_REMOTE}:") or not folder:
        raise RuntimeError(f"[{REMOTE}] must encrypt into a folder of {BASE_REMOTE}: (found {target!r}); "
                           "nothing was uploaded")
    if folder.split("/")[0] == LEGACY_PLAIN_FOLDER:
        raise RuntimeError(f"[{REMOTE}] points into the old unencrypted folder {LEGACY_PLAIN_FOLDER}; "
                           "use a new folder (RUNBOOK.md, step 2); nothing was uploaded")
    if sec.get("filename_encryption", "standard") == "off":
        log(f"  [warn] [{REMOTE}] does not encrypt file names")
    return sec


def prepare_rclone_conf():
    """The run's own rclone config: the site's Drive login followed by the
    crypt remote. Returns where the crypt remote stores its files on Drive."""
    os.makedirs(STATE_DIR, exist_ok=True)
    # A config left by an earlier run must never be used without the check.
    if os.path.exists(RCLONE_CONF):
        os.unlink(RCLONE_CONF)
    crypt = check_crypt_conf()
    if BASE_REMOTE not in read_conf(RCLONE_SRC_CONF):
        raise RuntimeError(f"{RCLONE_SRC_CONF} has no [{BASE_REMOTE}] remote; nothing was uploaded")
    with open(RCLONE_SRC_CONF) as f:
        site = f.read()
    with open(CRYPT_CONF) as f:
        enc = f.read()
    fd = os.open(RCLONE_CONF, os.O_WRONLY | os.O_CREAT | os.O_TRUNC, 0o600)
    with os.fdopen(fd, "w") as f:
        f.write(site.rstrip("\n") + "\n\n" + enc)
    os.chmod(RCLONE_CONF, 0o600)
    return crypt["remote"]


def remote_listing(path):
    """{relative path: {"size", "md5"}} of every file under ROOT/path. A crypt
    remote has no checksums of its own, so "md5" is None and sizes (exact:
    crypt reports the decrypted size) are what is compared."""
    p = rclone(["lsjson", "-R", "--files-only", "--fast-list", "--no-mimetype", remote(path)],
               check=False, timeout=1800)
    if p.returncode != 0:
        # Exit code 3 is rclone's "directory not found": nothing uploaded there yet.
        if p.returncode == 3 or "directory not found" in p.stderr.lower():
            return {}
        raise RuntimeError(f"cannot list {path} on Drive: {p.stderr.strip()[-400:]}")
    out = {}
    for item in json.loads(p.stdout or "[]"):
        out[item["Path"]] = {"size": item.get("Size"),
                             "md5": (item.get("Hashes") or {}).get("md5")}
    return out


def remote_size(path):
    """The decrypted size of one uploaded file."""
    # Drive takes a few seconds to show a large file it has just received
    # (rclone then exits 3, "not found"); wait for it rather than re-upload.
    p = None
    for attempt in range(8):
        p = rclone(["lsjson", "--files-only", "--no-mimetype", remote(path)], check=False, timeout=600)
        if p.returncode == 0:
            items = json.loads(p.stdout or "[]")
            if items:
                return items[0].get("Size")
        time.sleep(5 * (attempt + 1))
    raise RuntimeError(f"Drive does not show {path} (rclone {p.returncode}): {p.stderr.strip()[-300:]}")


def remote_md5(path):
    """md5 of one uploaded file as a restore would get it: downloaded,
    decrypted (which checks every block's authentication) and hashed here."""
    p = None
    for attempt in range(8):
        p = rclone(["md5sum", "--download", remote(path)], check=False, timeout=7200)
        lines = p.stdout.strip().splitlines()
        if p.returncode == 0 and lines:
            return lines[0].split()[0]
        time.sleep(5 * (attempt + 1))
    raise RuntimeError(f"Drive gave no checksum for {path} (rclone {p.returncode}): "
                       f"{p.stderr.strip()[-300:]}")


def verify_upload(path, md5, size):
    """An upload counts only once Drive holds it whole: the decrypted size
    always, the decrypted content for files up to READBACK_MAX."""
    got = remote_size(path)
    if got != size:
        raise RuntimeError(f"size mismatch on Drive (local {size}, Drive {got})")
    if size <= READBACK_MAX:
        got = remote_md5(path)
        if got != md5:
            raise RuntimeError(f"checksum mismatch on Drive (local {md5}, Drive {got})")
        return "read back"
    return "size checked"


def file_md5(path):
    md5 = hashlib.md5()
    with open(path, "rb") as f:
        for chunk in iter(lambda: f.read(4 << 20), b""):
            md5.update(chunk)
    return md5.hexdigest()


# ── State ────────────────────────────────────────────────────────────────────

_state_lock = threading.Lock()
_drive_dir_lock = threading.Lock()


def load_state():
    try:
        with open(STATE_FILE) as f:
            s = json.load(f)
    except (FileNotFoundError, json.JSONDecodeError):
        s = {}
    # A state written for another destination (the old plain folder) says
    # nothing about what the crypt remote holds: start again, keep the old one.
    if s and s.get("remote") != remote():
        log(f"  [state] kept for {s.get('remote') or BASE_REMOTE + ':' + LEGACY_PLAIN_FOLDER} "
            f"as {os.path.basename(STATE_FILE)}.previous; starting a fresh state for {remote()}")
        shutil.copyfile(STATE_FILE, STATE_FILE + ".previous")
        s = {}
    s["remote"] = remote()
    s.setdefault("archives", {})
    s.setdefault("snapshots", {})
    s.setdefault("files", {})
    s.setdefault("local", {})
    return s


def save_state(state):
    with _state_lock:
        tmp = STATE_FILE + ".tmp"
        with open(tmp, "w") as f:
            json.dump(state, f, indent=1, sort_keys=True)
        os.replace(tmp, STATE_FILE)


# ── Scanning ─────────────────────────────────────────────────────────────────

def is_secret(rel):
    """True for a credential (SECRET_NAMES, SECRET_PATHS): never backed up."""
    name = os.path.basename(rel)
    if name in SECRET_ALLOWED:
        return False
    return (any(fnmatch.fnmatchcase(name, p) for p in SECRET_NAMES)
            or any(fnmatch.fnmatchcase(rel, p) or fnmatch.fnmatchcase(rel, p + "/*") for p in SECRET_PATHS))


def scan(base, members, exclude=(), max_file=None, withheld=None):
    """Walk `members` (paths relative to base). Returns (entries, fingerprint,
    file count, byte count). The fingerprint covers path, type, size, mtime,
    mode, owner and link target of every entry: any change to any file changes it.
    Credentials are skipped and their paths added to `withheld`."""
    h = hashlib.sha256()
    entries = []
    counts = [0, 0]

    def excluded(rel):
        return any(fnmatch.fnmatchcase(rel, p) for p in exclude)

    def visit(rel):
        full = os.path.join(base, rel)
        try:
            st = os.lstat(full)
        except OSError:
            return
        if is_secret(rel):
            if withheld is not None:
                withheld.append(rel)
            return
        mode = st.st_mode
        if stat.S_ISDIR(mode):
            kind = "d"
        elif stat.S_ISREG(mode):
            if max_file and st.st_size > max_file:
                return
            kind = "f"
        elif stat.S_ISLNK(mode):
            kind = "l"
        else:
            return  # sockets, fifos, devices
        target = ""
        if kind == "l":
            try:
                target = os.readlink(full)
            except OSError:
                target = "?"
        size = st.st_size if kind == "f" else 0
        h.update(f"{rel}\0{kind}\0{size}\0{st.st_mtime_ns if kind != 'd' else 0}\0{mode}\0"
                 f"{st.st_uid}\0{st.st_gid}\0{target}\n".encode("utf-8", "surrogateescape"))
        entries.append(rel)
        if kind == "f":
            counts[0] += 1
            counts[1] += size
        if kind == "d":
            try:
                names = sorted(os.listdir(full))
            except OSError:
                return
            for n in names:
                child = f"{rel}/{n}"
                if not excluded(child):
                    visit(child)

    for rel in sorted(set(members)):
        if not excluded(rel):
            visit(rel)
    return entries, h.hexdigest(), counts[0], counts[1]


def split_dirs(base, children, depth, exclude):
    """The directories `depth` levels below base (paths relative to base), and
    the files and links met on the way down, which share one `_files` unit."""
    dirs, loose, level = [], [], list(children)
    for d in range(depth):
        deeper = []
        for rel in level:
            full = os.path.join(base, rel)
            if not os.path.isdir(full) or os.path.islink(full):
                loose.append(rel)
            elif d == depth - 1:
                dirs.append(rel)
            else:
                try:
                    names = sorted(os.listdir(full))
                except OSError as e:
                    log(f"  [skip] {full}: {e}")
                    continue
                deeper += [f"{rel}/{n}" for n in names
                           if not any(fnmatch.fnmatchcase(f"{rel}/{n}", p) for p in exclude)]
        level = deeper
    return dirs, loose


def expand_units(only):
    """Turn ARCHIVES into concrete units: (name, base, members, exclude)."""
    units = []
    for a in ARCHIVES:
        base = a["base"]
        if not os.path.isdir(base):
            log(f"  [skip] {a['name']}: {base} does not exist")
            continue
        try:
            children = sorted(os.listdir(base))
        except OSError as e:
            log(f"  [skip] {a['name']}: {e}")
            continue
        exclude = a.get("exclude", [])
        if "include" in a:
            children = [c for c in children if c in a["include"]]
        children = [c for c in children if not any(fnmatch.fnmatchcase(c, p) for p in exclude)]
        if a.get("split"):
            dirs, loose = split_dirs(base, children, int(a["split"]), exclude)  # True = 1 level
            for c in dirs:
                units.append((f"{a['name']}/{c}", base, [c], exclude))
            if loose:
                units.append((f"{a['name']}/_files", base, loose, exclude))
        elif children:
            units.append((a["name"], base, children, exclude))
    if only:
        units = [u for u in units if any(u[0].startswith(o) for o in only)]
    return units


# The V2 run folder of run <id> (and its kept attempts, <id>.attemptN), and the
# Claude transcript folders of its sessions: the CLI names those after the
# working directory, .../storage/app/v2_diagnose/<id>[/typecheck/<reader>],
# with every character other than a letter or digit turned into "-".
V2_RUN_UNIT = re.compile(r"^app/v2_diagnose/(\d+)(?:\.[^/]*)?$")
V2_TRANSCRIPT_UNIT = re.compile(r"^claude/projects/.*-v2-diagnose-(\d+)(?:-[^/]*)?$")


def portal_run_ids():
    """Ids (as text) of every V2 run the portal started (origin 'portal'),
    from each database that has the runs table. Raises when MySQL cannot say."""
    ids = set()
    schemas = mysql_query("SELECT DISTINCT table_schema FROM information_schema.tables "
                          "WHERE table_name = 'v2_diagnoses'")
    if not schemas:
        # No table is not "no portal runs": the runs on disk cannot be told apart.
        raise RuntimeError("no database has a v2_diagnoses table")
    for schema in schemas:
        ids.update(mysql_query(f"SELECT id FROM `{schema}`.`v2_diagnoses` WHERE origin = 'portal'"))
    return ids


def portal_reason(name, portal_ids):
    """Why archive unit `name` is the portal's data, or None. With portal_ids
    None (the runs could not be listed) every V2 run counts as the portal's."""
    for a in ARCHIVES:
        if a.get("portal") and (name == a["name"] or name.startswith(a["name"] + "/")):
            return "the portal's own files"
    m = V2_RUN_UNIT.match(name) or V2_TRANSCRIPT_UNIT.match(name)
    if not m:
        return None
    if portal_ids is None:
        return "a V2 run whose origin could not be checked"
    return "an analysis the portal started" if m.group(1) in portal_ids else None


# ── Archive upload ───────────────────────────────────────────────────────────

def write_list(entries, tag):
    path = os.path.join(WORK_DIR, re.sub(r"[^A-Za-z0-9._-]", "_", tag) + ".lst")
    with open(path, "wb") as f:
        f.write(b"\0".join(e.encode("utf-8", "surrogateescape") for e in entries))
    return path


def tar_cmd(base, listfile):
    return ["tar", "--create", "--file=-", "--directory", base, "--no-recursion",
            "--ignore-failed-read", "--warning=no-file-changed", "--warning=no-file-removed",
            "--null", "--verbatim-files-from", "--files-from", listfile]


def stream_to_drive(base, entries, tag, remote_path):
    """tar | zstd | rclone rcat, hashing on the way. Returns (md5, size)."""
    listfile = write_list(entries, tag)
    errs = [tempfile.TemporaryFile() for _ in range(3)]
    tar = subprocess.Popen(tar_cmd(base, listfile), stdout=subprocess.PIPE, stderr=errs[0])
    zst = subprocess.Popen(["zstd", "-q", "-3", "-T2", "-c"], stdin=tar.stdout,
                           stdout=subprocess.PIPE, stderr=errs[1])
    tar.stdout.close()
    up = subprocess.Popen([RCLONE, "--config", RCLONE_CONF, *RCLONE_COMMON, "rcat", remote(remote_path)],
                          stdin=subprocess.PIPE, stdout=subprocess.DEVNULL, stderr=errs[2])
    md5, size, broken = hashlib.md5(), 0, False
    try:
        while True:
            chunk = zst.stdout.read(4 << 20)
            if not chunk:
                break
            md5.update(chunk)
            size += len(chunk)
            up.stdin.write(chunk)
    except OSError:
        broken = True
        tar.kill()
        zst.kill()
    finally:
        try:
            up.stdin.close()
        except OSError:
            pass
        zst.stdout.close()
    rc_tar, rc_zst, rc_up = tar.wait(), zst.wait(), up.wait()
    os.unlink(listfile)

    def err(i):
        errs[i].seek(0)
        return errs[i].read().decode("utf-8", "replace").strip()[-500:]

    # tar exits 1 when a file changed while it was read; the archive is still
    # valid, and the changed file is picked up again by the next run.
    if rc_tar not in (0, 1):
        raise RuntimeError(f"tar failed ({rc_tar}): {err(0)}")
    if rc_zst != 0:
        raise RuntimeError(f"zstd failed ({rc_zst}): {err(1)}")
    if rc_up != 0 or broken:
        raise RuntimeError(f"upload failed ({rc_up}): {err(2)}")
    return md5.hexdigest(), size


def upload_archive(unit, scanned, state, listing, today, stats):
    name, base, members, exclude = unit
    entries, fp, nfiles, nbytes = scanned
    final = f"{name}.tar.zst"
    partial = f"current/{final}.partial"
    last_err = None
    for attempt in range(1, UPLOAD_ATTEMPTS + 1):
        try:
            t0 = time.time()
            md5, size = stream_to_drive(base, entries, name, partial)
            checked = verify_upload(partial, md5, size)
            if final in listing:
                # The listing is from the start of the run: on a retry the old
                # archive may already be in history, which is fine. Moves are
                # serialised: two workers creating history/<date>/x at once
                # would leave Drive with two folders of the same name.
                with _drive_dir_lock:
                    p = rclone(["moveto", remote(f"current/{final}"),
                                remote(f"history/{today}/{final}")], check=False)
                if p.returncode != 0 and "not found" not in p.stderr.lower():
                    raise RuntimeError(f"could not move the old archive to history: {p.stderr[-300:]}")
            rclone(["moveto", remote(partial), remote(f"current/{final}")])
            secs = max(time.time() - t0, 0.001)
            with _state_lock:
                state["archives"][name] = {
                    "base": base, "fingerprint": fp, "files": nfiles, "bytes": nbytes,
                    "archive_size": size, "md5": md5, "remote": f"current/{final}",
                    "uploaded_at": now().isoformat(timespec="seconds"),
                }
                stats["uploaded"].append(name)
                stats["bytes_uploaded"] += size
            save_state(state)
            log(f"  [ok]   {name}: {nfiles} files, {human(nbytes)} -> {human(size)} "
                f"in {secs:.0f}s ({human(size / secs)}/s), encrypted, {checked}")
            return
        except Exception as e:  # noqa: BLE001 — report and retry any failure
            last_err = e
            log(f"  [retry {attempt}/{UPLOAD_ATTEMPTS}] {name}: {e}")
            rclone(["deletefile", remote(partial)], check=False)
            time.sleep(10 * attempt)
    with _state_lock:
        stats["failed"].append(f"{name}: {last_err}")
    log(f"  [FAIL] {name}: {last_err}")


def note_withheld(label, withheld, stats):
    if not withheld:
        return
    with _state_lock:
        stats["withheld"] += len(withheld)
    shown = ", ".join(sorted(withheld)[:6]) + (", …" if len(withheld) > 6 else "")
    log(f"  [withheld] {label}: {len(withheld)} credential file(s) not backed up: {shown}")


def run_archives(state, listing, today, stats, dry, only):
    log("Archives: scanning")
    units = expand_units(only)
    portal_ids = None
    if not PORTAL_DATA_TO_CLOUD:
        try:
            portal_ids = portal_run_ids()
        except Exception as e:  # noqa: BLE001
            # Fail closed: without the list, every V2 run stays on the server this time.
            stats["failed"].append(f"portal runs: {e}")
            log(f"  [FAIL] portal runs could not be listed, so no V2 run is uploaded today: {e}")
    todo = []
    for unit in units:
        name = unit[0]
        if not PORTAL_DATA_TO_CLOUD:
            why = portal_reason(name, portal_ids)
            if why:
                stats["local_only"].append(name)
                log(f"  [local-only] {name}: {why}, stays on this server")
                continue
        withheld = []
        scanned = scan(unit[1], unit[2], unit[3], withheld=withheld)
        note_withheld(name, withheld, stats)
        _, fp, nfiles, nbytes = scanned
        prev = state["archives"].get(name)
        # The crypt remote has no checksums of its own; the decrypted size must
        # match (the content was read back, or will be by restore_test.py).
        remote_ok = (prev and f"{name}.tar.zst" in listing
                     and listing[f"{name}.tar.zst"]["size"] == prev.get("archive_size"))
        if prev and prev.get("fingerprint") == fp and remote_ok:
            stats["unchanged"] += 1
            continue
        why = "new" if not prev else ("changed" if prev.get("fingerprint") != fp else "missing on Drive")
        todo.append((unit, scanned, why))
    present = {u[0] for u in units}
    gone = [n for n in state["archives"] if n not in present and not only]
    for n in gone:
        log(f"  [kept] {n}: source no longer on the server, its archive stays on Drive")
    total = sum(s[3] for _, s, _ in todo)
    log(f"Archives: {len(units)} units, {stats['unchanged']} unchanged, "
        f"{len(todo)} to upload ({human(total)} before compression)")
    if dry:
        for unit, s, why in todo:
            log(f"  [would upload] {unit[0]} ({why}): {s[2]} files, {human(s[3])}")
        return
    # Drive allows two folders with the same name, and parallel uploads into a
    # folder that does not exist yet each create their own. Create every
    # destination folder first, one at a time.
    for parent in sorted({os.path.dirname(f"current/{u[0]}") for u, _, _ in todo}):
        rclone(["mkdir", remote(parent)], timeout=300)
    # Largest first, so the long uploads start early and the run ends sooner.
    todo.sort(key=lambda t: -t[1][3])
    with ThreadPoolExecutor(max_workers=WORKERS) as pool:
        futures = [pool.submit(upload_archive, unit, scanned, state, listing, today, stats)
                   for unit, scanned, _ in todo]
        for f in as_completed(futures):
            f.result()


# ── Snapshots (databases, system) ────────────────────────────────────────────

def upload_snapshot(key, local, remote_path, digest, state, stats):
    md5 = file_md5(local)
    size = os.path.getsize(local)
    rclone(["copyto", local, remote(remote_path)], timeout=7200)
    try:
        checked = verify_upload(remote_path, md5, size)
    except Exception:
        rclone(["deletefile", remote(remote_path)], check=False)
        raise
    with _state_lock:
        state["snapshots"][key] = {"digest": digest, "remote": remote_path, "md5": md5,
                                   "size": size, "uploaded_at": now().isoformat(timespec="seconds")}
        stats["uploaded"].append(key)
        stats["bytes_uploaded"] += size
    save_state(state)
    log(f"  [ok]   {key} -> {remote_path} ({human(size)}), encrypted, {checked}")


def snapshot_unchanged(key, digest, state, snap_listing):
    prev = state["snapshots"].get(key)
    if not prev or prev.get("digest") != digest:
        return False
    rel = prev["remote"][len("snapshots/"):]
    return rel in snap_listing and snap_listing[rel]["size"] == prev.get("size")


def keep_local(key, label, local, stamp, digest, state, stats, dry):
    """A dated copy kept on this server only, for what must not go to the
    cloud. A new copy only when the content changed; LOCAL_DAYS are kept."""
    prev = state["local"].get(key)
    if prev and prev.get("digest") == digest and os.path.exists(prev.get("path", "")):
        stats["unchanged"] += 1
        log(f"  [same] {label}: unchanged, kept on this server only")
        return
    if dry:
        log(f"  [would keep locally] {label} ({human(os.path.getsize(local))}), not uploaded")
        return
    path = os.path.join(LOCAL_DIR, "databases", label, f"{label}_{stamp}.sql.zst")
    os.makedirs(os.path.dirname(path), mode=0o700, exist_ok=True)
    shutil.move(local, path)
    os.chmod(path, 0o600)
    size = os.path.getsize(path)
    with _state_lock:
        state["local"][key] = {"digest": digest, "path": path, "md5": file_md5(path), "size": size,
                               "kept_at": now().isoformat(timespec="seconds")}
        stats["local_only"].append(key)
    save_state(state)
    log(f"  [local] {label} -> {path} ({human(size)}), not uploaded")


def mysql_query(sql):
    p = subprocess.run(["mysql", "-N", "-B", "-r", "-e", sql], capture_output=True, text=True, timeout=300)
    if p.returncode != 0:
        raise RuntimeError(f"mysql failed: {p.stderr.strip()[-400:]}")
    return [line for line in p.stdout.splitlines() if line]


def dump_database(db, out_path):
    """Dump one database to zstd. Returns sha256 of the SQL text."""
    tables = set(mysql_query(
        "SELECT table_name FROM information_schema.tables "
        f"WHERE table_schema='{db}' AND table_type='BASE TABLE'"))
    transient = sorted(TRANSIENT_TABLES & tables)
    common = ["mysqldump", "--single-transaction", "--quick", "--hex-blob", "--skip-dump-date",
              "--default-character-set=utf8mb4", "--no-tablespaces", "--set-gtid-purged=OFF"]
    full = [*common, "--routines", "--triggers", "--events", "--databases", db,
            *[f"--ignore-table={db}.{t}" for t in transient]]
    cmds = [full]
    if transient:
        cmds.append([*common, "--no-data", db, *transient])
    sha = hashlib.sha256()
    zst = subprocess.Popen(["zstd", "-q", "-6", "-T2", "-f", "-o", out_path], stdin=subprocess.PIPE,
                           stderr=subprocess.PIPE)
    for i, cmd in enumerate(cmds):
        with tempfile.TemporaryFile() as err:
            p = subprocess.Popen(cmd, stdout=subprocess.PIPE, stderr=err)
            tail = b""
            for chunk in iter(lambda: p.stdout.read(4 << 20), b""):
                sha.update(chunk)
                zst.stdin.write(chunk)
                tail = (tail + chunk)[-300:]
            rc = p.wait()
            err.seek(0)
            if rc != 0:
                zst.kill()
                raise RuntimeError(f"mysqldump {db} failed ({rc}): {err.read().decode()[-400:]}")
            if i == 0 and b"-- Dump completed" not in tail:
                zst.kill()
                raise RuntimeError(f"mysqldump {db} ended without its completion marker")
    zst.stdin.close()
    if zst.wait() != 0:
        raise RuntimeError(f"zstd failed for {db}: {zst.stderr.read().decode()[-300:]}")
    return sha.hexdigest()


# A password or its hash in an account statement: MySQL's IDENTIFIED [WITH
# plugin] BY|AS '...' (or 0x...), and MariaDB's IDENTIFIED VIA plugin USING
# '...' [OR plugin USING '...'].
_QUOTED = r"'(?:[^'\\]|\\.)*'"
AUTH_CLAUSE = re.compile(
    r"\s+IDENTIFIED\s+(?:"
    rf"(?:WITH\s+\S+\s+)?(?:BY|AS)\s+(?:PASSWORD\s+)?(?:{_QUOTED}|0x[0-9A-Fa-f]+)"
    rf"|VIA\s+\S+(?:\s+USING\s+(?:PASSWORD\({_QUOTED}\)|{_QUOTED}))?"
    rf"(?:\s+OR\s+\S+(?:\s+USING\s+(?:PASSWORD\({_QUOTED}\)|{_QUOTED}))?)*)", re.I)


def dump_users(out_path, with_passwords=True):
    """MySQL accounts and grants. With passwords (the hashes): kept on this
    server only. Without: the grants alone, which is what goes to the cloud."""
    users = mysql_query("SELECT CONCAT(QUOTE(user),'@',QUOTE(host)) FROM mysql.user "
                        "WHERE user NOT LIKE 'mysql.%' ORDER BY user, host")
    if with_passwords:
        lines = ["-- MySQL accounts and grants, with password hashes. Kept on this server only.",
                 "-- Restore with: mysql < this file"]
    else:
        lines = ["-- MySQL grants, without passwords. Create each account below first, with a new",
                 "-- password (RESTORE.md), then run the file: mysql < this file"]
    for u in users:
        if with_passwords:
            sql = f"SET SESSION print_identified_with_as_hex=ON; SHOW CREATE USER {u}; SHOW GRANTS FOR {u};"
        else:
            lines.append(f"-- account {u}")
            sql = f"SHOW GRANTS FOR {u};"
        for row in mysql_query(sql):
            stmt = row.replace("CREATE USER", "CREATE USER IF NOT EXISTS", 1)
            if not with_passwords:
                stmt = AUTH_CLAUSE.sub("", stmt)
            lines.append(stmt.rstrip(";") + ";")
    text = ("\n".join(lines) + "\n").encode()
    p = subprocess.run(["zstd", "-q", "-6", "-f", "-o", out_path], input=text, capture_output=True)
    if p.returncode != 0:
        raise RuntimeError(f"zstd failed for users: {p.stderr.decode()[-300:]}")
    return hashlib.sha256(text).hexdigest()


def run_databases(state, snap_listing, stamp, stats, dry):
    log("Databases: dumping")
    try:
        dbs = [d for d in mysql_query("SHOW DATABASES")
               if d not in SYSTEM_DATABASES and not d.startswith(SCRATCH_PREFIX)]
    except Exception as e:  # noqa: BLE001
        stats["failed"].append(f"databases: {e}")
        log(f"  [FAIL] databases: {e}")
        return
    # _users holds the password hashes and stays here; _grants is the same
    # without them, and goes to the cloud.
    jobs = [(f"db:{d}", d) for d in dbs] + [("db:_users", None), ("db:_grants", None)]
    for key, db in jobs:
        label = db or key[len("db:"):]
        out = os.path.join(WORK_DIR, f"{label}.sql.zst")
        try:
            digest = dump_database(db, out) if db else dump_users(out, with_passwords=label == "_users")
            if label == "_users" or (db in PORTAL_DATABASES and not PORTAL_DATA_TO_CLOUD):
                keep_local(key, label, out, stamp, digest, state, stats, dry)
                continue
            if snapshot_unchanged(key, digest, state, snap_listing):
                stats["unchanged"] += 1
                log(f"  [same] {label}: unchanged since the last upload")
                continue
            target = f"snapshots/databases/{label}/{label}_{stamp}.sql.zst"
            if dry:
                log(f"  [would upload] {label} ({human(os.path.getsize(out))})")
                continue
            upload_snapshot(key, out, target, digest, state, stats)
        except Exception as e:  # noqa: BLE001
            stats["failed"].append(f"{key}: {e}")
            log(f"  [FAIL] {key}: {e}")
        finally:
            if os.path.exists(out):
                os.unlink(out)


def refresh_sysinfo():
    os.makedirs(SYSINFO_DIR, exist_ok=True)
    for fname, cmd in SYSINFO_COMMANDS.items():
        try:
            p = subprocess.run(["bash", "-c", cmd], capture_output=True, text=True, timeout=300)
            text = p.stdout + (f"\n# stderr:\n{p.stderr}" if p.returncode != 0 else "")
        except Exception as e:  # noqa: BLE001
            text = f"# failed: {e}\n"
        path = os.path.join(SYSINFO_DIR, fname)
        try:
            with open(path) as f:
                if f.read() == text:
                    continue  # unchanged: keep the mtime, so the fingerprint holds
        except FileNotFoundError:
            pass
        with open(path, "w") as f:
            f.write(text)


def run_system(state, snap_listing, stamp, stats, dry):
    log("System configuration: checking")
    out = os.path.join(WORK_DIR, "system.tar.zst")
    try:
        refresh_sysinfo()
        members = []
        for p in SYSTEM_PATHS:
            for m in sorted(glob.glob(p)):
                if os.path.lexists(m):
                    members.append(m.lstrip("/"))
        withheld = []
        entries, fp, nfiles, nbytes = scan("/", members, SYSTEM_EXCLUDE, SYSTEM_MAX_FILE, withheld)
        note_withheld("system", withheld, stats)
        if snapshot_unchanged("system", fp, state, snap_listing):
            stats["unchanged"] += 1
            log(f"  [same] system: unchanged ({nfiles} files)")
            return
        if dry:
            log(f"  [would upload] system ({nfiles} files, {human(nbytes)})")
            return
        listfile = write_list(entries, "system")
        with open(out, "wb") as f, tempfile.TemporaryFile() as err:
            tar = subprocess.Popen(tar_cmd("/", listfile), stdout=subprocess.PIPE, stderr=err)
            zst = subprocess.run(["zstd", "-q", "-6", "-T2", "-c"], stdin=tar.stdout, stdout=f)
            tar.stdout.close()
            rc = tar.wait()
            if rc not in (0, 1) or zst.returncode != 0:
                err.seek(0)
                raise RuntimeError(f"tar/zstd failed ({rc}/{zst.returncode}): {err.read().decode()[-400:]}")
        os.unlink(listfile)
        upload_snapshot("system", out, f"snapshots/system/system_{stamp}.tar.zst", fp, state, stats)
    except Exception as e:  # noqa: BLE001
        stats["failed"].append(f"system: {e}")
        log(f"  [FAIL] system: {e}")
    finally:
        if os.path.exists(out):
            os.unlink(out)


# ── Drive-side copies, guide, retention ──────────────────────────────────────

def run_drive_copies(stats, dry):
    # Read from the plain Drive and written through the crypt remote: rclone
    # downloads and re-encrypts what changed (the whole folder on the first run).
    log("Drive folders: copying into the encrypted backup")
    for src, dst in DRIVE_COPIES:
        p = rclone(["lsf", "--max-depth", "1", f"{BASE_REMOTE}:{src}"], check=False, timeout=300)
        if p.returncode != 0:
            log(f"  [skip] {src}: not on Drive yet (nothing trained there so far)")
            continue
        if dry:
            log(f"  [would copy] {BASE_REMOTE}:{src} -> {dst}")
            continue
        try:
            rclone(["copy", f"{BASE_REMOTE}:{src}", remote(dst), "--fast-list"], timeout=6 * 3600)
            log(f"  [ok]   {src} -> {dst}, encrypted")
        except Exception as e:  # noqa: BLE001
            stats["failed"].append(f"drive copy {src}: {e}")
            log(f"  [FAIL] {src}: {e}")


def upload_small(local, remote_path, state, key):
    """Upload a small file only when its content changed."""
    if not os.path.exists(local):
        return
    with open(local, "rb") as f:
        digest = hashlib.sha256(f.read()).hexdigest()
    if state["files"].get(key) == digest:
        return
    rclone(["copyto", local, remote(remote_path)], timeout=600)
    state["files"][key] = digest


STAMP_RE = re.compile(r"_(\d{4}-\d{2}-\d{2})_\d{6}\.")


def prune(snap_listing, today, dry):
    log("Retention: pruning")
    cutoff = today - dt.timedelta(days=HISTORY_DAYS)
    p = rclone(["lsf", "--dirs-only", remote("history")], check=False, timeout=600)
    for d in p.stdout.split():
        d = d.rstrip("/")
        try:
            day = dt.date.fromisoformat(d)
        except ValueError:
            continue
        if day < cutoff:
            log(f"  [prune] history/{d}")
            if not dry:
                rclone(["purge", remote(f"history/{d}")], check=False, timeout=3600)
    # Snapshots: everything from the last SNAPSHOT_DAILY_DAYS, then the first
    # of each month, and always the newest one of each kind.
    groups = {}
    for path in snap_listing:
        m = STAMP_RE.search(path)
        if m:
            groups.setdefault(os.path.dirname(path), []).append((m.group(1), path))
    daily_cutoff = today - dt.timedelta(days=SNAPSHOT_DAILY_DAYS)
    for _, items in groups.items():
        items.sort()
        newest = items[-1][1]
        first_of_month = {}
        for day, path in items:
            first_of_month.setdefault(day[:7], path)
        keep_monthly = set(first_of_month.values())
        for day, path in items:
            if path == newest or path in keep_monthly or dt.date.fromisoformat(day) >= daily_cutoff:
                continue
            log(f"  [prune] snapshots/{path}")
            if not dry:
                rclone(["deletefile", remote(f"snapshots/{path}")], check=False)


def prune_local_logs():
    cutoff = time.time() - LOG_DAYS * 86400
    for f in glob.glob(os.path.join(LOG_DIR, "*.log")):
        if os.path.getmtime(f) < cutoff:
            os.unlink(f)


def prune_local_copies(today):
    """Local-only dumps older than LOCAL_DAYS; the newest of each is always kept."""
    cutoff = today - dt.timedelta(days=LOCAL_DAYS)
    for folder in glob.glob(os.path.join(LOCAL_DIR, "databases", "*")):
        items = sorted((m.group(1), f) for f in glob.glob(os.path.join(folder, "*.sql.zst"))
                       if (m := STAMP_RE.search(os.path.basename(f))))
        for day, f in items[:-1]:
            if dt.date.fromisoformat(day) < cutoff:
                log(f"  [prune] local {os.path.relpath(f, LOCAL_DIR)}")
                os.unlink(f)


# ── Main ─────────────────────────────────────────────────────────────────────

def main():
    global _log_fh
    ap = argparse.ArgumentParser(description="Back up the server to Google Drive, encrypted.")
    ap.add_argument("--dry-run", action="store_true", help="report what would be uploaded")
    ap.add_argument("--only", action="append", default=[], help="unit prefix; db, system, drive select steps")
    args = ap.parse_args()

    for d in (STATE_DIR, WORK_DIR, LOG_DIR, LOCAL_DIR):
        os.makedirs(d, exist_ok=True)
    os.chmod(STATE_DIR, 0o700)
    os.chmod(LOCAL_DIR, 0o700)

    lock = open(os.path.join(STATE_DIR, "lock"), "w")
    try:
        fcntl.flock(lock, fcntl.LOCK_EX | fcntl.LOCK_NB)
    except BlockingIOError:
        print("another backup run is in progress; exiting", file=sys.stderr)
        return 0

    started = now()
    today = started.date()
    stamp = f"{started:%Y-%m-%d_%H%M%S}"
    log_path = os.path.join(LOG_DIR, f"{today}.log")
    _log_fh = open(log_path, "a")
    log(f"=== histo-backup start on {socket.gethostname()}{' (dry run)' if args.dry_run else ''} ===")

    stats = {"uploaded": [], "failed": [], "unchanged": 0, "bytes_uploaded": 0,
             "local_only": [], "withheld": 0}
    state = load_state()
    only = args.only
    steps = {"db", "system", "drive"}
    want = (lambda s: not only or s in only)
    archive_only = [o for o in only if o not in steps]
    cloud = False

    try:
        crypt_target = prepare_rclone_conf()
        cloud = True
        log(f"  [crypt] uploading through {REMOTE}: (stored encrypted in {crypt_target})"
            f"{'' if PORTAL_DATA_TO_CLOUD else '; portal data stays on this server'}")
        rclone(["mkdir", remote()], timeout=300)
        # Safety net: merge any same-named folders on Drive (they hide files
        # from listings), and drop byte-identical duplicate files. Run on the
        # folder under the crypt remote: encrypted names are stable, so
        # same-named folders still match there.
        if not args.dry_run:
            p = rclone(["dedupe", "--dedupe-mode", "skip", crypt_target], check=False, timeout=1800)
            if p.returncode != 0:
                log(f"  [warn] dedupe: {p.stderr.strip()[-300:]}")
        listing = remote_listing("current")
        snap_listing = remote_listing("snapshots")
        stale = [p for p in listing if p.endswith(".partial")]
        for p in stale:
            log(f"  [clean] leftover upload current/{p}")
            if not args.dry_run:
                rclone(["deletefile", remote(f"current/{p}")], check=False)

        if want("db"):
            run_databases(state, snap_listing, stamp, stats, args.dry_run)
        if want("system"):
            run_system(state, snap_listing, stamp, stats, args.dry_run)
        if not only or archive_only:
            run_archives(state, listing, today.isoformat(), stats, args.dry_run, archive_only)
        if want("drive"):
            run_drive_copies(stats, args.dry_run)
        if not args.dry_run and not only:
            prune(remote_listing("snapshots"), today, args.dry_run)
            prune_local_copies(today)
            upload_small(RESTORE_GUIDE, "RESTORE.md", state, "restore_guide")
    except Exception as e:  # noqa: BLE001
        stats["failed"].append(f"run aborted: {e}")
        log(f"[FAIL] run aborted: {e}\n{traceback.format_exc()}")

    finished = now()
    result = "ok" if not stats["failed"] else "failed"
    status = {
        "host": socket.gethostname(),
        "result": result,
        "dry_run": args.dry_run,
        "started_at": started.isoformat(timespec="seconds"),
        "finished_at": finished.isoformat(timespec="seconds"),
        "duration_seconds": int((finished - started).total_seconds()),
        "uploaded": stats["uploaded"],
        "uploaded_bytes": stats["bytes_uploaded"],
        "unchanged": stats["unchanged"],
        "failed": stats["failed"],
        "drive_folder": f"{REMOTE}:{ROOT}",
        "encrypted": True,
        "local_only": stats["local_only"],
        "withheld_credentials": stats["withheld"],
    }
    log(f"=== done: {result}; {len(stats['uploaded'])} uploaded ({human(stats['bytes_uploaded'])}), "
        f"{stats['unchanged']} unchanged, {len(stats['local_only'])} kept on the server only, "
        f"{stats['withheld']} credential files withheld, {len(stats['failed'])} failed, "
        f"{status['duration_seconds']}s ===")

    if not args.dry_run:
        try:
            save_state(state)
            last = os.path.join(STATE_DIR, "last-run.json")
            with open(last, "w") as f:
                json.dump(status, f, indent=1)
            if os.path.isdir(os.path.dirname(STATUS_FOR_APP)):
                shutil.copyfile(last, STATUS_FOR_APP)
                os.chmod(STATUS_FOR_APP, 0o644)
            manifest = os.path.join(STATE_DIR, "manifest.json")
            with open(manifest, "w") as f:
                json.dump({"generated_at": finished.isoformat(timespec="seconds"),
                           "restore": "tar --zstd -xpf <archive> -C <base>",
                           "remote": f"{REMOTE}:{ROOT}", "encrypted": True,
                           "archives": state["archives"], "snapshots": state["snapshots"],
                           "local": state["local"]},
                          f, indent=1, sort_keys=True)
            # Only ever through the crypt remote, and only once it was checked.
            if cloud:
                rclone(["copyto", last, remote("status/last-run.json")], check=False, timeout=600)
                rclone(["copyto", manifest, remote("status/manifest.json")], check=False, timeout=600)
                _log_fh.flush()
                rclone(["copyto", log_path, remote(f"logs/{today}.log")], check=False, timeout=600)
            save_state(state)
            prune_local_logs()
        except Exception as e:  # noqa: BLE001
            log(f"[warn] could not write status: {e}")
    return 0 if result == "ok" else 1


if __name__ == "__main__":
    sys.exit(main())
