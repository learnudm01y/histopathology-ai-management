#!/usr/bin/env bash
# Install (or update) the daily Google Drive backup on the server. Run as root
# from the folder holding histo_backup.py, the unit files and RESTORE.md.
set -euo pipefail
cd "$(dirname "$0")"

install -d -m 755 /usr/local/lib/histo-backup
install -m 755 histo_backup.py /usr/local/lib/histo-backup/histo_backup.py
install -m 644 RESTORE.md      /usr/local/lib/histo-backup/RESTORE.md
# Keep the installer and units beside the tool, so the system snapshot holds
# everything needed to reinstall the backup on a rebuilt server.
install -m 755 install.sh            /usr/local/lib/histo-backup/install.sh
install -m 644 histo-backup.service  /usr/local/lib/histo-backup/histo-backup.service
install -m 644 histo-backup.timer    /usr/local/lib/histo-backup/histo-backup.timer
install -m 644 histo-backup.service /etc/systemd/system/histo-backup.service
install -m 644 histo-backup.timer   /etc/systemd/system/histo-backup.timer
ln -sf /usr/local/lib/histo-backup/histo_backup.py /usr/local/sbin/histo-backup

python3 -m py_compile /usr/local/lib/histo-backup/histo_backup.py
systemctl daemon-reload
systemctl enable --now histo-backup.timer
systemctl list-timers histo-backup.timer --no-pager
