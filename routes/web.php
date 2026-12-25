<?php

use App\Http\Controllers\Admin\AiResultsController;
use App\Http\Controllers\Admin\AiWorkflowController;
use App\Http\Controllers\Admin\AuthController;
use App\Http\Controllers\Admin\BulkDeleteController;
use App\Http\Controllers\Admin\CasesController;
use App\Http\Controllers\Admin\DashboardController;
use App\Http\Controllers\Admin\ImportsController;
use App\Http\Controllers\Admin\InferenceController;
use App\Http\Controllers\Admin\MobileTrainingController;
use App\Http\Controllers\Admin\OperationsAuditController;
use App\Http\Controllers\Admin\OperationsController;
use App\Http\Controllers\Admin\SampleRejectionsController;
use App\Http\Controllers\Admin\SamplesExportController;
use App\Http\Controllers\Admin\V2DiagnoseController;
use App\Http\Controllers\Admin\WsiPreviewController;
use App\Http\Controllers\Admin\Settings\AiModelsController;
use App\Http\Controllers\Admin\Settings\CategoriesController;
use App\Http\Controllers\Admin\Settings\DataSourcesController;
use App\Http\Controllers\Admin\Settings\DiseaseSubtypesController;
use App\Http\Controllers\Admin\Settings\OrgansController;
use App\Http\Controllers\Admin\Settings\MagnificationsController;
use App\Http\Controllers\Admin\Settings\PatchSizesController;
use App\Http\Controllers\Admin\Settings\ServersController;
use App\Http\Controllers\Admin\Settings\RunPodController;
use App\Http\Controllers\Admin\Settings\StainsController;
use App\Http\Controllers\PublicPagesController;
use Illuminate\Support\Facades\Route;

// ── Public pages ─────────────────────────────────────────────────────────────
// These three URLs are registered on the Google Cloud OAuth consent screen as
// the application home page, privacy policy and terms of service. Google
// requires them to be reachable without signing in, so they must stay outside
// the `auth` middleware group below.
Route::get('/',        [PublicPagesController::class, 'home'])->name('public.home');
Route::get('/privacy', [PublicPagesController::class, 'privacy'])->name('public.privacy');
Route::get('/terms',   [PublicPagesController::class, 'terms'])->name('public.terms');

// API and classification reference for systems that send slides in. Public so
// an integrator can read it without an admin login; it holds no keys or counts.
Route::get('/docs/api', [PublicPagesController::class, 'apiDocs'])->name('public.api-docs');

Route::prefix('admin')->name('admin.')->group(function () {
    // Guest (login)
    Route::middleware('guest')->group(function () {
        Route::get('login', [AuthController::class, 'showLogin'])->name('login');
        Route::post('login', [AuthController::class, 'login'])->name('login.submit');
    });

    // Authenticated
    // Asked by nginx before it serves a slide tile, so it must answer with a
    // status rather than a redirect: auth_request treats anything outside
    // 2xx/401/403 as a failure, and the auth middleware's 302 to the login page
    // reads as exactly that. The session check still happens — inside the
    // controller, where it can return 401 instead of sending you to a form.
    Route::get('wsi-auth', [AiWorkflowController::class, 'tileAuth'])->name('wsi-auth');

    Route::middleware('auth')->group(function () {
        Route::post('logout', [AuthController::class, 'logout'])->name('logout');

        Route::get('/', [DashboardController::class, 'index'])->name('dashboard');
        Route::get('samples', [DashboardController::class, 'samples'])->name('samples');
        Route::post('samples', [DashboardController::class, 'storeSample'])->name('samples.store');
        // !! Must be before samples/{sample} to avoid route-model-binding collision !!
        Route::post('samples/verify-unverified', [DashboardController::class, 'verifyAllUnverified'])->name('samples.verify-unverified');
        Route::get('samples/rejections/export', [SampleRejectionsController::class, 'export'])->name('samples.rejections.export');
        Route::get('samples/export', [SamplesExportController::class, 'export'])->name('samples.export');
        Route::get('samples/{sample}', [DashboardController::class, 'showSample'])->name('samples.show');
        Route::get('samples/{sample}/edit', [DashboardController::class, 'editSample'])->name('samples.edit');
        Route::put('samples/{sample}', [DashboardController::class, 'updateSample'])->name('samples.update');
        Route::delete('samples/{sample}', [DashboardController::class, 'destroySample'])->name('samples.destroy');
        Route::post('samples/{sample}/retry', [DashboardController::class, 'retrySample'])->name('samples.retry');
        Route::post('samples/{sample}/verify', [DashboardController::class, 'verifySample'])->name('samples.verify');
        Route::patch('samples/{sample}/verification', [DashboardController::class, 'updateVerification'])->name('samples.verification.update');

        // WSI on-demand preview (download from Drive → OpenSlide inspection → thumbnail)
        Route::post('samples/{sample}/wsi-preview/start',     [WsiPreviewController::class, 'start'])->name('samples.wsi-preview.start');
        Route::get('samples/{sample}/wsi-preview/status',     [WsiPreviewController::class, 'status'])->name('samples.wsi-preview.status');
        Route::get('samples/{sample}/wsi-preview/thumbnail',  [WsiPreviewController::class, 'thumbnail'])->name('samples.wsi-preview.thumbnail');
        Route::post('samples/{sample}/wsi-preview/cleanup',   [WsiPreviewController::class, 'cleanup'])->name('samples.wsi-preview.cleanup');

        // DeepZoom (OpenSeadragon) tile pyramid — full-resolution viewer
        // Standard DZI URL scheme (used by OSD's native parser):
        //   descriptor: /admin/samples/{id}/wsi-preview/slide.dzi
        //   tiles:      /admin/samples/{id}/wsi-preview/slide_files/{level}/{x}_{y}.jpeg
        Route::get('samples/{sample}/wsi-preview/dzi',                                  [WsiPreviewController::class, 'dzi'])->name('samples.wsi-preview.dzi');
        Route::get('samples/{sample}/wsi-preview/slide.dzi',                            [WsiPreviewController::class, 'dzi'])->name('samples.wsi-preview.dzi-standard');
        Route::get('samples/{sample}/wsi-preview/slide_files/{level}/{tileFile}',        [WsiPreviewController::class, 'dziTileStandard'])
            ->where(['level' => '[0-9]+', 'tileFile' => '.+'])
            ->name('samples.wsi-preview.dzi-tile-standard');
        Route::get('samples/{sample}/wsi-preview/dzi-tile/{level}/{col}_{row}.{ext}',   [WsiPreviewController::class, 'dziTile'])
            ->where(['level' => '[0-9]+', 'col' => '[0-9]+', 'row' => '[0-9]+', 'ext' => 'jpe?g|png'])
            ->name('samples.wsi-preview.dzi-tile');

        Route::get('workflow', [DashboardController::class, 'workflow'])->name('workflow');
        Route::post('workflow/dispatch/patch-extraction', [OperationsController::class, 'dispatchPatchExtraction'])->name('workflow.dispatch.patch-extraction');
        Route::post('workflow/dispatch/feature-extraction', [OperationsController::class, 'dispatchFeatureExtraction'])->name('workflow.dispatch.feature-extraction');
        Route::post('workflow/dispatch/training', [OperationsController::class, 'dispatchTraining'])->name('workflow.dispatch.training');
        Route::post('workflow/training/class-preview', [OperationsController::class, 'trainingClassPreview'])->name('workflow.training.class-preview');

        // Operations Audit — review of what each dispatch actually covered.
        // 'active' is registered before '{operation}' so it is not swallowed by
        // the route-model binding.
        Route::get('operations/audit',              [OperationsAuditController::class, 'index'])->name('operations.audit.index');
        Route::get('operations/audit/active',       [OperationsAuditController::class, 'active'])->name('operations.audit.active');
        Route::get('operations/audit/{operation}',  [OperationsAuditController::class, 'show'])->name('operations.audit.show');
        Route::get('operations/audit/{operation}/progress',      [OperationsAuditController::class, 'progress'])->name('operations.audit.progress');
        Route::post('operations/audit/{operation}/dispatch-next', [OperationsAuditController::class, 'dispatchNext'])->name('operations.audit.dispatch-next');
        Route::post('operations/audit/{operation}/cancel',        [OperationsAuditController::class, 'cancel'])->name('operations.audit.cancel');
        Route::post('operations/audit/{operation}/retry-failed',  [OperationsAuditController::class, 'retryFailed'])->name('operations.audit.retry-failed');
        Route::post('operations/audit/{operation}/add-missing',   [OperationsAuditController::class, 'addMissing'])->name('operations.audit.add-missing');
        Route::post('operations/audit/{operation}/resume',        [OperationsAuditController::class, 'resume'])->name('operations.audit.resume');
        Route::get('operations/audit/{operation}/pods',           [OperationsAuditController::class, 'pods'])->name('operations.audit.pods');
        Route::post('operations/audit/{operation}/assign-pod',    [OperationsAuditController::class, 'assignPod'])->name('operations.audit.assign-pod');
        Route::delete('operations/audit/{operation}',             [OperationsAuditController::class, 'destroy'])->name('operations.audit.destroy');

        // Mobile Training — live view of the phone model's training. Read-only.
        Route::get('mobile-training',        [MobileTrainingController::class, 'index'])->name('mobile-training');
        Route::get('mobile-training/status', [MobileTrainingController::class, 'status'])->name('mobile-training.status');

        // AI Diagnosis Test (formerly 'output')
        Route::get('ai-diagnosis-test', [InferenceController::class, 'index'])->name('ai-diagnosis-test');
        Route::post('ai-diagnosis-test/dispatch', [InferenceController::class, 'dispatch'])->name('ai-diagnosis-test.dispatch');
        Route::get('ai-diagnosis-test/samples-for-run/{trainingRun}', [InferenceController::class, 'samplesForRun'])->name('ai-diagnosis-test.samples-for-run');
        Route::get('ai-diagnosis-test/{inferenceRun}/status', [InferenceController::class, 'status'])->name('ai-diagnosis-test.status');

        // AI Diagnosis Workflow — take a slide from wherever it is to an answer.
        // Separate from the page above: that one dispatches a CLAM checkpoint to a
        // GPU pod, this one reads a slide's actual pipeline stage, offers only the
        // step that unblocks it, and runs models from the registry in config.
        Route::get('ai-workflow',            [AiWorkflowController::class, 'index'])->name('ai-workflow');
        Route::post('ai-workflow/intake',    [AiWorkflowController::class, 'intake'])->name('ai-workflow.intake');
        Route::post('ai-workflow/advance',   [AiWorkflowController::class, 'advance'])->name('ai-workflow.advance');
        Route::post('ai-workflow/predict',   [AiWorkflowController::class, 'predict'])->name('ai-workflow.predict');
        Route::post('ai-workflow/autorun',   [AiWorkflowController::class, 'autorun'])->name('ai-workflow.autorun');
        Route::post('ai-workflow/evidence',  [AiWorkflowController::class, 'evidence'])->name('ai-workflow.evidence');
        Route::get('ai-workflow/{sample}/viewer', [AiWorkflowController::class, 'viewer'])->name('ai-workflow.viewer');
        Route::get('ai-workflow/{sample}/evidence/{file}', [AiWorkflowController::class, 'evidenceImage'])->name('ai-workflow.evidence-image');
        Route::get('ai-workflow/{sample}/state', [AiWorkflowController::class, 'state'])->name('ai-workflow.state');

        // Every score ever produced. A validation run is not something you
        // watch go by — it is something you come back to.
        Route::get('ai-results',        [AiResultsController::class, 'index'])->name('ai-results');
        Route::get('ai-results/export', [AiResultsController::class, 'export'])->name('ai-results.export');
        // One stored score, read back in full. Registered after /export so the
        // literal route is not swallowed by the binding.
        Route::get('ai-results/{prediction}', [AiResultsController::class, 'show'])
            ->whereNumber('prediction')->name('ai-results.show');

        // V2 Diagnose — clinical context + slide → Claude (headless CLI) →
        // ROI, heatmap and SAM prompts drawn on the live slide. No chat.
        // Diagnostic 3 (v3-diagnose) is the same portal, read by the Codex CLI;
        // the controller tells them apart by the route name.
        foreach (['v2-diagnose', 'v3-diagnose', 'v4-diagnose'] as $dxp) {
            Route::get($dxp,                                  [V2DiagnoseController::class, 'index'])->name($dxp);
            Route::post($dxp,                                 [V2DiagnoseController::class, 'store'])->name("{$dxp}.store");
            Route::get("{$dxp}/archive",                      [V2DiagnoseController::class, 'archiveSamples'])->name("{$dxp}.archive");
            Route::get("{$dxp}/live",                         [V2DiagnoseController::class, 'live'])->name("{$dxp}.live");
            Route::get("{$dxp}/sample/{sample}/context",      [V2DiagnoseController::class, 'sampleContext'])->name("{$dxp}.sample-context");
            Route::get("{$dxp}/{run}",                        [V2DiagnoseController::class, 'show'])->whereNumber('run')->name("{$dxp}.show");
            Route::get("{$dxp}/{run}/status",                 [V2DiagnoseController::class, 'status'])->whereNumber('run')->name("{$dxp}.status");
            Route::get("{$dxp}/{run}/result",                 [V2DiagnoseController::class, 'result'])->whereNumber('run')->name("{$dxp}.result");
            Route::get("{$dxp}/{run}/heat",                   [V2DiagnoseController::class, 'heat'])->whereNumber('run')->name("{$dxp}.heat");
            Route::get("{$dxp}/{run}/asset/{path}",           [V2DiagnoseController::class, 'asset'])->whereNumber('run')->where('path', '.+')->name("{$dxp}.asset");
            Route::get("{$dxp}/{run}/download/{kind}",        [V2DiagnoseController::class, 'download'])->whereNumber('run')->name("{$dxp}.download");
            Route::delete("{$dxp}/{run}",                     [V2DiagnoseController::class, 'destroy'])->whereNumber('run')->name("{$dxp}.destroy");
            Route::post("{$dxp}/{run}/rerun",                 [V2DiagnoseController::class, 'rerun'])->whereNumber('run')->name("{$dxp}.rerun");
            Route::post("{$dxp}/{run}/confirmatory",          [V2DiagnoseController::class, 'confirm'])->whereNumber('run')->name("{$dxp}.confirm");
            Route::delete("{$dxp}/{run}/confirmatory",        [V2DiagnoseController::class, 'unconfirm'])->whereNumber('run')->name("{$dxp}.unconfirm");
        }

        // Cases (patients) — clinical case browser
        Route::get('cases',          [CasesController::class, 'index'])->name('cases.index');
        Route::get('cases/export',   [CasesController::class, 'export'])->name('cases.export');
        Route::get('cases/{case}',   [CasesController::class, 'show'])->name('cases.show');

        // Bulk delete (samples + cases)
        Route::post('bulk/samples/preview', [BulkDeleteController::class, 'previewSamples'])->name('bulk.samples.preview');
        Route::delete('bulk/samples',       [BulkDeleteController::class, 'deleteSamples'])->name('bulk.samples.delete');
        Route::post('bulk/cases/preview',   [BulkDeleteController::class, 'previewCases'])->name('bulk.cases.preview');
        Route::delete('bulk/cases',         [BulkDeleteController::class, 'deleteCases'])->name('bulk.cases.delete');

        // Imports — manifest / metadata / clinical JSON files
        Route::post('imports', [ImportsController::class, 'store'])->name('imports.store');

        // GTEx CSV import
        Route::post('imports/gtex', [ImportsController::class, 'storeGtex'])->name('imports.gtex.store');

        // Settings
        Route::prefix('settings')->name('settings.')->group(function () {
            Route::resource('categories', CategoriesController::class)->except(['show']);
            Route::resource('categories/{category}/subtypes', DiseaseSubtypesController::class)
                ->except(['index', 'show'])
                ->parameters(['subtypes' => 'subtype']);
            Route::resource('organs', OrgansController::class)->except(['show']);
            Route::resource('data-sources', DataSourcesController::class)->except(['show']);
            Route::resource('stains', StainsController::class)->except(['show']);
            Route::resource('ai-models', AiModelsController::class)
                ->except(['show'])
                ->parameters(['ai-models' => 'aiModel']);
            Route::resource('servers', ServersController::class)->except(['show']);

            // RunPod pod management for a specific server
            Route::prefix('servers/{server}/runpod')->name('servers.runpod.')->group(function () {
                Route::get('/',        [RunPodController::class, 'index'])   ->name('index');
                Route::post('/start',  [RunPodController::class, 'start'])   ->name('start');
                Route::post('/stop',   [RunPodController::class, 'stop'])    ->name('stop');
                Route::post('/select', [RunPodController::class, 'select'])  ->name('select');
                Route::get('/refresh', [RunPodController::class, 'refresh']) ->name('refresh');
            });
            Route::resource('patch-sizes', PatchSizesController::class)
                ->except(['show'])
                ->parameters(['patch-sizes' => 'patchSize']);
            Route::resource('magnifications', MagnificationsController::class)
                ->except(['show']);
        });
    });
});
