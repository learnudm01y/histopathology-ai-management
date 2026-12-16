# Encrypted backup: runbook for the owner

Status: **proposal, not applied.** Nothing in this folder is on the server until you run step 3.
Every command below is run by you, as root, on the main server. Nobody else needs the passwords you create in step 2.

## Why

Today the daily backup (`/usr/local/lib/histo-backup/histo_backup.py`, timer at 01:30 UTC) uploads to
`gdrive:HISTO_SERVER_BACKUP` **in the clear**: every database (the portal's `histopathology_demo`, and
`histo_training` with age, sex, race and diagnosis), the portal's uploaded slides and results, every V2
run folder and Claude transcript, both `.env` files, SSH private keys, TLS private keys, the Drive login and
the worker's Claude login. That breaks the portal's promise that nothing leaves without approval, and it
puts every credential of both systems in a third-party account.

The new version (this folder):

| What | Where it goes now |
|---|---|
| Everything else (code, research, models, main-server databases, system config, V2 runs of admin/research analyses) | Google Drive, **encrypted on the server** through the rclone crypt remote `histo-crypt` (contents and names). Google stores ciphertext only. |
| Credentials: `.env*`, SSH and TLS private keys, `rclone.conf`, Claude login (`.credentials.json`, `.claude.json`), shell histories, MySQL password hashes | **Nowhere.** Withheld from every archive; each run logs how many files it withheld. A restore issues new ones (RESTORE.md, step 6). |
| Portal data: DB `histopathology_demo`, `backend/storage` (uploads, results, hand-over copies, logs), V2 runs and Claude transcripts of runs the portal started | **Stays on the server** while `PORTAL_DATA_TO_CLOUD = False`. The portal DB is kept as dated dumps in `/var/backups/histo-backup` (14 days). |
| MySQL accounts with password hashes (`_users`) | Server only (`/var/backups/histo-backup`). The cloud gets `_grants`, without passwords. |

The script refuses to run without the crypt remote, so a misconfiguration stops the backup instead of
uploading in the clear. `restore_test.py` restores the newest copies weekly and fails loudly if anything is
missing, damaged, or contains a credential.

## 0. Before you start

```bash
rclone version | head -1          # needs v1.60 or newer (md5sum --download, crypt upload checks)
cat /var/lib/histo-backup/last-run.json | python3 -m json.tool | head -20   # current backup healthy?
df -h /var /var/tmp               # room for the local portal dumps and the restore test
```

The files arrive on the server with the main-server repository (after this branch is merged and pulled):
`/var/www/html/histopathology-ai-management/deploy/backup/`. Read `histo_backup.py`'s header first; the
`PORTAL_DATA_TO_CLOUD`, `PORTAL_DATABASES` and `SECRET_*` lists at the top are the policy.

## 1. Pick the moment

Do steps 2 to 5 in one sitting, outside 01:15–03:00 UTC (the backup's window). After step 3 the timer
runs the new script; without step 2 it would fail (safely) every night.

## 2. Create the encrypted remote with your own passwords

```bash
install -d -m 700 /etc/histo-backup
rclone --config /etc/histo-backup/crypt.conf config
```

Answer the dialogue exactly like this:

| rclone asks | You answer |
|---|---|
| `n) New remote` | `n` |
| `name>` | `histo-crypt` |
| `Storage>` | `crypt` |
| `remote>` | `gdrive:HISTO_SERVER_BACKUP_ENC` (a **new** folder; the script refuses the old `HISTO_SERVER_BACKUP`) |
| `filename_encryption>` | `standard` |
| `directory_name_encryption>` | `true` |
| `Password or pass phrase for encryption` | `g` (generate), strength `256`, then `y` to use it |
| `Password or pass phrase for salt` | `g` (generate), strength `256`, then `y` to use it |
| `Edit advanced config?` | `n` |
| `Keep this "histo-crypt" remote?` | `y`, then `q` |

```bash
chmod 600 /etc/histo-backup/crypt.conf
grep -E '^(type|remote|filename_encryption|directory_name_encryption)' /etc/histo-backup/crypt.conf
```

**Write both generated passwords down now**, the plain ones rclone printed on screen, not the scrambled
lines in the file: once in the company password manager, once on paper in a safe. Without them the backup
cannot be read by anyone, including you. The lines in `crypt.conf` are only obscured, not encrypted
(`rclone reveal` turns them back), so this file never leaves the server, is never pasted into a chat or a
ticket, and is not in any backup (`SECRET_PATHS`). Put the two `APP_KEY` values (main server and portal)
in the same password-manager entry: they are not in the backup either, and without them encrypted DB
columns cannot be read after a rebuild.

## 3. Install

```bash
cd /var/www/html/histopathology-ai-management/deploy/backup
python3 -m unittest discover -s tests          # 17 tests, no root effects
bash install.sh
```

`install.sh` stops if `crypt.conf` is missing. It installs `histo_backup.py`, `restore_test.py`, the units,
`RESTORE.md` and this file into `/usr/local/lib/histo-backup`, links `histo-backup` and
`histo-backup-restore-test` into `/usr/local/sbin`, and enables `histo-backup.timer` (daily 01:30 UTC)
and `histo-backup-restore-test.timer` (Sundays 05:00 UTC).

## 4. Dry run

```bash
histo-backup --dry-run | tee /root/backup-dry-run.txt
grep -E '\[crypt\]|\[withheld\]|\[local-only\]|would keep locally' /root/backup-dry-run.txt
grep -E 'would upload (demo/storage|demo/private)' /root/backup-dry-run.txt    # must print nothing
```

Expect: one `[crypt] uploading through histo-crypt: (stored encrypted in gdrive:HISTO_SERVER_BACKUP_ENC)`
line; `[withheld]` lines for `app/code` (`.env`), `app/storage` (`app/rclone.conf`), `claude/home`
(`.credentials.json`, `.claude.json`), `demo/code` (`backend/.env`, ...), `system` (private keys);
`[would keep locally] histopathology_demo` and `_users`; `[local-only]` for `demo/storage`, every
`demo/private/...` folder and every portal V2 run. If `portal runs could not be listed` appears, stop and
check MySQL: the script then holds every V2 run back.

## 5. Switch: the first encrypted run

The first run uploads everything again (now encrypted): hours, like the very first backup.

```bash
systemctl start --no-block histo-backup
journalctl -fu histo-backup                # Ctrl-C to stop watching; the run continues
python3 -m json.tool /var/lib/histo-backup/last-run.json   # when done: "result": "ok", "encrypted": true
```

The old `state.json` is kept as `state.json.previous`. The old Drive folder is not touched.

## 6. Verify

```bash
C="--config /var/lib/histo-backup/rclone.conf"
rclone $C lsf gdrive:HISTO_SERVER_BACKUP_ENC | head            # scrambled names only
rclone $C lsf histo-crypt:HISTO_SERVER_BACKUP                  # current/ history/ snapshots/ status/ ...
rclone $C lsf -R histo-crypt:HISTO_SERVER_BACKUP \
  | grep -E 'demo/(storage|private)|histopathology_demo|/_users/'   # must print nothing
histo-backup-restore-test                                       # "restore test done: ok"
python3 -m json.tool /var/lib/histo-backup/restore-test.json | grep -E '"(result|name)"'
```

Once, when `/var/tmp` has room for the largest archive: `histo-backup-restore-test --archives all`.

Prove the paper copy works (types the passwords without echo; nothing lands in shell history):

```bash
read -rs P1; read -rs P2
cp /var/www/html/histopathology-ai-management/storage/app/rclone.conf /root/paper-test.conf
chmod 600 /root/paper-test.conf
rclone --config /root/paper-test.conf config create papertest crypt \
  remote=gdrive:HISTO_SERVER_BACKUP_ENC password="$P1" password2="$P2" --obscure >/dev/null
rclone --config /root/paper-test.conf lsf papertest:HISTO_SERVER_BACKUP/status   # lists last-run.json ...
shred -u /root/paper-test.conf; unset P1 P2
```

Repeat the `last-run.json` check after the next two nightly runs before step 8.

## 7. The portal data's off-server copy (decision needed)

Until management decides, the portal has **no off-server backup**: if the VPS is lost, portal accounts,
demo requests, consent receipts and the uploaded slides are lost (the uploaders still hold their
originals). Options, for management and the lawyer:

1. **Keep it on the server only** (now). Optionally pull the local dumps to a company machine with an
   encrypted disk: `rsync -a root@<server>:/var/backups/histo-backup/ /path/on/encrypted/disk/`.
2. **Encrypted cloud copy**: set `PORTAL_DATA_TO_CLOUD = True` in `histo_backup.py`, re-run `install.sh`.
   Portal data then goes through the same crypt remote; Google holds ciphertext only, but it is still a
   transfer to a storage provider and must be named in the egress table and the portal's notice
   (`docs/compliance/EGRESS_POLICY.md`, flow F3).

## 8. The unencrypted copies already on Drive

`gdrive:HISTO_SERVER_BACKUP` holds months of clear copies of everything listed under "Why". Also, the old
tool's retention moved replaced files to the **Drive trash**, where copies may still sit.

Only after steps 5 and 6 have passed on two nightly runs:

```bash
C="--config /var/lib/histo-backup/rclone.conf"
rclone $C size gdrive:HISTO_SERVER_BACKUP > /root/legacy-backup-size-$(date +%F).txt
rclone $C lsf -R gdrive:HISTO_SERVER_BACKUP > /root/legacy-backup-inventory-$(date +%F).txt
chmod 600 /root/legacy-backup-*.txt          # names only; keep them as the record of what was exposed
```

Then, in the Drive web interface (signed in as the account owner):

1. Folder `HISTO_SERVER_BACKUP` → Share: it must be "Restricted", owner only. Note anyone it was shared
   with, and any "anyone with the link" setting, before removing them: that is an exposure to report.
2. `https://myaccount.google.com/permissions`: list the third-party apps with Drive access; remove any
   you do not recognise. `https://myaccount.google.com/notifications`: recent security events.
3. Write down who knows the Google account's password and second factor.

Delete the clear copies permanently (irreversible; it bypasses the trash):

```bash
rclone $C purge --drive-use-trash=false gdrive:HISTO_SERVER_BACKUP
rclone $C lsf gdrive: | grep -x 'HISTO_SERVER_BACKUP/' || echo "deleted"
```

Then in Drive → Trash, search `HISTO_SERVER_BACKUP` and delete forever what the old retention put there.
(`rclone cleanup gdrive:` empties the whole account's trash, everything in it, so only use it if nothing
else in the trash is needed.)

### Rotate what was in those copies

They held working credentials in the clear. Rotate them; how urgently depends on what step 8.1–8.3 found
(if the folder was ever shared or the account was ever accessed by someone else: today).

| Credential | How |
|---|---|
| `APP_KEY` of the main server and of the portal | `php artisan key:generate --show`; put the old key in `APP_PREVIOUS_KEYS` so encrypted values and sessions still read; store the new key in the password manager |
| MySQL passwords of both apps | `ALTER USER ... IDENTIFIED BY '<new>'`, update both `.env`, `php artisan config:cache`, restart workers |
| `DEMO_PORTAL_TOKEN` (main server) and the portal's stored Main Server credential | new token in the main server's `.env`; enter the same in the portal admin (Main Server configuration) |
| RunPod API key and the pods' `servers_names.api_key` | RunPod console → API keys; update `.env` and Settings → Servers |
| Google Drive login of the site (`storage/app/rclone.conf`) | revoke rclone at `myaccount.google.com/permissions`, then `rclone config reconnect gdrive:` with the site's config; also rebuild the `RCLONE_CONFIG_BASE64` used on RunPod pods |
| SSH private keys (root and users), any GitHub deploy keys | `ssh-keygen -t ed25519`, replace in `authorized_keys` / GitHub, delete the old |
| SSH host keys | `rm /etc/ssh/ssh_host_*; dpkg-reconfigure openssh-server`; tell admins the new fingerprint |
| TLS private key | `certbot renew --force-renewal` (issues a new key), `systemctl reload nginx` |
| Worker's Claude login (`/var/lib/histo-claude`) | log out and in again as the worker user; sign out other sessions in the Claude account settings |
| Mail, Hugging Face or other tokens in either `.env` | regenerate at the provider |

## 9. If something goes wrong

- The run fails: `journalctl -u histo-backup -n 200`, `last-run.json` → `failed`. Nothing was uploaded in
  the clear: the script has no plain upload path.
- Never "fix" by reinstalling the old script: it uploads in the clear again. To pause, run
  `systemctl disable --now histo-backup.timer`, fix, then `systemctl enable --now histo-backup.timer`.
- The restore test fails on one archive (`failed to authenticate decrypted block`): that file on Drive is
  damaged; delete it so the next run uploads it again:
  `rclone $C deletefile histo-crypt:HISTO_SERVER_BACKUP/current/<unit>.tar.zst`.
- Lost passwords: the encrypted backup is unreadable. Create a new crypt remote (step 2, a new folder),
  run step 5 again, and delete the old encrypted folder.

## 10. Routine

| When | What |
|---|---|
| Daily, automatic | `histo-backup.timer` 01:30 UTC; result in `last-run.json` and the site's `backup-status.json` |
| Weekly, automatic | `histo-backup-restore-test.timer` Sunday 05:00 UTC; result in `restore-test.json` |
| Monthly, you | read both JSON files; `histo-backup-restore-test --archives all` when there is room |
| On any change to what the server stores | update `ARCHIVES`, `SECRET_*`, `PORTAL_*` and `docs/compliance/EGRESS_POLICY.md` together |

## Tested

- `python -m unittest discover -s deploy/backup/tests`: 17 tests (secrets filter, portal classification,
  crypt checks, grants without passwords, dump rewriting, every upload through `histo-crypt:`).
- `deploy/backup/tests/e2e.py` in a throwaway container with real rclone crypt over a local folder and
  MariaDB: 74 checks (refuses without crypt; ciphertext only on "Drive"; nothing of the portal uploaded;
  no credential in any archive; second run uploads nothing; restore test passes; a damaged file is caught;
  portal-run lookup failure holds runs back). Not run on the real server or against real Google Drive.
