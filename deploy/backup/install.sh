#!/usr/bin/env bash
# Install (or update) the daily encrypted Google Drive backup and its weekly
# restore test on the server. Run as root from the folder holding
# histo_backup.py, restore_test.py, the unit files, RESTORE.md and RUNBOOK.md.
# The encrypted remote must exist first (RUNBOOK.md, step 2); without it this
# stops, and the backup itself would refuse to upload anything.
set -euo pipefail
cd "$(dirname "$0")"

CRYPT=/etc/histo-backup/crypt.conf
if [ ! -s "$CRYPT" ] || ! grep -q '^type *= *crypt' "$CRYPT"; then
    echo "No encrypted remote in $CRYPT: create it first (RUNBOOK.md, step 2). Nothing installed." >&2
    exit 1
fi
chmod 700 /etc/histo-backup
chmod 600 "$CRYPT"
install -d -m 700 /var/backups/histo-backup

install -d -m 755 /usr/local/lib/histo-backup
install -m 755 histo_backup.py /usr/local/lib/histo-backup/histo_backup.py
install -m 755 restore_test.py /usr/local/lib/histo-backup/restore_test.py
install -m 644 RESTORE.md      /usr/local/lib/histo-backup/RESTORE.md
install -m 644 RUNBOOK.md      /usr/local/lib/histo-backup/RUNBOOK.md
# Keep the installer and units beside the tool, so the system snapshot holds
# everything needed to reinstall the backup on a rebuilt server.
install -m 755 install.sh /usr/local/lib/histo-backup/install.sh
for unit in histo-backup.service histo-backup.timer \
            histo-backup-restore-test.service histo-backup-restore-test.timer; do
    install -m 644 "$unit" "/usr/local/lib/histo-backup/$unit"
    install -m 644 "$unit" "/etc/systemd/system/$unit"
done
ln -sf /usr/local/lib/histo-backup/histo_backup.py /usr/local/sbin/histo-backup
ln -sf /usr/local/lib/histo-backup/restore_test.py /usr/local/sbin/histo-backup-restore-test

python3 -m py_compile /usr/local/lib/histo-backup/histo_backup.py /usr/local/lib/histo-backup/restore_test.py
systemctl daemon-reload
systemctl enable --now histo-backup.timer histo-backup-restore-test.timer
systemctl list-timers 'histo-backup*' --no-pager
