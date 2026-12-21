# Storage maintenance

This task runs at 05:00 UTC. It takes the existing backup lock without waiting.
It reads the existing backup catalog, never uploads data and never deletes a remote object.
The session cleanup applies only to a host with the current gdrive catalog format.
If this host switches to an encrypted backend, stop the timer before migration and update the read-back adapter.

* Only archived diagnosis session directories older than seven days are eligible. Check the entire local manifest, require a unique same-size Drive object with the recorded MD5, download and compare the complete tar archive against the originals, check open files and verify the frozen directory again before retirement. Unknown files, links or changes prevent removal.
* Keep the two newest retired Next builds next to the live portal. Recognize them by the retired directory naming scheme, BUILD_ID and server directory. Strip only disposable webpack pack files from those rollback builds. Never remove the live build.
* If a session must be resumed, stop the timer and use the recorded archive in /var/lib/hcma-storage/retired.jsonl to restore it to a private scratch directory. Inspect the extracted files and permissions before moving the project back. Never overwrite a new session. Recovery after a failed freeze starts with the holding directories in /var/lib/hcma-storage.
* Review journalctl -u hcma-storage and the admin console warning below 15 GiB. For a preview run guard.py without --apply. To suspend maintenance, disable the timer. A running job should finish before a manual restore.

The service does not touch slides, clinical evidence, database rows, reports, model weights or active viewer assets.
