# Data egress policy and register

| | |
|---|---|
| Systems | HCMA AI demo portal (`hcma-ai`: Laravel API + Next.js) and HCMA main server (`histopathology-ai-management`, Laravel, runs Model C) |
| Required by | P0-00 lift condition 3 ("what leaves, to which service, for what purpose: a written table that matches what is actually sent"), plan of 15 Dec 2026, section 5 |
| Written | 16 Dec 2026, from the code of both repositories (main server `0f4ffa9` plus branch `nasr/server`; portal `c1a3f69` plus the `nasr/*` branches of this run) and the backup tool installed on the server |
| Owner | Nasrallah (technical director). Legal basis and retention: **management and lawyer** (marked TBD) |
| Status | Draft for sign-off. Not legal advice. Facts marked "verify" could not be checked from the code |

## 1. Policy

1. **Nothing leaves either system unless it is a row in section 4.** A new destination, a new kind of data on an existing
   flow, or a change of provider is added here, with its code location, before the change is deployed.
2. **Portal data** (users' slides, results, accounts, demo requests) leaves the portal only through flows F1 to F3, and only
   once P0-00 is lifted. Today all three are blocked in code.
3. **Clinical fields** (age, sex, race, notes) are never sent by the portal and never sent by the main server to the model,
   unless the main server's `V2_SEND_CLINICAL_CONTEXT` is turned on, and then only for admin research runs on public-archive
   slides (flow F5). The portal never collects them for analysis.
4. **Credentials never leave in a backup**, encrypted or not (flow F9 as proposed).
5. **Anthropic is a processor of slide images.** Every notice that covers analysis names it (CONSENT_PROCESSORS.md).
6. Data leaves encrypted in transit (HTTPS/TLS) on every flow below; at rest it is encrypted at the recipient only where the
   row says so.
7. This table is re-checked against the code whenever a P0-00 lift condition is re-assessed, and at least every three months.

## 2. Who receives data

| Recipient | Role | Flows | Contract / DPA | Location |
|---|---|---|---|---|
| **HCMA main server** (operated by HCMA AI) | Internal system of the same controller; runs Model C | F1–F3 | Internal | Same VPS as the portal (verify host and provider: Hostinger per the plan's account list) |
| **Anthropic, PBC** (Claude models, through the Claude Code CLI) | **Processor**: reads slide images and the prompt, returns coordinates and text | F5, F6, F7, F15 | **TBD**. Today the worker is logged in to a *personal* Claude subscription (plan §3 item 5), which runs under Anthropic's consumer terms, not a DPA. A processor relationship needs commercial terms (API key or Team/Enterprise) with Anthropic's DPA. Management/lawyer | USA (verify Anthropic's processing regions) |
| **Google** (Google Drive of the HCMA AI account) | Storage provider | F8, F9 | Google account terms; DPA TBD (consumer Gmail vs Workspace: verify which account owns the Drive) | Multi-region (verify) |
| **RunPod** | GPU compute for research training and feature extraction | F10, F11 | TBD | Varies by pod (verify) |
| **Email provider** of the portal (`MAIL_MAILER`) | Sends account invitations | F4 | TBD | TBD (production mailer not visible in the repository) |
| **NCI Genomic Data Commons** | Source of public research data; we send only public identifiers | F12 | Open-access data terms | USA |
| **CDNs** (cdnjs/Cloudflare, jsDelivr, Bunny Fonts) | Serve viewer scripts and fonts to staff browsers | F13 | None | Global |
| **GitHub** | Source-code hosting (personal accounts today) | F16 | GitHub terms | USA |
| **VPS hosting provider** | Holds everything at rest | all | TBD | TBD |

## 3. Data categories

| Code | Data | Personal data? |
|---|---|---|
| D1 | Portal slide images after sanitising (label and macro images removed, TIFF text tags blanked, file renamed `slide.svs` under an opaque reference) | Potentially (tissue images; residual identifiers burned into the tissue area are not detected) |
| D2 | Public research slides (TCGA, BRACS, GTEx, CPTAC ...) and their tiles, crops, features | De-identified public data |
| D3 | Clinical fields: age, sex, race, notes (main server: from GDC for public cases, or typed by an admin) | Yes (health data) |
| D4 | Diagnosis labels and recorded diagnoses | Health data when linked to a person |
| D5 | Portal accounts and demo requests: name, email, institution, title, use case, country; per analysis session the visitor's email, IP address, user agent and original file name (`demo_sessions`); consent receipts; audit events | Yes |
| D6 | Credentials: `.env`, API tokens, SSH/TLS private keys, Drive token, Claude login, DB password hashes | Security-critical |
| D7 | Analysis results: diagnosis code and text, regions, heat map and region images | Health data when linked |
| D8 | Operational identifiers: references (`DM-...`), run ids, sample ids, paths | Pseudonymous |

## 4. The register

Status values: **BLOCKED** (refused in code today), **ACTIVE**, **ACTIVE – NON-COMPLIANT** (running and breaking this policy),
**PROPOSED** (code written, not deployed), **NONE** (checked: no such flow).

| ID | Flow | Data | Status |
|---|---|---|---|
| F1 | Portal → main server API: analysis start (`POST /api/v1/demo/analyses`) | D8 + organ, stain | BLOCKED (P0-00) |
| F2 | Portal → main server: the slide file through the shared hand-over folder | D1 | BLOCKED (P0-00) |
| F3 | Portal → main server API: status, result and result images (requests out, results in) | D8 | BLOCKED (P0-00) |
| F3a | Portal → main server API: health, taxonomy, capabilities (read-only) | none beyond the token | ACTIVE |
| F4 | Portal → email provider: account invitations | D5 (name, email) | ACTIVE (mailer TBD) |
| F5 | Main server → Anthropic: diagnosis reading (Claude Code CLI) | D1/D2 images, organ, stain; D3 only behind a flag | ACTIVE for admin research runs; portal runs blocked upstream (F1/F2) |
| F6 | Main server → Anthropic: breast type check (second reading) | crops of D1/D2 | ACTIVE (same as F5) |
| F7 | Main server → Anthropic: CLI housekeeping (login token refresh) | account token | ACTIVE |
| F8 | Main server → Google Drive: research slide storage, tiles, features, checkpoints | D2, D4 (in paths), D8 | ACTIVE |
| F8a | Main server → Google Drive: "anyone with the link" sharing on uploaded slides | D2 | ACTIVE (verify) |
| F9 | Server backup → Google Drive | today: D1–D8 in the clear | ACTIVE – NON-COMPLIANT; fix PROPOSED |
| F10 | Main server → RunPod API (pod control) | RunPod API key, pod ids | ACTIVE |
| F11 | Main server → RunPod pods (GPU jobs), pods ↔ Google Drive | D2, D4, D8, Drive token on the pod | ACTIVE |
| F12 | Main server → NCI GDC API and downloads | public identifiers | ACTIVE |
| F13 | Staff browsers → CDNs (admin pages) | IP, page URL as referrer | ACTIVE |
| F14 | Main server email | – | NONE |
| F14a | Portal browser app → third parties | – | NONE |
| F14b | Main server tile server | – (binds 127.0.0.1) | NONE |
| F15 | People using AI assistants (Claude Code) on the server or on laptops | whatever is opened | ACTIVE (policy only) |
| F16 | Source code → GitHub | code, prompts, public ids | ACTIVE |

### F1. Portal → main server: analysis start

| | |
|---|---|
| Destination | Main server API `POST {MAIN_SERVER_URL}/api/v1/demo/analyses`, Bearer token, HTTPS, host allow-list `HCMA_MAIN_SERVER_ALLOWED_HOSTS` (`ai.histopathology.cloud`) |
| Data sent | Exactly `{reference, slide_path, organ, stain?}`: reference `DM-<ULID>`, path `…/handoff/DM-<ULID>/slide.svs`, organ key, stain if set |
| Not sent | File name, user id, name, email, age, sex, race, notes, any request field (P0-D tests compare the whole JSON body) |
| Purpose | Ask Model C to analyse one sanitised slide |
| Trigger | A user starts an analysis; the orchestrator submits once. A timed-out or 5xx send is never re-sent; it is probed read-only and then settled as uncertain (`nasr/p0fix` 0c37125) |
| Legal / consent basis | TBD (management/lawyer). Facts: upload acknowledgement v2 (`2026-12-16.v2`, `nasr/p0fix` a0ab6e1) and clinical-use acknowledgement v1 (`nasr/review` 72bcc68) name the HCMA main server and Anthropic, research use only |
| Retention | Main server: `v2_diagnoses` row (origin `portal`, `external_ref`), no deletion today: TBD |
| Status | **BLOCKED**: `OutboundAnalysisGate::denies()` returns `true` unconditionally; `MainServerApiClient::submitAnalysis()` calls `assertAllowed('submission')` first |
| Code | portal `backend/app/Services/MainServer/MainServerApiClient.php` `submitAnalysis()` (lines 239–263); `backend/app/Runtime/Analysis/OutboundAnalysisGate.php` lines 19–31; main server `app/Http/Controllers/Api/V1/DemoPortalController.php` `store()`, `app/Services/DemoPortal/DemoAnalyses.php` `submit()` |

### F2. Portal → main server: the slide file

| | |
|---|---|
| Destination | Main server workers read an independent copy from the portal's hand-over folder on the same host (`HCMA_SLIDE_HANDOFF_DIR`, default `/var/www/histopathology-demo/backend/storage/app/handoff`; main server `DEMO_PORTAL_SLIDE_ROOTS`). Not a network transfer |
| Data sent | D1: the sanitised, sealed, hash-verified copy. `svs_tool.py sanitize` removes the label and macro images and blanks TIFF text tags (`aperio.User`, `Filename`, `Date`, `Time`, `ImageID`, `ScanScope ID` and free text) |
| Not sent | Original file name (the copy is `slide.svs` under the reference), label and macro photographs |
| Purpose | The slide Model C reads |
| Trigger | Same as F1 |
| Legal / consent basis | As F1 |
| Retention | Main server: copy into `storage/app/v2_slides` for the run (removed after), prepared tiles in `storage/app/v2_prepared` (LRU, 10 GB cap), **view images and crops kept in the run folder `storage/app/v2_diagnose/<id>` indefinitely**, transcripts kept indefinitely (F5). TBD |
| Status | **BLOCKED**: `SlideHandoff::prepare()` calls `assertAllowed('handoff')` before copying |
| Code | portal `backend/app/Runtime/Analysis/SlideHandoff.php` `prepare()`; `backend/app/Runtime/Upload/svs_tool.py` `sanitize()`; main server `DemoAnalyses::slide()` (path must sit under a hand-over root) |
| Open | Identifiers burned into the tissue area are not detected (lift condition 1). Isolation of the folder between the two service users is not verified (lift condition 5) |

### F3. Portal → main server: status and result reads

| | |
|---|---|
| Destination | `GET /api/v1/demo/analyses/{ref}`, `/result`, `/files/{name}` |
| Data sent | The reference only. Results come back (D7): diagnosis code/label, confidence, summary, findings, regions, overview/heat-map/region images, and since `nasr/server` 66458f0 `result_state`, timings, engine versions |
| Purpose | Show the user the result |
| Legal / consent basis | As F1 |
| Retention | Portal: result stored once, hash-checked on every read (`nasr/results` 732aa3a); TBD period |
| Status | **BLOCKED**: `analysisStatus()`, `analysisResult()`, `downloadAnalysisFile()` call `assertAllowed('observation.*')` |
| Code | portal `MainServerApiClient.php` lines 266–374; main server `DemoPortalController` `show()`, `result()`, `file()`. Vendor and tool names are replaced by "Model C" in text bound for the portal (`DemoAnalyses::clean()`) |

### F3a. Portal → main server: health, taxonomy, capabilities

| | |
|---|---|
| Data sent | Bearer token; optional organ filter and `include_inactive` |
| Purpose | Catalog of organs/stains; Model C capability contract (`GET /api/v1/demo-portal/capabilities`, `nasr/server` 14d209b, read by `nasr/catalog` d64348f) |
| Status | ACTIVE. No personal data |
| Code | portal `MainServerApiClient` `publicHealth()`, `authenticatedHealth()`, `getTaxonomy()`, `getOrgans()`, `getStains()`, `getReference()`, `resolveTaxonomy()`, `demoHealth()`, capabilities client (`nasr/catalog`); `backend/app/Runtime/Outbox/Handlers/MainServerHealthCheckHandler.php` line 35 |

### F4. Portal → email provider: invitations

| | |
|---|---|
| Destination | The mailer in the portal's production `.env` (`MAIL_MAILER`, `MAIL_HOST`): **TBD, read it on the server**. Repository default: `log` (nothing sent) |
| Data sent | Recipient email, name, invitation kind, invitation public reference |
| Purpose | Tell an approved requester their account exists |
| Trigger | Admin approves a demo request / creates a demo user (outbox event) |
| Legal / consent basis | TBD. Requesters submit the request-demo form (D5); the portal has **no privacy notice page** today |
| Retention | At the provider: TBD |
| Status | ACTIVE (provider TBD) |
| Code | portal `backend/app/Runtime/Outbox/Handlers/DemoInvitationNotificationHandler.php` line 44; `backend/app/Mail/DemoInvitationMail.php`; `backend/config/mail.php` |

### F5. Main server → Anthropic: diagnosis reading

| | |
|---|---|
| Destination | Anthropic API, through the Claude Code CLI run headless by the V2 worker (`claude -p`, model `V2_CLAUDE_MODEL`, default `claude-opus-5-5`), logged in under `V2_CLAUDE_HOME` (`/var/lib/histo-claude`) |
| Data sent | (a) The prompt (`resources/prompts/v2_diagnose.md` filled in): organ, stain, slide width/height, tile counts and size, coverage, helper paths. Age, sex, race and notes are sent as "not provided" unless `V2_SEND_CLINICAL_CONTEXT=true`, and even then only for an admin run on a sample filed under an imported public case, never for a portal run, an upload or a slide given by path (`nasr/server` 66625b9). (b) Every image the model opens with its Read tool in the run folder: tile view images (1000 px, about 1 µm/px), contact sheets, the labelled overview, zoom and survey crops cut at full resolution. (c) Helper outputs (JSON) and the model's own earlier turns (repair rounds) |
| Not sent | The slide file itself and its name (kept outside the run folder as `slide.svs`), SVS label and macro images (the tiler reads pyramid levels only), user identity, the portal reference. Case details that name the diagnosis are refused before the call (`blindingLeaks()`, `nasr/server` a375b15). Web tools are disallowed (`--disallowedTools WebFetch WebSearch`), file tools are confined to the run folder (`--restricted`, path-scoped allow-list) |
| Purpose | Research reading of one slide: regions, diagnosis code, written findings |
| Trigger | A V2 run: admin "Diagnose" page, `php artisan v2:prepare` / `v2:evaluate`, or a portal submission (blocked at F1) |
| Legal / consent basis | **TBD (management/lawyer)**: (1) the account: personal subscription (consumer terms) vs commercial terms with a DPA; (2) cross-border transfer from KSA; (3) for public datasets, the dataset terms; (4) for portal slides, the v2 notices (CONSENT_PROCESSORS.md) |
| Retention | At Anthropic: governed by the account's terms. Anthropic's published consumer terms (2025) keep chats for 5 years when the account allows model training and 30 days when it does not; commercial terms do not train on inputs by default and offer zero data retention only by agreement. **Verify the current terms and the account's "help improve Claude" setting** (plan §3 item 5). On the server: run folder images and `claude_calls.jsonl` (indefinite), `v2_diagnoses.prompt` and `raw_output` (indefinite), CLI session transcripts with the images in `/var/lib/histo-claude/.claude/projects` (indefinite); all of it was also in the clear backup (F9) |
| Status | **ACTIVE** for admin research runs. Portal runs cannot reach it while F1/F2 are blocked |
| Code | main server `app/Services/V2DiagnoseRunner.php`: `sendsClinicalContext()`, `buildPrompt()`, `claudeCommand()`, `claude()` (env `CLAUDE_CODE_DISABLE_NONESSENTIAL_TRAFFIC=1`), `blindingLeaks()`; `app/Jobs/RunV2Diagnosis.php`; `config/v2_diagnose.php` keys `claude`, `clinical_context`; admin pre-fill of clinical fields from GDC: `app/Http/Controllers/Admin/V2DiagnoseController.php` (lines 359–380 on `0f4ffa9`) |

### F6. Main server → Anthropic: breast type check

| | |
|---|---|
| Data sent | 40x and 20x crops of the invasive tumour only, and a fixed prompt (`resources/prompts/v2_type_check.md`: no organ, stain or clinical fields), to three independent sessions |
| Trigger | A breast run read as IDC, ILC or mixed (`V2_TYPE_CHECK`, on by default) |
| Basis, retention, status | As F5 |
| Code | `V2DiagnoseRunner::typeCheck()` |

### F7. Main server → Anthropic: CLI housekeeping

| | |
|---|---|
| Data sent | OAuth token refresh for the worker's Claude login. Telemetry, error reporting and auto-update are switched off for runs by `CLAUDE_CODE_DISABLE_NONESSENTIAL_TRAFFIC=1` |
| Status | ACTIVE |
| Code | `V2DiagnoseRunner::claude()` and `typeCheck()` (the `$env` arrays) |

### F8. Main server → Google Drive: research storage

| | |
|---|---|
| Destination | The HCMA AI Google Drive through rclone (`GDRIVE_RCLONE_CONFIG`, remote `GDRIVE_REMOTE_NAME`), folder `samples/` and its trees; optional FUSE mount `WSI_GDRIVE_MOUNT` |
| Data sent | D2 research slides uploaded by admins (file, Drive link or bulk TCGA folders), patch archives, feature files and model checkpoints; Drive paths carry data source, organ, diagnosis group and case id (D4, D8) |
| Not sent | Portal slides (portal runs read the local hand-over copy, never Drive) |
| Purpose | Storage of the research archive |
| Legal / consent basis | TBD (dataset terms for public data; Google as storage provider) |
| Retention | Until deleted by an admin (`DeleteWsiFromDriveJob`, `DeleteOperationArtifactsJob`) |
| Status | ACTIVE |
| Code | `app/Services/GoogleDriveService.php`; `app/Jobs/ProcessSampleUpload.php`, `UploadWsiToDriveJob.php` (line 68), `PatchExtractionJob.php` (line 54), `DeleteWsiFromDriveJob.php`; `V2DiagnoseRunner::rcloneCopy()` (line 455) |

### F8a. Google Drive: public links on uploaded slides

| | |
|---|---|
| Data | Every slide added by Drive link or bulk folder gets a share link stored in `samples.storage_link` |
| What happens | `GoogleDriveService::getShareableLink()` runs `rclone link`; on a Drive remote rclone implements this by granting "anyone with the link" read access to the file |
| Status | ACTIVE (verify one file's sharing dialog on Drive) |
| Code | `app/Jobs/ProcessSampleUpload.php` lines 119 and 177; `app/Services/GoogleDriveService.php` line 162 |
| Decision | Owner: stop creating public links (store the file id instead) and remove existing "anyone with the link" grants. Public-dataset slides are low risk; any non-public slide uploaded this way is exposed |

### F9. Server backup → Google Drive

| | |
|---|---|
| Destination | `gdrive:HISTO_SERVER_BACKUP`, daily at 01:30 UTC (+ up to 10 min), `histo-backup.timer` |
| Data sent today | **Everything, in the clear**: every database (portal `histopathology_demo` with D5; `histo_training` and the main server DB with D3/D4), MySQL accounts with password hashes, the portal's uploads and results (12 SVS slides, 7.4 GB) and hand-over copies, every V2 run folder and Claude transcript (portal runs included), both `.env` files, SSH private keys, TLS private keys, the Drive token, root's and the worker's Claude logins and sessions, shell histories |
| Purpose | Disaster recovery |
| Legal / consent basis | None for portal data: it **breaks the portal's promise that nothing leaves without approval** while P0-00 blocks analysis |
| Retention | 90 days of replaced archives, database snapshots daily for 45 days then monthly forever; deleted files go to the Drive trash |
| Status | **ACTIVE – NON-COMPLIANT** |
| Fix | **PROPOSED** on branch `nasr/ops` (`deploy/backup/`, not applied): everything through an rclone crypt remote with the owner's passwords (Google holds ciphertext only); credentials withheld from every archive; portal database, storage, uploads, results and portal-run V2 folders and transcripts kept on the server only while `PORTAL_DATA_TO_CLOUD = False`; MySQL hashes local only; weekly restore test. Then delete the clear copies and rotate the credentials they held (deploy/backup/RUNBOOK.md, steps 2–8) |
| Code | live copy: `deploy/backup/histo_backup.py` at commit `bc832c8`; proposal: same file at `nasr/ops` HEAD, `restore_test.py`, `RUNBOOK.md` |

### F10. Main server → RunPod API

| | |
|---|---|
| Destination | `https://api.runpod.io/graphql` |
| Data sent | RunPod API key (**in the URL query string**, where proxies and logs can keep it: move it to a header), pod ids, GPU count |
| Purpose | List, start and stop GPU pods |
| Status | ACTIVE. No case data |
| Code | `app/Services/RunPodService.php` lines 16 and 188–195; `app/Services/PodLifecycle.php` |

### F11. Main server → RunPod pods (research GPU jobs)

| | |
|---|---|
| Destination | Pods at `https://<pod>-<port>.proxy.runpod.net` (`servers_names.api_url`, per-operation `pod_endpoint`) |
| Data sent | Job payloads: sample id, slide file name (public archive names), Drive input/output paths (source, organ, diagnosis group, case id), labels and label maps, training parameters; `/health` probes. The pods then download patch archives and features from Drive and write results back, **using the HCMA Drive token installed on the pod** (`RCLONE_CONFIG_BASE64`) |
| Not sent | Portal data (portal runs never use pods), clinical fields |
| Purpose | Feature extraction, training and inference of research models |
| Legal / consent basis | TBD (dataset terms; RunPod as processor) |
| Retention | On the pod's volumes until the pod is deleted. The main server's public privacy page says research files are "removed when the job ends": verify |
| Status | ACTIVE |
| Code | `app/Jobs/FeatureExtractionJob.php` `buildPayload()` (line 227), post at line 177; `app/Jobs/TrainingJob.php` payload line 226, post line 267; `app/Jobs/InferenceJob.php` payload line 52, post line 74; `app/Services/OperationDispatcher.php` lines 78–91; `app/Console/Commands/ShowRunpodApiGuide.php` lines 279–330 (prints the Drive token for the pod) |
| Decision | Owner: give pods a Drive credential limited to the folders they need (a separate Google account or a service account with a shared folder), not the account that also holds the backups |

### F12. Main server → NCI GDC

| | |
|---|---|
| Destination | `https://api.gdc.cancer.gov` (cases, files) and `gdc-client download` |
| Data sent | Public TCGA submitter ids and file UUIDs only |
| Received | Open-access slides and their public clinical records (stored in the main server DB) |
| Status | ACTIVE |
| Code | `app/Console/Commands/ImportTcgaCases.php` (`ENDPOINT` line 42, `fetchCases()` line 156); `app/Http/Controllers/Admin/AiWorkflowController.php` `gdcFileName()` (line 491); `app/Jobs/FetchSlideFromGdc.php`; `app/Console/Commands/ImportTcgaSlides.php`; `app/Services/GdcCaseImporter.php` |

### F13. Staff browsers → CDNs

| | |
|---|---|
| Data sent | Each admin page that loads OpenSeadragon or SweetAlert2 makes the browser contact the CDN with its IP, user agent and the page URL as referrer (sample or run ids in the path). No slide data |
| Status | ACTIVE |
| Code | main server `resources/views/admin/ai-viewer.blade.php` (cdnjs), `admin/sample-show.blade.php` (jsDelivr), `admin/v2-diagnose/show.blade.php` (cdnjs), `admin/v2-diagnose/index.blade.php` (jsDelivr), `welcome.blade.php` (fonts.bunny.net) |
| Decision | Low risk; serve these files from the site (and set `Referrer-Policy: same-origin`). The portal bundles its own copy of OpenSeadragon (`nasr/viewer`) |

### F14. Checked: no flow

| | |
|---|---|
| F14 main server email | No Mailable or notification is sent anywhere in `app/`; `MAIL_MAILER` defaults to `log` |
| F14a portal browser app | `frontend/src` contacts only the portal API. The RunPod and Drive URLs in it are mock data and an input placeholder |
| F14b tile server | `scripts/wsi_tile_server.py` binds `127.0.0.1:8001` (line 124); staff get tiles through nginx `/wsi/` behind login (`V2_TILE_SOURCE=nginx`) |

### F15. People using AI assistants

| | |
|---|---|
| Data sent | Anything a person opens in an AI assistant session: code, configuration, logs, database rows. The server held root's own Claude login and sessions (`/root/.claude`, `/root/.claude.json`, listed in the backup's `SYSTEM_PATHS` at `bc832c8`), so Claude Code has been used interactively on the production server |
| Status | ACTIVE, controlled only by practice |
| Rule (proposed) | Never open `.env` files, production database rows, portal uploads or results in an assistant session; use a company account under commercial terms; no assistant session as root on production. Management to adopt |

### F16. Source code → GitHub

| | |
|---|---|
| Data sent | Both repositories: code, prompts, configuration without `.env`, public case ids in `config/v2_diagnose.php`, two screenshots at the main repository's root (one shows a third-party account user name) |
| Status | ACTIVE, on personal accounts (`learnudm01y/histopathology-ai-management`, `Adel-Shurrab/hcma-ai`) |
| Decision | Plan §9: move both to a company organisation; remove the screenshots |

## 5. Published statements that do not match this table

| Statement | Where | Fact | Fix |
|---|---|---|---|
| Sub-processors are Google Drive, the hosting provider and GPU providers | main server `resources/views/public/privacy.blade.php` §5 | Anthropic receives slide images (F5, F6) | Add Anthropic with purpose and location |
| "No personal information about website visitors or platform users is written to Google Drive" | same, §3.3 | The clear backup (F9) writes both apps' user tables and the portal's demo requests to Drive | True again once the proposed backup is applied and the old copies are deleted |
| "Google API credentials are … never exposed" | same, §4 | The clear backup uploads the Drive token; pods receive it (F11) | Apply F9 fix; scope the pod credential |
| Upload notice v1 named no processor | portal `UploadAcknowledgement` `2026-12-12.v1` | Model C uses Anthropic | Done in code: v2 names the main server and Anthropic (`nasr/p0fix` a0ab6e1) |
| The portal has no privacy notice | portal | It collects D5 through the request-demo form | Management/lawyer: publish one (texts in CONSENT_PROCESSORS.md can seed it) |

## 6. Open decisions (management / lawyer)

1. Legal basis for each ACTIVE and BLOCKED flow, and for cross-border transfer from KSA (Anthropic, Google, RunPod).
2. Move the Model C worker from the personal Claude subscription to commercial terms with a DPA (and ask Anthropic for zero data retention), or record why not.
3. Retention periods for: portal uploads and results, main-server run folders and transcripts, `v2_diagnoses.prompt`/`raw_output`, backups.
4. Whether portal data may have an encrypted off-server backup (`PORTAL_DATA_TO_CLOUD`).
5. Which Google account owns the Drive (consumer or Workspace), who can sign in to it, and its DPA.
6. Email provider for the portal and its terms.

## 7. How this table was checked

Searched both repositories for every outbound mechanism: Laravel `Http::`, `curl_*`, `file_get_contents('http…')`, `Mail::`/notifications, `Symfony\Process`/`proc_open`/`shell_exec`/`popen` (rclone, gdc-client, claude, python), Python `requests`/`urllib`/`socket` in `scripts/`, external URLs in Blade views and in `frontend/src`, `next.config`, and the backup tool's upload paths. Each hit is a row above or listed under F14. Not checkable from code: production `.env` values (mailer, remotes, which Claude account), cron jobs and tools installed outside the repositories, what people do in shells and browsers.
