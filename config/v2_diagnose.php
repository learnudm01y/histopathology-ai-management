<?php

/*
|--------------------------------------------------------------------------
| V2 Diagnose — Claude reads the tiles, the platform draws the answer
|--------------------------------------------------------------------------
|
| A slide is tiled at a fixed physical scale, the tiles and the clinical
| context are handed to the Claude Code CLI in headless mode, and what comes
| back is coordinates — never pictures. Those coordinates are converted to
| level-0 slide pixels here and drawn on the live SVS in the viewer.
|
| Tiles are 1904 px at 0.5 um/px, the scale of the reference results, and
| the whole slide is tiled: every tile that holds any tissue, with no cap
| (a 100-tile cap once left most of a large slide unread). Change the scale
| and every stored coordinate stays valid, because each run records it.
*/

return [

    // ── Claude Code CLI ─────────────────────────────────────────────────
    'claude' => [
        // Absolute path is safest under a queue worker, whose PATH is not yours.
        'binary'    => env('V2_CLAUDE_BIN', 'claude'),
        'model'     => env('V2_CLAUDE_MODEL', 'claude-opus-5-5'),
        // Fast mode: the same model, output up to ~2.5x faster, at its own
        // (higher) rate. The Claude call was ~70% of a run's time (2026-12-06).
        'fast_mode' => (bool) env('V2_CLAUDE_FAST_MODE', false),
        // A ceiling on how much one call may consume, measured in the CLI's
        // API-price estimate (it applies on a subscription login too, where
        // nothing is billed: there it simply stops a run that goes on too long).
        // The first full run used ~$6-equivalent.
        'max_budget_usd' => (float) env('V2_CLAUDE_MAX_BUDGET_USD', 40),
        // One run reads every tile; an hour is generous, two is the ceiling.
        'timeout'   => (int) env('V2_CLAUDE_TIMEOUT', 5400),
        // How many times a run whose result fails validation is sent back to
        // the same Claude session with the errors, before the run is failed.
        'repair_attempts' => (int) env('V2_CLAUDE_REPAIR_ATTEMPTS', 2),
        // HOME for the CLI when the worker user is not the one logged in to
        // Claude (e.g. www-data). Leave empty to inherit the worker's own.
        'home'      => env('V2_CLAUDE_HOME'),
        // Pause before a call that met a sign-in being renewed by another
        // process is made again (twice at most, the second pause doubled).
        'login_retry_seconds' => (int) env('V2_CLAUDE_LOGIN_RETRY_SECONDS', 20),
    ],

    'gemini_queue' => 'v4',
    'gemini' => [
        'socket' => '/run/histo-agy.sock',
        'model' => 'default',
        'timeout' => 5400,
        'repair_attempts' => 2,
        'status_path' => '/run/hcma-engines/availability.json',
    ],

    // ── Codex CLI (Diagnostic 3) ─────────────────────────────────────────
    // Diagnostic 3 is V2 Diagnose with the slide read by the OpenAI Codex CLI
    // (`codex exec`, headless) instead of Claude Code: the same tiles, prompt,
    // helpers, validation, finalize and viewer. Codex signs in with the owner's
    // ChatGPT subscription: run `codex login --device-auth` once on the server
    // with CODEX_HOME set to `home` below, as the worker's user.
    'codex' => [
        'binary'    => env('V3_CODEX_BIN', 'codex'),
        // Empty: the CLI's own default model for the signed-in account.
        'model'     => env('V3_CODEX_MODEL', ''),
        // low | medium | high | xhigh; empty keeps the CLI's default.
        'reasoning_effort' => env('V3_CODEX_REASONING_EFFORT', 'high'),
        'timeout'   => (int) env('V3_CODEX_TIMEOUT', 5400),
        'repair_attempts' => (int) env('V3_CODEX_REPAIR_ATTEMPTS', 2),
        // CODEX_HOME for the worker: where `codex login` left auth.json.
        'home'      => env('V3_CODEX_HOME'),
        // HOME for the worker's Codex process, when it must differ from the worker's own.
        'user_home' => env('V3_CODEX_USER_HOME'),
        // Skills every Diagnostic 3 run is read with, comma-separated names from
        // codex_skills below. Empty: none, until one is measured on unseen slides
        // (v2:evaluate --engine=codex --skills=...); a run queued with its own
        // list (options.skills) keeps that list.
        'skills'    => array_values(array_filter(array_map('trim', explode(',', (string) env('V3_CODEX_SKILLS', ''))))),
    ],

    // Codex skills a Diagnostic 3 run may be given (resources/codex-skills/<name>),
    // and the organs each is written for: a skill is installed only on a run of
    // one of them (V2DiagnoseRunner::skillsFor).
    'codex_skills' => [
        // 40x crops, a record of each tumour area, ductal and lobular evidence
        // weighed against each other, and no benign call on a lesion that cannot
        // be assessed. Written from Diagnostic 3 runs #260-#265 (2026-12-17).
        // Held-out pairs #272-#291: 30% correct against 40% without it, so it is
        // not used; kept so those runs can be read again with what they were given.
        'breast-carcinoma-typing' => ['organs' => ['Breast']],
        // Only the typing skill's first step: no benign code on a cellular lesion
        // whose myoepithelial layer the images cannot show. In the held-out pairs
        // it turned the one missed carcinoma (852, PAP) into SUSP (2026-12-18).
        'breast-benign-guard' => ['organs' => ['Breast']],
        // Reference atlas, ductal against lobular (experiments/reference-atlas,
        // 2026-12-19): 36 plates, each one ductal and one lobular place of one
        // laboratory side by side, shown by the helper's `atlas` command only
        // after the reading has written its own type. Not in use until it is
        // measured on unseen slides; a slide of an atlas patient is refused.
        'breast-type-atlas' => ['organs' => ['Breast'], 'atlas' => 'idc-ilc-v1'],
    ],

    // Where the reference atlases a skill names are kept (<atlas_dir>/<id>/index.json
    // and plates/). Read by the helper from there, never copied whole into a run:
    // each run keeps the atlas's hash (atlas.json) and the plates it was shown (atlas/).
    'atlas_dir' => env('V2_ATLAS_DIR', storage_path('app/v2_atlas/served')),

    // Diagnostic 3 runs wait on a queue of their own, so a Codex run and a
    // Claude run never hold each other up (deploy/supervisor/histo-v3-worker.conf).
    'codex_queue' => env('V3_QUEUE', 'v3'),

    // ── Clinical context sent to the model ──────────────────────────────
    // Age, sex, race and the requester's notes are kept with a run but are not
    // sent to the model: its prompt says "not provided" (portal lift condition
    // 4: no clinical data leaves the backend). Turning this on sends them only
    // for admin research runs on public-archive slides (a sample filed under an
    // imported case), never for a portal run, an upload or a slide given by
    // path (V2DiagnoseRunner::sendsClinicalContext).
    'clinical_context' => [
        'send' => (bool) env('V2_SEND_CLINICAL_CONTEXT', false),
    ],

    // ── Python (the same interpreter patch extraction uses) ─────────────
    'python' => env('V2_PYTHON', env('PYTHON_PATH', 'python3')),

    // ── Tiling ──────────────────────────────────────────────────────────
    'tiling' => [
        'patch_size'       => (int) env('V2_PATCH_SIZE', 1904),
        'target_mpp'       => (float) env('V2_TARGET_MPP', 0.5),
        // No cap and no tissue threshold: every tile with any tissue is read
        // (scripts/v2_tools.py tile), and the coverage is measured per run.
        'workers'          => (int) env('V2_PATCH_WORKERS', 2),
        // Tiles are stored at the view scale (this edge, ~1 um/px), read from
        // the pyramid level nearest it; zoom and survey read full resolution
        // from the slide only where they cut a crop. On a 40x slide that is
        // 11x faster than storing full-resolution tiles (2026-11-25).
        'stored_px'        => (int) env('V2_STORED_PX', 1000),
    ],

    // ── Slides cut at once ──────────────────────────────────────────────
    // Several runs work in parallel (one worker each), but cutting a slide
    // into tiles takes both cores and ~1.3 GB (a 600 MB slide, measured on
    // the server 2026-12-25: 72 s, free memory 2.7 → 1.6 GB). Only this many
    // slides are cut at once across every worker; the others wait their turn
    // and their model reading, which is mostly waiting on the model, still
    // runs side by side. Raise it with the server's memory.
    'heavy' => [
        'slots' => (int) env('V2_HEAVY_SLOTS', 1),
        // A run that waits longer than this for its turn fails with a clear reason.
        'wait'  => (int) env('V2_HEAVY_WAIT', 3600),
        // One lock file per slot; the system frees it when its holder dies.
        'dir'   => env('V2_HEAVY_DIR', storage_path('app/v2_heavy')),
    ],

    // Slides prepared once — tiles, view images, sheets, density and the slide
    // copy the crops are read from — and reused by every run on them, so a run
    // on a prepared slide starts at the analysis. Built by the first run, or in
    // advance: on upload for analysis, or `php artisan v2:prepare`. The slides
    // used longest ago are removed above max_gb (0 keeps nothing), and while
    // the disk has less than min_free_gb left (the Drive mount's own cache
    // grows to 20 GB on the same disk).
    'prepared' => [
        'dir'       => env('V2_PREPARED_DIR', storage_path('app/v2_prepared')),
        'max_gb'    => (float) env('V2_PREPARED_MAX_GB', 10),
        'min_free_gb' => (float) env('V2_PREPARED_MIN_FREE_GB', 10),
        'on_upload' => (bool) env('V2_PREPARE_ON_UPLOAD', true),
    ],

    // How a slide is copied off Drive to be prepared: straight from Drive with
    // rclone (through the mount, its cache would keep a second copy of every
    // slide on the same disk — 2026-11-25), through the mount when that fails.
    'fetch' => [
        'rclone'  => env('V2_RCLONE_BIN', '/usr/bin/rclone'),
        'config'  => env('V2_RCLONE_CONFIG', storage_path('app/rclone.conf')),
        'remote'  => env('V2_RCLONE_REMOTE', 'gdrive:'),
        'streams' => (int) env('V2_RCLONE_STREAMS', 8),
    ],

    // Where a run's slide sits during its analysis, outside every run folder
    // (the model's file tools reach only its own folder).
    'slides_dir' => env('V2_SLIDES_DIR', storage_path('app/v2_slides')),

    // Edge of the image Claude actually sees. The Read tool shrinks anything
    // above ~1.15 megapixels, and a coordinate given on a shrunk image is off
    // by the shrink factor — so Claude is shown exactly this size and answers
    // in exactly this space.
    'view_px' => 1000,

    // Heat grid per tile: 25 x 25 cells of 40 view px (~38 um at 0.5 mpp).
    'grid' => 25,

    // Where runs live. Full-resolution tiles are deleted once a run finishes
    // (hundreds of MB each); the view images Claude read are kept as evidence.
    'runs_dir'          => env('V2_RUNS_DIR', storage_path('app/v2_diagnose')),
    'keep_full_patches' => (bool) env('V2_KEEP_FULL_PATCHES', false),

    // Optional SAM refinement of Claude's prompts. Left empty, Claude's own
    // polygons are drawn and its SAM prompts are shown as points and boxes.
    'sam' => [
        'checkpoint' => env('V2_SAM_CHECKPOINT'),
        'model'      => env('V2_SAM_MODEL', 'vit_b'),
        'device'     => env('V2_SAM_DEVICE', 'cpu'),
    ],

    // Where the live viewer gets slide tiles.
    //   nginx  : /wsi/{sample}.dzi, the tile service the AI workflow viewer uses (production)
    //   direct : straight from scripts/wsi_tile_server.py at tile_server_url — for a local
    //            machine without nginx. It puts the slide's file path in the page, so it
    //            is for development only.
    'tile_source'     => env('V2_TILE_SOURCE', 'nginx'),
    'tile_server_url' => env('V2_TILE_SERVER_URL', 'http://127.0.0.1:8001'),

    // Queue: a run holds one worker for up to the Claude timeout, so it gets a
    // connection whose retry_after is longer than that (see config/queue.php)
    // and a queue of its own, so it never blocks patch extraction.
    'queue_connection' => env('V2_QUEUE_CONNECTION', 'database_long'),
    'queue'            => env('V2_QUEUE', 'v2'),

    // ── Type check: a second, independent reading of ductal versus lobular ─
    // After a breast carcinoma is read as IDC, ILC or MIXED, a fresh session
    // that sees only 40x crops of the invasive tumour (resources/prompts/
    // v2_type_check.md), and not the first answer, gives the type again. The
    // type counts as confirmed only when both agree; otherwise the run says the
    // type is not confirmed and needs E-cadherin. Of the six ILC slides answered
    // IDC by 2026-12-07, every one was answered from images read early in a long
    // session, or from a duct's lumen (docs/v2-diagnose/V2_DIAGNOSE_LESSONS.md).
    'type_check' => [
        'enabled'        => (bool) env('V2_TYPE_CHECK', true),
        // Independent readers, and the places of the tumour dealt out between them
        // (each place at 20x and 40x). One reader on twelve 40x crops hedged on right
        // answers; confirmation is now the readers' agreement (typeVotes).
        'readers'        => (int) env('V2_TYPE_CHECK_READERS', 3),
        'places'         => (int) env('V2_TYPE_CHECK_PLACES', 24),
        'timeout'        => (int) env('V2_TYPE_CHECK_TIMEOUT', 900),
        'max_budget_usd' => (float) env('V2_TYPE_CHECK_MAX_BUDGET_USD', 8),
        // Agreement counts as confirmation only at this confidence of the second
        // reading or above. On the 56 confirmed IDC/ILC runs of 2026-12-07 the four
        // wrong types it confirmed all had 0.55-0.65; at 0.70 none stays confirmed
        // and 41 of 52 right ones do. Chosen on those runs: to be checked on new ones.
        'min_confidence' => (float) env('V2_TYPE_CHECK_MIN_CONFIDENCE', 0.70),
    ],

    // ── Benign check ─────────────────────────────────────────────────────
    // After a benign answer, independent readers who are not told it look at
    // the most cellular places of the slide at 20x and 40x (prompt
    // v2_benign_check.md) and say whether they show benign epithelium. The
    // benign answer stands only when they agree (V2DiagnoseRunner::benignVotes);
    // otherwise the run says a myoepithelial stain is needed. Written after two
    // carcinomas were called papilloma (runs #262, #281) and a guard told inside
    // the reading turned an invasive carcinoma into SUSP (run #296).
    'benign_check' => [
        'enabled' => (bool) env('V2_BENIGN_CHECK', true),
        // The engines whose new runs get it. Empty: none. Measured on finished
        // codex runs (2026-12-19, the rule fixed before): it caught 13 of 15
        // carcinomas (2 real, 13 read as if benign; it missed two lobular ones),
        // but left open 24 of 35 right benign answers (19 of 22 benign lesions,
        // 5 of 13 normal). The readers cannot see the myoepithelium of crowded
        // benign lesions and answer "not shown". Not switched on.
        'engines' => array_values(array_filter(array_map('trim', explode(',', (string) env('V2_BENIGN_CHECK_ENGINES', ''))))),
        'organs'  => ['Breast'],
        'readers' => (int) env('V2_BENIGN_CHECK_READERS', 3),
        'places'  => (int) env('V2_BENIGN_CHECK_PLACES', 18),
        'timeout' => (int) env('V2_BENIGN_CHECK_TIMEOUT', 900),
        'max_budget_usd' => (float) env('V2_BENIGN_CHECK_MAX_BUDGET_USD', 6),
    ],

    // ── Stain note ───────────────────────────────────────────────────────
    // A fixed rule, no reading: every papillary answer of these organs carries
    // the note that a myoepithelial stain is needed before it is called benign
    // (V2DiagnoseRunner::stainNote), as practice asks of a papillary lesion.
    // Written after two invasive carcinomas were called papilloma (runs #262,
    // #281) and the benign check, read by the model, left open 24 of 35 right
    // benign answers (2026-12-19). Of the 36 benign answers then read, one was
    // papillary: a real papilloma (run #303), which the stain settles. Kept on
    // the run (stain_note) from the day it was given; older runs are unchanged.
    'stain_note' => [
        'enabled' => (bool) env('V2_STAIN_NOTE', true),
        'organs'  => ['Breast'],
        'codes'   => ['PAP'],
    ],

    // ── Evaluation (php artisan v2:evaluate) ─────────────────────────────
    // Slides whose tissue contradicts their recorded diagnosis, with the
    // evidence. Their runs show as "under review", counted neither right nor
    // wrong, until a pathologist settles the slide; then remove the entry.
    // Never add a slide here to improve a score: only with evidence from the
    // slide itself, written down in docs/v2-diagnose/V2_DIAGNOSE_LESSONS.md.
    'label_review' => [
        1609 => 'TCGA-75-5122 DX1: every tile is an eosinophil-rich histiocytic and lymphoid infiltrate '
              . '(likely smoking-related Langerhans cell histiocytosis) with no recognisable adenocarcinoma; '
              . 'the case is adenocarcinoma, stage IB, so this block may not hold the tumour',
        1597 => 'TCGA-E1-A7YD DX1: recorded as a lower-grade glioma, but three readings (runs #73, #121, #130) found '
              . 'glomeruloid microvascular proliferation in two separate places (P312, P499) and bizarre giant cells: '
              . 'grade 4 histology on this slide; the grade of the case may rest on another block or on older grading',
    ],

    // Slides whose errors were studied to write the rules in the prompt
    // (docs/v2-diagnose/V2_DIAGNOSE_LESSONS.md). A correct answer on them is expected,
    // not evidence, so the report counts them apart from unseen slides.
    // Add a slide here whenever a rule is written from it.
    'tuning_samples' => [
        1062,   // BRACS_1408 (PB): LCIS called on clear-cell adenosis, run #25
        1138,   // TCGA-AC-A2FO (ILC): called IDC, run #21
        938,    // TCGA-E9-A1R4 (IDC): called ILC despite true lumens, run #36
        222,    // TCGA-GM-A2D9 (Normal): IDC called on crushed frozen tissue, run #7
        85,     // TCGA-E9-A1RF (Normal): NONDX on fat and stroma only, run #6
        125,    // TCGA-E9-A1NF (Normal): NONDX on scant frozen fragments, run #8
        299,    // TCGA-BH-A1EW (Normal): NONDX on stroma only, run #51
        475,    // TCGA-E2-A1IG (Normal): NONDX on scant frozen fragments, runs #48/#53
        1581,   // TCGA-02-0001 (GBM): called PXA, run #62
        1594,   // TCGA-DB-5270 (LGG): GBM called on a tissue tear, run #74
        1612,   // TCGA-56-1622 (LUSC): NSCLC despite keratin pearls, run #91
        1609,   // TCGA-75-5122 (LUAD): PLCH called on an inflammation-dominated slide, run #83
        // 2026-11-25, "Grade and written findings": grades checked against the
        // pathology reports (v2:written-check). Report grade → written grade.
        1569,   // TCGA-2A-A8VL (PRAD): Gleason 3+3 → 3+4, run #97
        1570,   // TCGA-XK-AAIR (PRAD): Gleason 4+4 → 4+5, run #98
        1565,   // TCGA-YL-A8HJ (PRAD): Gleason 4+5 → 4+3, run #100
        1567,   // TCGA-J4-8198 (PRAD): Gleason 4+3 → 3+4, run #101
        1560,   // TCGA-HC-7075 (PRAD): Gleason 3+3 → 3+4, run #103
        1566,   // TCGA-CH-5737 (PRAD): Gleason 4+3 → 4+4, run #107
        1577,   // TCGA-TP-A8TT (PRAD): Gleason 4+3 → 4+5, run #108
        1575,   // TCGA-HI-7168 (PRAD): Gleason 4+5 → 4+3, run #110
        1564,   // TCGA-V1-A8MF (PRAD): Gleason 3+3 → 3+4, run #112
        1568,   // TCGA-VP-A872 (PRAD): Gleason 5+3 → 3+3, run #113
        1576,   // TCGA-H9-7775 (PRAD): Gleason 3+4 → 3+3, run #115
        1589,   // TCGA-41-2571 (GBM): CNS WHO grade 4 → 3, run #59
        1593,   // TCGA-FG-5962 (LGG): anaplastic oligodendroglioma, grade 3 → 2, run #67
        1595,   // TCGA-QH-A65R (LGG): anaplastic oligodendroglioma, grade 3 → 2, run #70
        1597,   // TCGA-E1-A7YD (LGG): anaplastic astrocytoma, grade 3 → 4, runs #73/#121
        1601,   // TCGA-44-2655 (LUAD): moderately differentiated → IASLC 3, run #81
        1603,   // TCGA-86-6562 (LUAD): poorly differentiated → IASLC 2, run #85
        1619,   // TCGA-21-1070 (LUSC): poorly → poorly-to-moderately, run #87
        1610,   // TCGA-85-6175 (LUSC): well → moderately differentiated, run #89
        1613,   // TCGA-66-2727 (LUSC): poorly → poorly-to-moderately, run #90
        1618,   // TCGA-18-3406 (LUSC): well → moderately differentiated, run #92
        1505,   // TCGA-MS-A51U (ILC): Nottingham 2 → "high grade", run #3
        1395,   // TCGA-AC-A23C (IDC): Nottingham 1 → 2, run #15
        1396,   // TCGA-AC-A62V (IDC): Nottingham 3 → 2, run #16
        1544,   // TCGA-AN-A0XW (IDC): grade 2 → "high-grade", run #19
        // 2026-12-07: lumens on views, and the in-situ type.
        1272,   // TCGA-OL-A66K (ILC): IDC from vacuoles and clefts read as lumens; LCIS read as DCIS/UDH, run #129
        // The held-out check of that rule (runs #184-#193) found three more, studied for the four-step rule.
        1259,   // TCGA-E2-A1L8 (ILC): IDC from the lumen of a duct it called in situ, run #189
        1279,   // TCGA-OL-A66J (ILC): IDC on loose cords with vacuoles, "focal microlumens", run #190
        1242,   // TCGA-D8-A1XO (ILC): IDC from intracytoplasmic lumina with mucin dots, run #192
        // The type check missed two (#190, #201): smooth-edged nests read as ductal, both readings.
        1134,   // TCGA-AO-A0J8 (ILC): alveolar/solid nests of clear cells, extensive LCIS, called IDC twice, run #201
        // 2026-12-17: the breast-carcinoma-typing skill was written from Diagnostic 3's
        // readings of the six slides V2 never typed right (runs #260-#265; 1259 and 1279 above).
        1133,   // TCGA-AC-A62Y (ILC): IDC three times (V2); ILC, disputed by all three readers, run #261
        1143,   // TCGA-AO-A0J9 (ILC): IDC three times (V2); ILC, confirmed, run #260
        1198,   // TCGA-BH-A2L8 (ILC): IDC twice (V2); ILC, confirmed, run #265
        1552,   // TCGA-PL-A8LX (IDC): ILC twice (V2); benign papilloma at 0.70 despite "artefact limits", run #262
        // 2026-12-18: breast-benign-guard was kept because of this held-out slide's pair.
        852,    // TCGA-GM-A2DM (IDC): papilloma at 0.79 without the skill (#281), SUSP with it (#280)
    ],
];
