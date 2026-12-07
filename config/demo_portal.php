<?php

/*
|--------------------------------------------------------------------------
| Demo portal — outside visitors' slides read by the V2 Diagnose pipeline
|--------------------------------------------------------------------------
|
| The portal (its own site and users) hands a sanitised slide over by path,
| polls its status and fetches the result: the diagnosis, the written
| findings, the regions, an overview image and a heat overlay. It knows the
| pipeline only by the name below and never receives a run's internals
| (stage log, transcript, usage, timings, archive data).
|
| Endpoints: routes/api.php, prefix /api/v1/demo, Bearer token below.
*/

return [

    // The portal's credential (Authorization: Bearer …). Empty disables the API.
    'token' => env('DEMO_PORTAL_TOKEN'),

    // The name the portal shows for the analysis.
    'model_name' => 'Model C',

    // Folders the portal may hand slides over from (comma-separated, absolute).
    // The portal and this site share the host; the portal links each slide
    // into its hand-over folder, readable by this site's workers.
    'slide_roots' => array_values(array_filter(array_map(
        fn (string $p): string => rtrim(trim($p), '/\\') . '/',
        explode(',', (string) env('DEMO_PORTAL_SLIDE_ROOTS', '/var/www/histopathology-demo/backend/storage/app/handoff')),
    ), fn (string $p): bool => strlen($p) > 1)),

    // Portal runs go on their own queue, which the V2 workers serve first.
    'queue' => env('DEMO_PORTAL_QUEUE', 'v2-portal'),

    // New portal analyses accepted per day (UTC); beyond it the API answers 429.
    'daily_limit' => (int) env('DEMO_PORTAL_DAILY_LIMIT', 40),

    // Regions returned per result, strongest first.
    'max_regions' => 12,
];
