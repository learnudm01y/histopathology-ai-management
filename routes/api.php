<?php

use App\Http\Controllers\Api\V1\DemoPortalController;
use App\Http\Controllers\Api\V1\FeatureExtractionApiController;
use App\Http\Controllers\Api\V1\InferenceApiController;
use App\Http\Controllers\Api\V1\TaxonomyApiController;
use App\Http\Controllers\Api\V1\TrainingApiController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| API Routes
|--------------------------------------------------------------------------
| All routes are prefixed automatically with /api by the framework.
| External GPU / processing servers (RunPod) authenticate using a Bearer
| token whose value matches `servers_names.api_key`.
|
| Public endpoints
|--------------------------------------------------------------------------
|   GET  /api/health                                – open ping
|
| Authenticated endpoints (server.api_key)
|--------------------------------------------------------------------------
|   GET  /api/v1/health                             – auth ping
|   POST /api/v1/feature-extraction/report          – status report (unified)
|   GET  /api/v1/feature-extraction/jobs/{sample}   – read current status
|   GET  /api/v1/taxonomy[/organs|stains|reference|resolve] – classification vocabulary
|   …plus training/inference callbacks — full reference at /docs/api
|
| Demo portal (config demo_portal.token; also accepted on health + taxonomy)
|--------------------------------------------------------------------------
|   GET  /api/v1/demo/health
|   GET  /api/v1/demo-portal/capabilities           – Model C contract (also /api/v1/demo/capabilities)
|   POST /api/v1/demo/analyses                      – start (idempotent on reference)
|   GET  /api/v1/demo/analyses/{ref}[/result|/files/{name}]
*/

// Public health-check (no auth) — useful for connectivity tests.
Route::get('/health', function () {
    return response()->json([
        'success' => true,
        'service' => 'histopathology-management-api',
        'time'    => now()->toIso8601String(),
    ]);
});

// Read-only routes the demo portal's token may also call.
Route::prefix('v1')
    ->middleware('verify.server.api_key:portal')
    ->group(function () {
        Route::get('/health', [FeatureExtractionApiController::class, 'health']);

        // Classification vocabulary — read-only, for systems labelling slides
        // before they send them in. Documented at /docs/api.
        Route::prefix('taxonomy')->group(function () {
            Route::get('/',          [TaxonomyApiController::class, 'tree'])->name('api.taxonomy.tree');
            Route::get('/organs',    [TaxonomyApiController::class, 'organs'])->name('api.taxonomy.organs');
            Route::get('/stains',    [TaxonomyApiController::class, 'stains'])->name('api.taxonomy.stains');
            Route::get('/reference', [TaxonomyApiController::class, 'reference'])->name('api.taxonomy.reference');
            Route::get('/resolve',   [TaxonomyApiController::class, 'resolve'])->name('api.taxonomy.resolve');
        });
    });

// The demo portal (config/demo_portal.php): its own token. It submits a
// slide by hand-over path, polls the status and fetches the result files.
Route::prefix('v1/demo')
    ->middleware('verify.demo_portal')
    ->group(function () {
        $ref = '[A-Za-z0-9_-]{1,64}';
        Route::get('/health', [DemoPortalController::class, 'health'])->name('api.demo.health');
        Route::get('/capabilities', [DemoPortalController::class, 'capabilities'])->name('api.demo.capabilities');
        Route::post('/analyses', [DemoPortalController::class, 'store'])->name('api.demo.analyses.store');
        Route::get('/analyses/{reference}', [DemoPortalController::class, 'show'])
            ->where('reference', $ref)->name('api.demo.analyses.show');
        Route::get('/analyses/{reference}/result', [DemoPortalController::class, 'result'])
            ->where('reference', $ref)->name('api.demo.analyses.result');
        Route::get('/analyses/{reference}/files/{name}', [DemoPortalController::class, 'file'])
            ->where(['reference' => $ref, 'name' => '[a-z0-9.-]{1,32}'])->name('api.demo.analyses.file');
    });

// Model C's capability contract at the path the portal contract names
// (docs/portal/MODEL_C_CONTRACT.md); the same handler as /v1/demo/capabilities.
Route::get('/v1/demo-portal/capabilities', [DemoPortalController::class, 'capabilities'])
    ->middleware('verify.demo_portal')->name('api.demo-portal.capabilities');

Route::prefix('v1')
    ->middleware('verify.server.api_key')
    ->group(function () {
        Route::prefix('feature-extraction')->group(function () {
            Route::post('/report', [FeatureExtractionApiController::class, 'report'])
                ->name('api.feature-extraction.report');

            Route::get('/jobs/{sample}', [FeatureExtractionApiController::class, 'show'])
                ->name('api.feature-extraction.show');
        });

        // Server self-registration: RunPod calls this on boot to update its api_url.
        Route::post('/servers/{serverId}/update-url', [FeatureExtractionApiController::class, 'updateUrl'])
            ->name('api.servers.update-url');

        // Training callbacks — called by RunPod CLAM server
        Route::prefix('training')->group(function () {
            Route::post('/progress', [TrainingApiController::class, 'progress'])
                ->name('api.training.progress');
            Route::post('/report', [TrainingApiController::class, 'report'])
                ->name('api.training.report');
        });

        // Inference callbacks — called by RunPod CLAM server after inference completes
        Route::prefix('inference')->group(function () {
            Route::post('/progress', [InferenceApiController::class, 'progress'])
                ->name('api.inference.progress');
            Route::post('/report', [InferenceApiController::class, 'report'])
                ->name('api.inference.report');
        });
    });
