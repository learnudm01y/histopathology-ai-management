#!/usr/bin/env python3
"""End-to-end test of histo_backup.py and restore_test.py, in a throwaway container.

Builds a fake server with the real paths (the site, the portal, the Claude
home, TLS and SSH keys, two databases, a legacy unencrypted backup), points
the "gdrive" remote at a local folder (/drive) with a real rclone crypt remote
over it, runs the backup and the restore test, and checks what reached
"Drive". MariaDB stands in for MySQL; two small shims drop the MySQL-only
options the tool uses. Never run this on a real server: it writes to /etc,
/root and /var.

  docker build -t histo-backup-e2e deploy/backup/tests
  docker run --rm -v "$PWD/deploy/backup:/src:ro" histo-backup-e2e
"""

import glob
import json
import os
import shutil
import subprocess
import sys
import time

SRC = "/src"
LIB = "/usr/local/lib/histo-backup"
APP = "/var/www/html/histopathology-ai-management"
DEMO = "/var/www/histopathology-demo"
CLAUDE = "/var/lib/histo-claude"
DRIVE = "/drive"
ENC = f"{DRIVE}/HISTO_SERVER_BACKUP_ENC"
LEGACY = f"{DRIVE}/HISTO_SERVER_BACKUP"
STATE = "/var/lib/histo-backup"
LOCAL = "/var/backups/histo-backup"
CONF = f"{STATE}/rclone.conf"
CRYPT_CONF = "/etc/histo-backup/crypt.conf"
RUN1 = "-var-www-html-histopathology-ai-management-storage-app-v2-diagnose-1"
RUN2 = "-var-www-html-histopathology-ai-management-storage-app-v2-diagnose-2"

passed, failed = [], []


def check(cond, what):
    (passed if cond else failed).append(what)
    print(("  PASS  " if cond else "  FAIL  ") + what, flush=True)


def sh(cmd, check_rc=True, inp=None):
    p = subprocess.run(cmd, shell=True, capture_output=True, text=True, input=inp)
    if check_rc and p.returncode != 0:
        raise SystemExit(f"command failed ({p.returncode}): {cmd}\n{p.stdout}\n{p.stderr}")
    return p


def write(path, text, mode=None):
    os.makedirs(os.path.dirname(path), exist_ok=True)
    with open(path, "w") as f:
        f.write(text)
    if mode is not None:
        os.chmod(path, mode)


def sql(statement, db=""):
    return sh(f"mariadb -N -B {db}", inp=statement).stdout


def backup(*args):
    return sh(f"python3 {LIB}/histo_backup.py {' '.join(args)}", check_rc=False)


def last_run():
    with open(f"{STATE}/last-run.json") as f:
        return json.load(f)


def crypt_ls():
    p = sh(f"rclone --config {CONF} lsf -R --files-only histo-crypt:HISTO_SERVER_BACKUP", check_rc=False)
    return set(p.stdout.split("\n")) - {""}


def raw_files(root=ENC):
    return [os.path.join(r, n) for r, _, ns in os.walk(root) for n in ns]


def fetch_and_extract(remote_path, into):
    os.makedirs(into, exist_ok=True)
    local = os.path.join(into, "x.tar.zst")
    sh(f"rclone --config {CONF} copyto 'histo-crypt:HISTO_SERVER_BACKUP/{remote_path}' {local}")
    sh(f"tar --zstd -xf {local} -C {into}")
    os.unlink(local)
    return {os.path.relpath(os.path.join(r, n), into) for r, ds, ns in os.walk(into) for n in ns + ds}


# ── The fake server ──────────────────────────────────────────────────────────

def install():
    os.makedirs(LIB, exist_ok=True)
    for f in ("histo_backup.py", "restore_test.py", "RESTORE.md"):
        shutil.copy(f"{SRC}/{f}", f"{LIB}/{f}")
    # MariaDB has no --set-gtid-purged and no print_identified_with_as_hex.
    write("/usr/local/bin/mysqldump", "#!/usr/bin/env python3\nimport os, sys\n"
          "a = [x for x in sys.argv[1:] if not x.startswith('--set-gtid-purged')]\n"
          "os.execv('/usr/bin/mariadb-dump', ['mariadb-dump'] + a)\n", 0o755)
    write("/usr/local/bin/mysql", "#!/usr/bin/env python3\nimport os, sys\n"
          "a = [x.replace('SET SESSION print_identified_with_as_hex=ON;', '') for x in sys.argv[1:]]\n"
          "os.execv('/usr/bin/mariadb', ['mariadb'] + a)\n", 0o755)


def start_mariadb():
    os.makedirs("/run/mysqld", exist_ok=True)
    sh("chown mysql:mysql /run/mysqld")
    sh("mariadb-install-db --user=mysql --datadir=/var/lib/mysql --skip-test-db >/dev/null")
    subprocess.Popen("mariadbd --user=mysql --datadir=/var/lib/mysql --skip-networking "
                     "--socket=/run/mysqld/mysqld.sock >/tmp/mariadb.log 2>&1", shell=True)
    for _ in range(60):
        if sh("mariadb -e 'SELECT 1'", check_rc=False).returncode == 0:
            return
        time.sleep(1)
    raise SystemExit("MariaDB did not start")


def make_data():
    sql("""
CREATE DATABASE histo_training;
USE histo_training;
CREATE TABLE v2_diagnoses (id INT PRIMARY KEY, origin VARCHAR(20), organ VARCHAR(50), age INT, sex VARCHAR(10));
INSERT INTO v2_diagnoses VALUES (1, 'admin', 'Breast', 61, 'female'), (2, 'portal', 'Breast', NULL, NULL);
CREATE TABLE audit (id INT AUTO_INCREMENT PRIMARY KEY, note VARCHAR(50));
CREATE TABLE cache (k VARCHAR(50) PRIMARY KEY, v TEXT);
INSERT INTO cache VALUES ('a', 'transient');
CREATE TABLE sessions (id VARCHAR(50) PRIMARY KEY);
CREATE TRIGGER v2_ai AFTER INSERT ON v2_diagnoses FOR EACH ROW INSERT INTO audit (note) VALUES ('row');
CREATE EVENT purge_cache ON SCHEDULE EVERY 1 DAY DO DELETE FROM cache;
CREATE DATABASE histopathology_demo;
CREATE TABLE histopathology_demo.users (id INT PRIMARY KEY, name VARCHAR(50), email VARCHAR(80));
INSERT INTO histopathology_demo.users VALUES (1, 'Portal User', 'user@example.test');
CREATE USER 'appuser'@'localhost' IDENTIFIED BY 'app-secret-pw';
GRANT ALL PRIVILEGES ON histo_training.* TO 'appuser'@'localhost';
""")


def make_files():
    write(f"{APP}/.env", "APP_KEY=base64:SECRET-APP-KEY\n")
    write(f"{APP}/.env.example", "APP_KEY=\n")
    write(f"{APP}/app/Services/X.php", "<?php // site code\n")
    write(f"{APP}/storage/app/rclone.conf", f"[gdrive]\ntype = alias\nremote = {DRIVE}\n")
    write(f"{APP}/storage/oauth-private.key", "PRIVATE\n")
    write(f"{APP}/storage/app/samples/note.txt", "sample file\n")
    write(f"{APP}/storage/logs/laravel.log", "log line\n")
    for run in ("1", "2", "2.attempt1"):
        write(f"{APP}/storage/app/v2_diagnose/{run}/result.json", "{}\n")
    write(f"{CLAUDE}/.claude/.credentials.json", '{"token": "SECRET"}\n')
    write(f"{CLAUDE}/.claude.json", '{"oauthAccount": {}}\n')
    write(f"{CLAUDE}/.claude/settings.json", "{}\n")
    write(f"{CLAUDE}/.claude/projects/{RUN1}/a.jsonl", "{}\n")
    write(f"{CLAUDE}/.claude/projects/{RUN2}/b.jsonl", '{"image": "portal tile"}\n')
    write(f"{CLAUDE}/.claude/projects/{RUN2}-typecheck-r1/c.jsonl", "{}\n")
    write(f"{DEMO}/backend/.env", "DB_PASSWORD=portal-secret\n")
    write(f"{DEMO}/frontend/.env.local", "NEXT_PUBLIC_X=1\n")
    write(f"{DEMO}/backend/app/Portal.php", "<?php // portal code\n")
    write(f"{DEMO}/backend/storage/app/private/uploads/u1/slide.svs", "PORTAL-SLIDE-BYTES\n")
    write(f"{DEMO}/backend/storage/app/handoff/DM-1/slide.svs", "PORTAL-SLIDE-COPY\n")
    write(f"{DEMO}/backend/storage/logs/laravel.log", "portal log\n")
    write("/etc/letsencrypt/live/example/privkey.pem", "TLS PRIVATE\n")
    write("/etc/letsencrypt/live/example/fullchain.pem", "TLS CERT\n")
    write("/etc/letsencrypt/keys/0000_key-certbot.pem", "TLS PRIVATE\n")
    write("/root/.ssh/id_ed25519", "SSH PRIVATE\n", 0o600)
    write("/root/.ssh/id_ed25519.pub", "ssh-ed25519 AAAA\n")
    write("/root/.ssh/authorized_keys", "ssh-ed25519 AAAA\n")
    write("/root/.bash_history", "mysql -p'typed-secret'\n")
    write("/root/.config/rclone/rclone.conf", "[x]\n")
    write(f"{DRIVE}/training/run_1/ckpt.pt", "weights\n")
    # What the old tool left: a plain folder on Drive and a state without "remote".
    write(f"{LEGACY}/current/app/code.tar.zst", "old plain archive\n")
    write(f"{STATE}/state.json", json.dumps({"archives": {"app/code": {"md5": "x", "archive_size": 1}},
                                             "snapshots": {}, "files": {"restore_guide": "x"}}))


def make_crypt(folder="HISTO_SERVER_BACKUP_ENC"):
    p1 = sh("rclone obscure 'owner-password-one'").stdout.strip()
    p2 = sh("rclone obscure 'owner-password-two'").stdout.strip()
    write(CRYPT_CONF, f"[histo-crypt]\ntype = crypt\nremote = gdrive:{folder}\nfilename_encryption = standard\n"
                      f"directory_name_encryption = true\npassword = {p1}\npassword2 = {p2}\n", 0o600)


# ── The checks ───────────────────────────────────────────────────────────────

def main():
    sys.path.insert(0, SRC)
    import histo_backup as hb

    install()
    start_mariadb()
    make_data()
    make_files()
    os.makedirs("/etc/histo-backup", mode=0o700, exist_ok=True)

    print("1. without the crypt remote nothing is uploaded")
    p = backup()
    check(p.returncode == 1, "the run fails")
    check("is missing" in json.dumps(last_run()["failed"]), "last-run.json says the crypt remote is missing")
    check(not os.path.exists(ENC) or not raw_files(), "nothing was written to Drive")
    check(not os.path.exists(CONF), "no run config is left behind")
    make_crypt("HISTO_SERVER_BACKUP/encrypted")
    p = backup()
    check(p.returncode == 1 and "old unencrypted folder" in p.stdout, "a crypt remote inside the old plain folder is refused")
    make_crypt()

    print("2. dry run")
    p = backup("--dry-run")
    check(p.returncode == 0, "the dry run succeeds")
    check(not raw_files(), "the dry run uploads nothing")
    check("[would keep locally] histopathology_demo" in p.stdout, "the portal database would stay local")

    print("3. first encrypted run")
    p = backup()
    print(p.stdout[-3000:])
    lr = last_run()
    check(p.returncode == 0 and lr["result"] == "ok", "the run succeeds")
    check(os.path.exists(f"{STATE}/state.json.previous"), "the plain backup's state was set aside")
    files = raw_files()
    check(len(files) > 10, f"files reached Drive ({len(files)})")
    magic = all(open(f, "rb").read(8) == b"RCLONE\x00\x00" for f in files)
    check(magic, "every file on Drive is rclone-crypt ciphertext")
    names = " ".join(os.path.relpath(f, ENC) for f in files)
    check(not any(w in names for w in ("current", "snapshots", "tar.zst", "histo_training", "RESTORE")),
          "no plaintext name is visible on Drive")
    blob = b"".join(open(f, "rb").read() for f in files)
    check(b"portal" not in blob.lower() and b"SECRET" not in blob, "no plaintext content is visible on Drive")

    ls = crypt_ls()
    for want in ("current/app/code.tar.zst", "current/app/storage.tar.zst", "current/app/v2_diagnose/1.tar.zst",
                 f"current/claude/projects/{RUN1}.tar.zst", "current/claude/home.tar.zst",
                 "current/demo/code.tar.zst", "drive-copies/training/run_1/ckpt.pt",
                 "status/manifest.json", "status/last-run.json", "RESTORE.md"):
        check(want in ls, f"uploaded: {want}")
    check(any(x.startswith("snapshots/databases/histo_training/") for x in ls), "uploaded: histo_training dump")
    check(any(x.startswith("snapshots/databases/_grants/") for x in ls), "uploaded: grants without passwords")
    check(any(x.startswith("snapshots/system/") for x in ls), "uploaded: system snapshot")
    for banned in ("histopathology_demo", "_users/", "demo/storage", "demo/private", "v2_diagnose/2",
                   RUN2):
        check(not any(banned in x for x in ls), f"not uploaded: {banned}")
    check(sorted(lr["local_only"])[:2] == ["app/v2_diagnose/2", "app/v2_diagnose/2.attempt1"],
          "the portal's V2 runs are reported local-only")
    check(lr["withheld_credentials"] >= 8, f"credential files withheld: {lr['withheld_credentials']}")

    for label in ("histopathology_demo", "_users"):
        dumps = glob.glob(f"{LOCAL}/databases/{label}/*.sql.zst")
        check(len(dumps) == 1 and (os.stat(dumps[0]).st_mode & 0o777) == 0o600,
              f"{label} kept on the server only, mode 600")
    check((os.stat(LOCAL).st_mode & 0o777) == 0o700, "the local folder is root only")

    print("4. what is inside the encrypted archives")
    secret_paths = []
    for unit, must in (("app/code", ".env.example"), ("app/storage", "app/samples/note.txt"),
                       ("claude/home", ".claude/settings.json"), ("demo/code", "backend/app/Portal.php")):
        got = fetch_and_extract(f"current/{unit}.tar.zst", f"/tmp/x/{unit}")
        check(must in got, f"{unit} holds {must}")
        secret_paths += [g for g in got if hb.is_secret(g)]
    sysname = next(x for x in ls if x.startswith("snapshots/system/"))
    got = fetch_and_extract(sysname, "/tmp/x/system")
    for must in ("root/.ssh/id_ed25519.pub", "root/.ssh/authorized_keys", "etc/letsencrypt/live/example/fullchain.pem"):
        check(must in got, f"system holds {must}")
    for gone in ("root/.ssh/id_ed25519", "etc/letsencrypt/live/example/privkey.pem", "root/.bash_history",
                 "etc/letsencrypt/keys/0000_key-certbot.pem", "root/.config/rclone/rclone.conf"):
        check(gone not in got, f"system does not hold {gone}")
    secret_paths += [g for g in got if hb.is_secret(g)]
    check(not secret_paths, f"no credential in any archive {secret_paths[:5]}")
    grants = next(x for x in ls if x.startswith("snapshots/databases/_grants/"))
    sh(f"rclone --config {CONF} copyto 'histo-crypt:HISTO_SERVER_BACKUP/{grants}' /tmp/g.sql.zst")
    text = sh("zstd -dc /tmp/g.sql.zst").stdout
    check("GRANT ALL PRIVILEGES ON `histo_training`.* TO `appuser`@`localhost`" in text, "grants are kept")
    check("IDENTIFIED" not in text and "PASSWORD" not in text,
          "no password hash in the grants on Drive")
    users = glob.glob(f"{LOCAL}/databases/_users/*.sql.zst")[0]
    check("IDENTIFIED" in sh(f"zstd -dc {users}").stdout, "the local accounts dump keeps the hashes")

    print("5. second run: nothing changed, nothing uploaded")
    before = len(raw_files())
    p = backup()
    check(p.returncode == 0 and last_run()["uploaded"] == [], "an unchanged server uploads nothing")
    check(len(raw_files()) == before, "no file was added (the day's log and status are replaced)")

    print("6. a changed file re-uploads its unit, the old archive goes to history")
    write(f"{APP}/app/Services/X.php", "<?php // site code, changed\n")
    p = backup()
    check(last_run()["uploaded"] == ["app/code"], f"only app/code was uploaded: {last_run()['uploaded']}")
    check(any(x.startswith("history/") and x.endswith("app/code.tar.zst") for x in crypt_ls()),
          "the replaced archive is in history/")

    print("7. restore test")
    p = sh(f"python3 {LIB}/restore_test.py --archives all --keep", check_rc=False)
    print(p.stdout[-2500:])
    with open(f"{STATE}/restore-test.json") as f:
        report = json.load(f)
    check(p.returncode == 0 and report["result"] == "ok", "the restore test passes")
    kinds = {(i["kind"], i["name"]) for i in report["items"]}
    for want in (("database", "histo_training"), ("database", "_grants"), ("system", "system"),
                 ("archive", "app/code"), ("local database", "histopathology_demo"), ("local database", "_users")):
        check(want in kinds, f"restore test checked {want}")
    tr = next(i for i in report["items"] if i["name"] == "histo_training")
    check(tr["tables"] == 4 and tr["rows"] == 2, f"histo_training restored with its tables and rows ({tr})")
    status = sql("SELECT status FROM information_schema.events WHERE event_schema='restore_test_histo_training'")
    check(status.strip() == "DISABLED", "the restored event is disabled")
    check(sql("SELECT COUNT(*) FROM histo_training.audit").strip() == "0", "the live database was not touched")
    p = backup("--only", "db")
    check(p.returncode == 0 and "restore_test" not in p.stdout, "scratch databases are never backed up")
    for s in ("restore_test_histo_training", "restore_test_histopathology_demo"):
        sql(f"DROP DATABASE `{s}`")
    p = sh(f"python3 {LIB}/restore_test.py --sample 1", check_rc=False)
    check(p.returncode == 0, "the default restore test passes and cleans up")
    left = sql("SHOW DATABASES LIKE 'restore\\_test\\_%'").strip()
    check(left == "", "no scratch database is left")

    print("8. a damaged file on Drive is caught by the restore test")
    enc = sh(f"rclone --config {CONF} cryptdecode --reverse histo-crypt: HISTO_SERVER_BACKUP/current/app/code.tar.zst"
             ).stdout.split()[-1]
    raw = os.path.join(ENC, enc)
    data = bytearray(open(raw, "rb").read())
    data[100] ^= 0xFF
    open(raw, "wb").write(bytes(data))
    p = sh(f"python3 {LIB}/restore_test.py --archives app/code --sample 0", check_rc=False)
    with open(f"{STATE}/restore-test.json") as f:
        item = next(i for i in json.load(f)["items"] if i["name"] == "app/code")
    check(p.returncode == 1 and item["result"] == "failed", f"the damaged archive fails: {item.get('error', '')[:120]}")

    print("9. the portal runs cannot be listed: every V2 run stays on the server")
    sql("RENAME TABLE histo_training.v2_diagnoses TO histo_training.v2_renamed")
    write(f"{APP}/storage/app/v2_diagnose/1/new.json", "{}\n")
    p = backup()
    lr = last_run()
    check(lr["result"] == "failed" and "app/v2_diagnose/1" in lr["local_only"], "runs are held back and the run is failed")
    sql("RENAME TABLE histo_training.v2_renamed TO histo_training.v2_diagnoses")

    print("10. the old plain folder is left for the owner")
    check(os.path.exists(f"{LEGACY}/current/app/code.tar.zst"), "the legacy folder is untouched")

    print(f"\n{len(passed)} passed, {len(failed)} failed")
    for f in failed:
        print("  FAILED: " + f)
    return 1 if failed else 0


if __name__ == "__main__":
    sys.exit(main())
