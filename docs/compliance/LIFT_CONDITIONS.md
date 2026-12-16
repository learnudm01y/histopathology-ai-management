# P0-00: conditions for lifting the analysis block

| | |
|---|---|
| What P0-00 is | The portal refuses, unconditionally, to start an analysis, hand a slide to the main server, or read a remote result (`backend/app/Runtime/Analysis/OutboundAnalysisGate.php`: `denies()` returns `true`; no setting, environment value or admin switch changes it) |
| Source | Plan of 15 Dec 2026, section 5 (the seven conditions and their acceptance criteria) and section 8 (hand-over test) |
| Written | 16 Dec 2026, after the parallel run on branches: portal `nasr/p0fix`, `nasr/catalog`, `nasr/results`, `nasr/review`, `nasr/viewer`, `nasr/accounts`, `nasr/shell`; main server `nasr/server`, `nasr/ops` |
| State of those branches | Committed, tested by each lane, **not merged and not deployed**. Commit ids below are on those branches |

## Who decides, and how

- **Lifting is a joint decision**, not an engineering step. The plan names Nasrallah (technical director) and Adel (portal)
  jointly, after the seven conditions are proven, with management informed. Nasrallah now holds the portal repository, so
  **management confirms who co-signs** with him. Items that need a legal basis (condition 3, the consent texts) also need
  the lawyer's sign-off.
- **Not on local tests alone** (plan, section 5). Each condition below lists the evidence to produce on the real server.
- **Lifting is a reviewed code change** to `OutboundAnalysisGate`, merged and deployed like any other change, never a flag
  or environment value. The deploy script refuses to restart services if the test-only bypass can be autoloaded
  (`nasr/p0fix` 17b52a9).

## Summary

| # | Condition | Code in this run | Evidence still needed (people) | State |
|---|---|---|---|---|
| 1 | De-identification of label, metadata, file name and embedded images before anything is sent | `nasr/p0fix` eb9d6de, 029bdeb | Run on the server with a real scanner file carrying a test name; formats policy | Code done, evidence pending |
| 2 | No diagnosis leak to the engine | `nasr/server` 04d6eb4, 66625b9, a375b15; `nasr/p0fix` 0c37125 | Re-run the slide the doctor saw; show its prompt and folder | Code done, evidence pending |
| 3 | Processor and egress table that matches reality | `nasr/ops` docs/compliance; notices name Anthropic (`nasr/p0fix` a0ab6e1, `nasr/review` 72bcc68); backup fix proposed (`nasr/ops` deploy/backup) | Apply the backup fix; fill the TBDs; legal basis; Anthropic account terms | Written; reality does not match yet (clear backup still running) |
| 4 | No clinical data sent from the backend | `nasr/server` 66625b9; portal P0-D exact-body tests | Captured outgoing requests from the live test; production `.env` check | Code done, evidence pending |
| 5 | Isolation of server services and their paths | None on the server (no server access in this run) | The checklist below, run on the server | Not verified |
| 6 | Settle historic unconfirmed cases; fix the hand-over lock race | `nasr/p0fix` 0c37125 | Reconciliation of every historic case, by the queries below | Lock race fixed in code; reconciliation pending |
| 7 | Live end-to-end test on public slides, with a saved result and a log of outgoing requests | Building blocks only | The live test, then Dr. Ahmed's 10–20 sample test | Not started (needs 1–6) |

## 1. De-identification before anything is sent

**Acceptance.** A test slide with a name on its label and in its metadata comes out clean, with evidence.

**Done in code.**
- `nasr/p0fix` eb9d6de: `svs_tool.py` removes every associated image (label, macro, thumbnail and any other untiled
  image), blanks free-text TIFF tags and Aperio description fields, refuses formats it cannot clean (NDPI, Philips,
  Leica, Ventana, DICOM, generic TIFF) with a specific code, re-parses the result before it replaces the source, and
  writes a report (what was found and removed, never the values; SHA-256 and size before and after). The report is
  stored in the immutable `deidentification_reports` table, bound to the sealed storage object. OpenSlide verification
  rejects any associated image left. Tests put a patient name in the label, macro, thumbnail, description and TIFF text
  tags, for classic TIFF and BigTIFF.
- `nasr/p0fix` 029bdeb: an analysis cannot start without a current upload receipt and a de-identification report whose
  SHA-256 and size are exactly the sealed object's.
- File name: the hand-over copy is `handoff/DM-<ULID>/slide.svs`; the main server copies it as `slide.svs` outside the
  run folder the model can read (existing code). The model sees pyramid tiles only, never associated images.

**Remains (owner).** On the server, upload one real scanner file whose label and metadata carry a test name (ask the lab
for an Aperio SVS made for this). Keep: the `deidentification_reports` row, `openslide-show-properties` of the sealed copy
(no `aperio.User`, `Filename`, `Date`; no associated images), and a screenshot of the portal's upload state.
**Management.** Accept "SVS only" for the demo (other formats are refused) and the rule for text burned into the tissue
image, which no tool here detects: users are told (CONSENT_PROCESSORS.md, text C) and Dr. Ahmed screens the test set.

## 2. No diagnosis leak to the engine

**Acceptance.** A test with a slide named after its diagnosis: the diagnosis appears in nothing that is sent.

**Done in code.**
- `nasr/server` 04d6eb4: `V2_DIAGNOSE_LESSONS.md`, which names real slides with their recorded answers, left the prompts
  folder; a prompt variant can only be `v2_diagnose.md` or a file under `resources/prompts/experiments/`; a test fails if
  anything left in the prompts folder names a real slide or run.
- `nasr/server` 66625b9: age, sex, race and notes are "not provided" to the model unless `V2_SEND_CLINICAL_CONTEXT=true`,
  and then never for a portal run.
- `nasr/server` a375b15: the leak check refuses case details containing the case's recorded diagnosis (as a phrase and
  word by word), any disease or category name the archive knows, and diagnosis words and codes; a test runs a slide named
  after its diagnosis and shows the model receives exactly what a neutral slide's run receives.
- Portal: the file name never leaves (`nasr/p0fix` 0c37125 tests; P0-D tests compare the whole request body).

This answers the doctor's question (plan, section 3, item 2: file name, metadata, instructions or skill file):
none of them reaches the model now.

**Remains (owner).** On the server: run the slide the doctor saw (and one research slide renamed after its diagnosis)
through V2; keep `SELECT prompt FROM v2_diagnoses WHERE id = …`, `ls -R` of the run folder, and the first lines of
`claude_calls.jsonl`; confirm `grep V2_SEND_CLINICAL_CONTEXT .env` prints nothing or `false`.

## 3. Processor and egress policy that matches reality

**Acceptance.** A written table of what leaves, to which service, for what purpose, matching what is actually sent.

**Done in code.**
- `docs/compliance/EGRESS_POLICY.md` (`nasr/ops`): every flow of both systems, with data, destination, purpose, trigger,
  basis, retention, status and code location; Anthropic named as processor.
- `docs/compliance/CONSENT_PROCESSORS.md` (`nasr/ops`): the processor wording, English and Arabic.
- Notices in code name the main server and Anthropic: upload acknowledgement v2 (`nasr/p0fix` a0ab6e1), clinical-use
  acknowledgement (`nasr/review` 72bcc68).
- `deploy/backup/` (`nasr/ops`): the fix for flow F9 (proposal, not applied).

**Why it does not match reality yet.** Flow F9, the nightly backup, still uploads everything in the clear, portal data
and credentials included (EGRESS_POLICY.md F9). Also open: public Drive links on uploaded slides (F8a), the Drive token on
RunPod pods (F11), the RunPod key in a URL (F10), and published privacy statements (EGRESS_POLICY.md §5).

**Remains.**
- Owner: apply `deploy/backup/RUNBOOK.md` steps 2–8 (encrypted backup, delete the clear copies, rotate credentials);
  read the production `.env` files for the mailer and the Claude login and fill those TBDs; F8a, F10, F11 decisions.
- Management and lawyer: legal basis per flow, transfer out of KSA, retention periods, the Anthropic account (personal
  subscription today; commercial terms with a DPA proposed), the portal's privacy notice (EGRESS_POLICY.md §6).
- "Matches reality" is shown by condition 7's outgoing request log.

## 4. No clinical data sent from the backend

**Acceptance.** Inspection of the actual outgoing requests.

**Done in code.**
- Portal: the request to the main server is exactly `{reference, slide_path, organ, stain}` (stain is required since
  2026-12-16: without one the portal sends nothing and the main server answers 422 `STAIN_REQUIRED`) (P0-D tests compare the
  whole body with synthetic age, sex, race and notes in the input). The portal collects no clinical fields for analysis.
- Main server: `nasr/server` 66625b9 (above). The type check never had clinical fields.
- Backups: under the proposal, databases holding clinical fields (`histo_training`) leave only encrypted with the
  owner's key; the portal database does not leave.

**Remains (owner).** During condition 7, keep for one analysis: the portal's outgoing request body (Laravel HTTP client
log or the `demo_remote_jobs.request_json` row), the main server's `v2_diagnoses.prompt` and `claude_calls.jsonl`, and
the CLI transcript, showing "not provided" for age, sex, race and notes. **Management:** whether research runs may ever
send clinical fields; until it decides, `V2_SEND_CLINICAL_CONTEXT` stays unset.

## 5. Isolation of server services and paths

**Acceptance.** Each service reaches only what it needs.

**Done in code.** Nothing on the server in this run (no access). Existing: the portal publishes hand-over copies with
modes 02750/0640 and checks them; the V2 worker's Claude session is confined to the run folder (`--restricted`,
path-scoped tool list, `V2_SANDBOX`, every tool call recorded and checked); the proposed backup runs with `UMask=0077`
and keeps credentials and portal data off the cloud.

**Remains (owner): run on the server and keep the output.**

```bash
ps -eo user:20,cmd | grep -E 'php-fpm|artisan (queue|horizon)|next|node .*server|claude' | grep -v grep
# The portal (API, queue, Next.js) and the main server (php-fpm pool, V2 workers) run as different users.
P=<portal user>; M=www-data                       # fill in from the ps output
namei -l /var/www/histopathology-demo/backend/storage/app/handoff
getfacl -p /var/www/histopathology-demo/backend/storage/app/handoff
sudo -u $M test -w /var/www/histopathology-demo/backend/storage/app/handoff && echo "LEAK: main server can write the hand-over folder"
sudo -u $M test -r /var/www/histopathology-demo/backend/.env && echo "LEAK: main server can read the portal .env"
sudo -u $M ls /var/www/histopathology-demo/backend/storage/app/private >/dev/null 2>&1 && echo "LEAK: main server can read portal uploads"
sudo -u $P test -r /var/www/html/histopathology-ai-management/.env && echo "LEAK: portal can read the main server .env"
sudo -u $P ls /var/lib/histo-claude >/dev/null 2>&1 && echo "LEAK: portal can read the Claude home"
mysql -e "SELECT user, host FROM mysql.user"; mysql -e "SHOW GRANTS FOR '<portal db user>'@'localhost'"
# Each app's DB user has grants on its own database only; no app uses root.
```

Fix what prints `LEAK`; if both apps run as `www-data`, give the portal its own user and PHP-FPM pool first.

## 6. Historic unconfirmed cases and the hand-over lock race

**Acceptance.** No stuck or duplicate slides.

**Done in code.**
- `nasr/p0fix` 0c37125: a second publisher of the same slide waits up to 30 s for the lock, then backs off without failing
  the analysis or raising a false integrity alert (`SlideHandoffBusy`); tested with a real second process. A submission
  is claimed by one worker atomically; a send that timed out or got a 5xx is never sent again, only probed read-only,
  then settled as `REMOTE_OUTCOME_UNCERTAIN` with the evidence and the hand-over copy kept. A migration marks historic
  sends without an answer as unconfirmed.
- Main server: a reference creates at most one run (unique key; a repeated submit returns the existing run).

**Remains (owner): reconcile every historic case**, with the gate still closed.

```sql
-- Portal database (histopathology_demo): every analysis and its remote job
SELECT s.public_uid, s.status, s.created_at, j.status AS remote_status, j.attempts, j.started_at
FROM demo_sessions s LEFT JOIN demo_remote_jobs j ON j.session_id = s.id ORDER BY s.created_at;
-- Main server database: what actually arrived from the portal
SELECT external_ref, status, created_at, finished_at FROM v2_diagnoses WHERE origin = 'portal' ORDER BY created_at;
SELECT external_ref, COUNT(*) FROM v2_diagnoses WHERE origin = 'portal' GROUP BY external_ref HAVING COUNT(*) > 1;  -- must be empty
```

For each portal reference: on the main server → it was processed (and its images went to Anthropic): record it in the
egress record and settle the portal case from the remote outcome; not on the main server → it never arrived: settle it
locally as failed. Then list `/var/www/histopathology-demo/backend/storage/app/handoff/` and remove hand-over copies
of settled cases. If the `php artisan analyses:reconcile` command referenced by `nasr/p0fix` is merged, use it for the
portal side.

## 7. Live end-to-end test on public slides

**Acceptance.** A complete analysis, a saved result, and a log of the outgoing requests.

**Done in code.** Nothing live: the block stays closed by design. The parts it will exercise are built: capability
contract and availability (`nasr/server` 14d209b, `nasr/catalog`), result state, single confidence, timings and engine
version in every result (`nasr/server` 66458f0, `nasr/results`), doctor review and report (`nasr/review`), viewer
(`nasr/viewer`), backup with weekly restore test (`nasr/ops`).

**Remains.**
1. **Owner**, after conditions 1–6 are signed: on a staging copy of the portal (test accounts only) pointed at the main
   server, with a test-only commit that opens the gate (never merged to the production branch), upload three public
   slides (TCGA, one per supported organ in the capability contract) through the UI and run them to the end. Keep:
   - the outgoing destinations during the run on both sides, e.g.
     `tcpdump -nn -i any 'tcp[tcpflags] & tcp-syn != 0 and dst port 443' -w /root/live-test.pcap`, resolved afterwards
     (expected: the main server's own host from the portal; Anthropic's API host from the main server; nothing else);
   - the portal request bodies and the main server prompt, `claude_calls.jsonl` and transcript (conditions 2 and 4);
   - the saved result in the portal and its timeline (received, started, finished, available).
2. **Dr. Ahmed: the hand-over test** (plan, section 8). 10–20 samples he approves in advance: healthy and diseased, from
   every supported organ, plus one or two of poor quality or unsupported to test the error messages. File names are
   random numbers; the true diagnosis is kept in a separate file outside the system and compared only after the results
   are saved. For each sample record: upload time, analysis time, result, his review, any error. Cover the 18 tests of
   DOC-02 (page 16).
3. **Management and the co-signer:** the joint decision to lift, on the evidence of 1–7, then the reviewed change to
   `OutboundAnalysisGate` for production.
