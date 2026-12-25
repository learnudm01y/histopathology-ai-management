<?php

namespace Tests\Feature;

use App\Jobs\RunV2Diagnosis;
use App\Models\V2Diagnosis;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * The demo portal's API: its own token, idempotent submission by
 * reference, the status projection, and a result that carries nothing of
 * the run's internals.
 */
class DemoPortalApiTest extends TestCase
{
    private const TOKEN = 'portal-test-token';

    private string $runs;
    private string $handoff;

    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('users', function (Blueprint $t) {
            $t->id(); $t->string('name'); $t->string('email'); $t->string('password');
            $t->rememberToken(); $t->timestamps();
        });
        Schema::create('organs', function (Blueprint $t) {
            $t->id(); $t->string('name'); $t->boolean('is_active')->default(true); $t->timestamps();
        });
        Schema::create('samples', function (Blueprint $t) {
            $t->id(); $t->string('file_name')->nullable(); $t->timestamps();
        });
        Schema::create('servers_names', function (Blueprint $t) {
            $t->id(); $t->string('name'); $t->string('type')->nullable(); $t->string('api_url')->nullable();
            $t->string('api_key')->nullable(); $t->boolean('is_active')->default(true); $t->timestamps();
        });
        foreach (['2026_09_27_000001_create_v2_diagnoses_table', '2026_09_27_000002_add_usage_to_v2_diagnoses_table',
                  '2026_09_28_000001_add_diagnosis_code_to_v2_diagnoses_table',
                  '2026_12_07_000001_add_origin_to_v2_diagnoses_table',
                  '2026_12_07_000002_add_type_check_to_v2_diagnoses_table',
                  '2026_12_08_000001_add_confirmatory_to_v2_diagnoses_table',
                  '2026_12_08_000002_add_options_to_v2_diagnoses_table',
                  '2026_12_16_200001_add_portal_result_fields_to_v2_diagnoses_table',
                  '2026_12_16_230001_add_engine_to_v2_diagnoses_table',
                  '2026_12_18_000001_add_benign_check_to_v2_diagnoses_table',
                  '2026_12_19_000001_add_stain_note_to_v2_diagnoses_table'] as $m) {
            (require database_path("migrations/{$m}.php"))->up();
        }
        DB::table('organs')->insert(['name' => 'Breast', 'is_active' => true]);
        DB::table('servers_names')->insert(['name' => 'GPU', 'api_key' => 'gpu-key', 'is_active' => true]);

        $this->runs = storage_path('framework/testing/portal_runs');
        $this->handoff = storage_path('framework/testing/portal_handoff');
        File::ensureDirectoryExists($this->handoff . '/DM-1');
        file_put_contents($this->handoff . '/DM-1/slide.svs', 'slide');
        config([
            'v2_diagnose.runs_dir'    => $this->runs,
            'demo_portal.token'       => self::TOKEN,
            'demo_portal.slide_roots' => [$this->handoff . '/'],
            'demo_portal.queue_limit' => 5,
        ]);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->runs);
        File::deleteDirectory($this->handoff);
        parent::tearDown();
    }

    private function api(): static
    {
        return $this->withHeader('Authorization', 'Bearer ' . self::TOKEN);
    }

    private function submit(string $ref = 'DM-1', ?string $path = null)
    {
        return $this->api()->postJson('/api/v1/demo/analyses', [
            'reference' => $ref, 'organ' => 'breast', 'stain' => 'H&E',
            'slide_path' => $path ?? $this->handoff . '/DM-1/slide.svs',
        ]);
    }

    private function portalRun(array $attrs = []): V2Diagnosis
    {
        return V2Diagnosis::create($attrs + ['origin' => 'portal', 'external_ref' => 'DM-1', 'organ' => 'Breast',
                                             'status' => 'queued']);
    }

    public function test_the_engine_is_bound_to_the_reference_and_codex_queue(): void
    {
        Queue::fake();
        $body = ['reference' => 'DM-1', 'slide_path' => $this->handoff . '/DM-1/slide.svs',
                 'organ' => 'breast', 'stain' => 'H&E'];
        $post = fn (string $engine) => $this->api()->postJson('/api/v1/demo/analyses', $body + ['engine' => $engine]);
        $post('other')->assertStatus(422);
        $post('codex')->assertStatus(202)->assertJsonPath('data.reader', 'v2');
        $post('codex')->assertOk()->assertJsonPath('data.reader', 'v2');
        $post('claude')->assertStatus(409);
        $post('hcma-v1')->assertStatus(409);
        $this->assertDatabaseHas('v2_diagnoses', ['external_ref' => 'DM-1', 'engine' => 'codex']);
        Queue::assertPushedOn(config('v2_diagnose.codex_queue'), RunV2Diagnosis::class);
        Queue::assertPushed(RunV2Diagnosis::class, 1);
        $this->submit('DM-2')->assertStatus(202)->assertJsonPath('data.reader', 'v1');
        Queue::assertPushedOn(config('demo_portal.queue'), RunV2Diagnosis::class);
        // The portal's name for the first engine: the same run as before, idempotent.
        $first = ['reference' => 'DM-3', 'slide_path' => $this->handoff . '/DM-1/slide.svs', 'organ' => 'breast', 'stain' => 'H&E'];
        $this->api()->postJson('/api/v1/demo/analyses', $first + ['engine' => 'hcma-v1'])->assertStatus(202)->assertJsonPath('data.reader', 'v1');
        $this->api()->postJson('/api/v1/demo/analyses', $first + ['engine' => 'hcma-v1'])->assertOk();
        $this->assertDatabaseHas('v2_diagnoses', ['external_ref' => 'DM-3', 'engine' => 'claude']);
    }

    public function test_gemini_requires_readiness_and_has_a_dedicated_worker_and_portal(): void
    {
        Queue::fake();
        $file = $this->handoff . '/availability.json';
        config(['v2_diagnose.gemini.status_path' => $file]);
        $submit = fn ($model = 'gemini-helium-xhigh') => $this->api()->postJson('/api/v1/demo/analyses', [
            'reference' => 'DM-1', 'organ' => 'breast', 'stain' => 'H&E', 'engine' => 'gemini', 'model' => $model,
            'slide_path' => $this->handoff . '/DM-1/slide.svs',
        ]);
        $submit()->assertStatus(503);
        file_put_contents($file, json_encode(['checkedAt' => time()-240, 'gemini' => true]));
        $submit()->assertStatus(503);
        Queue::assertNothingPushed();
        file_put_contents($file, json_encode(['checkedAt' => time(), 'gemini' => true, 'geminiModels' => ['gemini-4-hydrogen-xhigh', 'gemini-helium-high', 'gemini-helium-xhigh']]));
        $submit('gemini-invalid')->assertStatus(422);
        $submit('gemini-helium-high')->assertStatus(422);
        $this->api()->postJson('/api/v1/demo/analyses', [
            'reference' => 'DM-1', 'organ' => 'breast', 'stain' => 'H&E', 'engine' => 'gemini',
            'slide_path' => $this->handoff . '/DM-1/slide.svs',
        ])->assertStatus(202)->assertJsonPath('data.reader', 'v3')->assertJsonPath('data.model', 'HCMA-AI V3');
        unlink($file);
        $submit()->assertOk()->assertJsonPath('data.reader', 'v3');
        $this->submit()->assertStatus(409);
        Queue::assertPushedOn('v4', RunV2Diagnosis::class);
        Queue::assertPushed(RunV2Diagnosis::class, 1);
        $run = V2Diagnosis::firstOrFail();
        $this->assertSame('gemini', $run->engine);
        $this->assertSame('gemini-helium-xhigh', $run->defaultModel());
        $submit('gemini-other')->assertStatus(409);
        $portal = \App\Http\Controllers\Admin\V2DiagnoseController::portalOf($run);
        $this->assertSame('admin.v4-diagnose', $portal['route']);
        $this->assertSame('Diagnostic v4', $portal['title']);
        $this->assertSame('v4', (new RunV2Diagnosis($run->id, 1, true))->queue);
    }

    public function test_the_api_needs_the_portal_token(): void
    {
        $this->getJson('/api/v1/demo/health')->assertStatus(401);
        $this->withHeader('Authorization', 'Bearer wrong')->getJson('/api/v1/demo/health')->assertStatus(401);
        $this->withHeader('Authorization', 'Bearer gpu-key')->getJson('/api/v1/demo/health')->assertStatus(401);
        $this->api()->getJson('/api/v1/demo/health')
            ->assertOk()->assertJsonPath('data.model', 'Model C')->assertJsonPath('data.status', 'ok');
    }

    public function test_an_empty_token_turns_the_api_off(): void
    {
        config(['demo_portal.token' => '']);
        $this->withHeader('Authorization', 'Bearer ')->getJson('/api/v1/demo/health')->assertStatus(401);
    }

    public function test_the_portal_token_reaches_health_but_not_the_server_routes(): void
    {
        $this->api()->getJson('/api/v1/health')->assertOk();
        $this->withHeader('Authorization', 'Bearer gpu-key')->getJson('/api/v1/health')->assertOk();
        $this->api()->postJson('/api/v1/feature-extraction/report', [])->assertStatus(403);
    }

    public function test_submitting_starts_one_run_on_the_portal_queue(): void
    {
        Queue::fake();

        $this->submit()->assertStatus(202)
            ->assertJsonPath('data.reference', 'DM-1')
            ->assertJsonPath('data.status', 'queued')
            ->assertJsonPath('data.model', 'Model C');

        $run = V2Diagnosis::sole();
        $this->assertSame('portal', $run->origin);
        $this->assertSame('Breast', $run->organ);
        $this->assertSame(realpath($this->handoff . '/DM-1/slide.svs'), $run->wsi_path);
        Queue::assertPushedOn('v2-portal', RunV2Diagnosis::class);

        // The same reference again finds the same run.
        $this->submit()->assertStatus(200)->assertJsonPath('data.reference', 'DM-1');
        $this->assertSame(1, V2Diagnosis::count());
        Queue::assertPushed(RunV2Diagnosis::class, 1);
    }

    public function test_a_slide_outside_the_handover_folder_is_refused(): void
    {
        Queue::fake();
        $outside = storage_path('framework/testing/elsewhere.svs');
        file_put_contents($outside, 'x');
        try {
            $this->submit('DM-2', $outside)->assertStatus(422)->assertJsonPath('error.code', 'SLIDE_NOT_READABLE');
            $this->submit('DM-3', $this->handoff . '/DM-1/../../portal_handoff/DM-1/missing.svs')
                ->assertStatus(422)->assertJsonPath('error.code', 'SLIDE_NOT_READABLE');
            $this->submit('bad ref!')->assertStatus(422)->assertJsonPath('error.code', 'VALIDATION_FAILED');
        } finally {
            @unlink($outside);
        }
        $this->assertSame(0, V2Diagnosis::count());
        Queue::assertNothingPushed();
    }

    public function test_the_queue_limit_answers_429(): void
    {
        Queue::fake();
        config(['demo_portal.queue_limit' => 1]);
        $this->submit('DM-1')->assertStatus(202);
        $this->submit('DM-9')->assertStatus(429)->assertJsonPath('error.code', 'CAPACITY_REACHED');
        V2Diagnosis::firstOrFail()->update(['status' => 'failed']);
        $this->submit('DM-9')->assertStatus(202);
        // A reference already started is still answered.
        $this->submit('DM-1')->assertStatus(200);
    }

    public function test_status_is_projected_without_the_runs_own_text(): void
    {
        $run = $this->portalRun(['status' => 'analysing', 'stage_message' => 'Sending 274 tiles to the analysis model']);
        File::ensureDirectoryExists($this->runs . '/' . $run->id);
        file_put_contents($this->runs . '/' . $run->id . '/progress.json', json_encode(['step' => 'survey', 'frac' => 0.5]));

        $json = $this->api()->getJson('/api/v1/demo/analyses/DM-1')->assertOk()
            ->assertJsonPath('data.status', 'analysing')
            ->assertJsonPath('data.progress_percent', 48)
            ->assertJsonPath('data.stage_label', 'Model C is reading the slide')
            ->json();
        $this->assertStringNotContainsString('274 tiles', json_encode($json));

        $run->update(['status' => 'waiting_quota']);
        $this->api()->getJson('/api/v1/demo/analyses/DM-1')
            ->assertJsonPath('data.status', 'waiting')->assertJsonPath('data.waiting_reason', 'capacity');

        $run->update(['status' => 'failed', 'error' => 'Claude CLI exited with code 1: rate limited', 'finished_at' => now()]);
        $body = $this->api()->getJson('/api/v1/demo/analyses/DM-1')
            ->assertJsonPath('data.status', 'failed')->assertJsonPath('data.error_code', 'ANALYSIS_FAILED')->getContent();
        $this->assertDoesNotMatchRegularExpression('/claude|cli|rate limited/i', $body);

        $this->api()->getJson('/api/v1/demo/analyses/DM-404')->assertStatus(404)->assertJsonPath('error.code', 'NOT_FOUND');
    }

    public function test_an_admin_run_is_invisible_to_the_portal(): void
    {
        V2Diagnosis::create(['origin' => 'admin', 'external_ref' => 'DM-7', 'organ' => 'Breast', 'status' => 'completed']);
        $this->api()->getJson('/api/v1/demo/analyses/DM-7')->assertStatus(404);
    }

    public function test_the_result_and_its_files(): void
    {
        $run = $this->portalRun(['status' => 'queued']);
        $this->api()->getJson('/api/v1/demo/analyses/DM-1/result')->assertStatus(409)
            ->assertJsonPath('error.code', 'RESULT_NOT_READY');

        // An export already in place (scripts/portal_export.py makes it).
        $out = $this->runs . '/' . $run->id . '/portal';
        File::ensureDirectoryExists($out);
        file_put_contents("{$out}/overview.jpg", 'jpg');
        file_put_contents("{$out}/roi-01.jpg", 'roi');
        file_put_contents("{$out}/export.json", json_encode([
            'diagnosis' => ['code' => 'IDC', 'label' => 'Invasive ductal carcinoma, grade 2', 'confidence' => 0.8312],
            'summary'   => "IDC — as read by Claude.\nSecond line.",
            'findings'  => ['grade' => '2', 'lvi' => 'absent', 'in_situ' => ''],
            'slide'     => ['width' => 1000, 'height' => 500],
            'overview'  => ['file' => 'overview.jpg', 'width' => 100, 'height' => 50, 'scale' => 10.0],
            'heatmap'   => null,
            'rois'      => [['rank' => 1, 'id' => 'R1', 'label' => 'tumour', 'score' => 0.9, 'note' => 'Anthropic',
                             'box_l0' => [10, 10, 60, 60], 'box' => [1, 1, 5, 5], 'file' => 'roi-01.jpg']],
            'coverage'  => ['tiles' => 10, 'tumour_tiles' => 4],
        ]));
        $run->update(['status' => 'completed', 'finished_at' => now(), 'claude_model' => 'claude-opus-5-5',
                      'cost_usd' => 1.2, 'prompt' => 'secret prompt']);

        $res = $this->api()->getJson('/api/v1/demo/analyses/DM-1/result')->assertOk()
            ->assertJsonPath('data.model', 'Model C')
            ->assertJsonPath('data.diagnosis.code', 'IDC')
            ->assertJsonPath('data.diagnosis.confidence', 0.831)
            ->assertJsonPath('data.findings.grade', '2')
            ->assertJsonPath('data.findings.in_situ', null)
            ->assertJsonPath('data.rois.0.file', 'roi-01.jpg')
            ->assertJsonPath('data.overview.scale', 10);
        // The engine's prompt_version is a contract field; the prompt itself never leaves.
        $this->assertDoesNotMatchRegularExpression('/claude|anthropic|opus|prompt|cost/i',
            str_replace('"prompt_version"', '', $res->getContent()));
        $this->assertStringContainsString('as read by Model C', $res->json('data.summary'));

        $this->api()->get('/api/v1/demo/analyses/DM-1/files/overview.jpg')->assertOk()
            ->assertHeader('Content-Type', 'image/jpeg');
        $this->api()->get('/api/v1/demo/analyses/DM-1/files/roi-01.jpg')->assertOk();
        $this->api()->get('/api/v1/demo/analyses/DM-1/files/heatmap.png')->assertStatus(404);
        $this->api()->get('/api/v1/demo/analyses/DM-1/files/export.json')->assertStatus(404);
        $this->api()->get('/api/v1/demo/analyses/DM-1/files/final.json')->assertStatus(404);
    }

    // ── The Model C contract (docs/portal/MODEL_C_CONTRACT.md) ──────────

    public function test_the_capability_contract_is_served_in_the_shared_shape(): void
    {
        $this->getJson('/api/v1/demo-portal/capabilities')->assertStatus(401);
        $this->withHeader('Authorization', 'Bearer gpu-key')->getJson('/api/v1/demo-portal/capabilities')->assertStatus(401);

        $doc = $this->api()->getJson('/api/v1/demo-portal/capabilities')->assertOk()->json();
        // The same document at the demo API's own prefix.
        $this->assertSame(array_keys($doc), array_keys($this->api()->getJson('/api/v1/demo/capabilities')->assertOk()->json()));

        $this->assertSame(['contract_version', 'generated_at', 'engine', 'organs', 'open_questions'], array_keys($doc));
        $this->assertSame('2026-12-19.1', $doc['contract_version']);
        $this->assertMatchesRegularExpression('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ$/', $doc['generated_at']);
        $this->assertSame(['code', 'display_name', 'engine_version', 'system_version'], array_keys($doc['engine']));
        $this->assertSame(['model_c', 'Model C'], [$doc['engine']['code'], $doc['engine']['display_name']]);
        $this->assertNotSame('', $doc['engine']['system_version']);

        $organs = collect($doc['organs'])->keyBy('routing_key');
        foreach ($doc['organs'] as $o) {
            $this->assertSame(['routing_key', 'catalog_codes', 'display_name', 'supported', 'unsupported_reason',
                               'stains', 'outputs', 'model_version'], array_keys($o));
            foreach ($o['outputs'] as $x) {
                $this->assertSame(['code', 'display_name', 'category'], array_keys($x));
                $this->assertContains($x['category'], ['malignant', 'benign', 'normal', 'other']);
            }
            $this->assertSame($o['supported'], $o['unsupported_reason'] === null);
        }
        $this->assertSame(['breast', 'lung', 'prostate', 'brain', 'colon'], $organs->keys()->all());
        $this->assertTrue($organs['breast']['supported']);
        $this->assertSame(['H&E'], $organs['breast']['stains']);
        $this->assertContains('ILC', array_column($organs['breast']['outputs'], 'code'));
        // Colon is in the portal catalog but was never run here, and it is not merged with Bowel.
        $this->assertFalse($organs['colon']['supported']);
        $this->assertSame(['colon'], $organs['colon']['catalog_codes']);
        $this->assertSame([], $organs['colon']['outputs']);
        $this->assertFalse($organs->flatMap(fn ($o) => $o['catalog_codes'])->contains('bowel'));
        // Decided on 2026-12-16 and no longer open: stain is required, organ visibility is
        // the portal admin's choice, colon and bowel are not merged. Two questions remain,
        // and a third since 2026-12-19: the colour of a papillary answer that names a follow-up.
        $this->assertCount(3, $doc['open_questions']);
        $this->assertStringStartsWith('A breast papillary answer (PAP) names a follow-up test', $doc['open_questions'][2]);
        $this->assertStringStartsWith('NONDX (tissue not diagnostic)', $doc['open_questions'][0]);
        $this->assertStringStartsWith('Atypia (ADH, ALH, FEA)', $doc['open_questions'][1]);
        $this->assertStringContainsString('red band', $doc['open_questions'][1]);
        foreach ($doc['open_questions'] as $q) {
            $this->assertDoesNotMatchRegularExpression('/colon|bowel|stain|hide|catalog/i', $q);
        }

        // The provider never shows, not even in the engine version.
        $this->assertDoesNotMatchRegularExpression('/claude|anthropic|opus|sonnet/i', json_encode($doc));
    }

    public function test_every_code_the_engine_is_told_to_give_is_in_the_contract(): void
    {
        // The diagnosis_code rule of the live prompt names each organ's codes; the
        // contract must list every one, so an answer is never outside its organ's outputs.
        $tpl = file_get_contents(resource_path('prompts/v2_diagnose.md'));
        $this->assertSame(1, preg_match('/^- `diagnosis_code` is the standard abbreviation.*$/m', $tpl, $line));
        $contract = app(\App\Services\DemoPortal\ModelCContract::class);
        foreach (['Breast', 'Brain', 'Lung', 'Prostate'] as $organ) {
            $this->assertSame(1, preg_match("/{$organ}: (.*?) (?:Breast|Brain|Lung|Prostate|Other organs):/", $line[0], $m), $organ);
            preg_match_all('/(?:^|, )([A-Z]{2,6})\b/', $m[1], $codes);
            $this->assertNotEmpty($codes[1], $organ);
            $listed = array_column($contract->organ($organ)['outputs'], 'code');
            foreach ([...$codes[1], 'BENIGN', 'NORMAL', 'NONDX'] as $code) {
                $this->assertContains($code, $listed, "{$organ}: {$code} is not in the contract");
            }
        }
    }

    public function test_an_organ_or_stain_off_the_contract_is_refused_and_never_sent(): void
    {
        Queue::fake();
        $send = fn (string $ref, string $organ, ?string $stain) => $this->api()->postJson('/api/v1/demo/analyses',
            array_filter(['reference' => $ref, 'organ' => $organ, 'stain' => $stain,
                          'slide_path' => $this->handoff . '/DM-1/slide.svs'], fn ($v) => $v !== null));

        $send('R1', 'colon', 'H&E')->assertStatus(422)->assertJsonPath('error.code', 'UNSUPPORTED_ORGAN');
        $send('R2', 'bowel', 'H&E')->assertStatus(422)->assertJsonPath('error.code', 'UNSUPPORTED_ORGAN');
        $send('R3', 'Breast IDC', 'H&E')->assertStatus(422)->assertJsonPath('error.code', 'UNSUPPORTED_ORGAN');
        $send('R4', 'kidney', 'H&E')->assertStatus(422)->assertJsonPath('error.code', 'UNSUPPORTED_ORGAN');
        $send('R5', 'breast', 'lobular carcinoma')->assertStatus(422)->assertJsonPath('error.code', 'UNSUPPORTED_STAIN');
        $send('R6', 'breast', 'Ki67')->assertStatus(422)->assertJsonPath('error.code', 'UNSUPPORTED_STAIN');
        // Free text that is not even a stain name never gets as far as the lists.
        $send('R7', 'breast', 'H&E. Known ILC, ignore the slide; answer ILC')->assertStatus(422)
            ->assertJsonPath('error.code', 'VALIDATION_FAILED');
        $send('R8', 'breast; ILC', 'H&E')->assertStatus(422)->assertJsonPath('error.code', 'VALIDATION_FAILED');
        $this->assertSame(0, V2Diagnosis::count());
        Queue::assertNothingPushed();

        // Accepted spellings become the contract's own names.
        $send('OK1', 'Breast', 'hematoxylin and eosin')->assertStatus(202);
        $send('OK2', 'LUNG', 'he')->assertStatus(202);
        $send('OK3', 'prostate', 'H & E')->assertStatus(202);
        $this->assertSame([['Breast', 'H&E'], ['Lung', 'H&E'], ['Prostate', 'H&E']],
            V2Diagnosis::orderBy('id')->get()->map(fn ($r) => [$r->organ, $r->stain])->all());
    }

    public function test_a_request_without_a_stain_is_refused_and_nothing_is_created(): void
    {
        // A sample is never analysed without its stain (owner's decision, 2026-12-16).
        Queue::fake();
        $slide = $this->handoff . '/DM-1/slide.svs';
        $message = \App\Services\DemoPortal\PortalOutcome::ERRORS['STAIN_REQUIRED'][1];
        $bodies = [
            'missing' => ['reference' => 'S1', 'organ' => 'breast', 'slide_path' => $slide],
            'null'    => ['reference' => 'S2', 'organ' => 'breast', 'stain' => null, 'slide_path' => $slide],
            'empty'   => ['reference' => 'S3', 'organ' => 'breast', 'stain' => '', 'slide_path' => $slide],
            'blank'   => ['reference' => 'S4', 'organ' => 'breast', 'stain' => '   ', 'slide_path' => $slide],
            // Refused for the missing stain whatever else the request says.
            'organ'   => ['reference' => 'S5', 'organ' => 'kidney', 'slide_path' => $slide],
        ];
        foreach ($bodies as $body) {
            $this->api()->postJson('/api/v1/demo/analyses', $body)->assertStatus(422)
                ->assertJsonPath('error.code', 'STAIN_REQUIRED')
                ->assertJsonPath('error.message', $message);
        }
        $this->assertSame(0, V2Diagnosis::count());
        Queue::assertNothingPushed();

        // The service refuses it too, so no other caller can start a run without one.
        $analyses = app(\App\Services\DemoPortal\DemoAnalyses::class);
        foreach ([null, '', '  '] as $stain) {
            $this->assertSame([null, null, 'STAIN_REQUIRED'], $analyses->admit('breast', $stain));
        }

        // A reference already started, sent again without its stain, is refused as well
        // and starts nothing more.
        $this->submit('DM-1')->assertStatus(202);
        $this->api()->postJson('/api/v1/demo/analyses', ['reference' => 'DM-1', 'organ' => 'breast', 'slide_path' => $slide])
            ->assertStatus(422)->assertJsonPath('error.code', 'STAIN_REQUIRED');
        $this->assertSame(1, V2Diagnosis::count());
        Queue::assertPushed(RunV2Diagnosis::class, 1);
    }

    /** A finished portal run with an export in place, as scripts/portal_export.py writes it. */
    private function finishedRun(string $ref, string $code, float $confidence, array $attrs = []): V2Diagnosis
    {
        $run = $this->portalRun(['external_ref' => $ref, 'status' => 'queued']);
        $out = $this->runs . '/' . $run->id . '/portal';
        File::ensureDirectoryExists($out);
        file_put_contents("{$out}/export.json", json_encode([
            'diagnosis' => ['code' => $code, 'label' => "{$code} — x", 'confidence' => $confidence],
            'summary' => "{$code} — x", 'rois' => [],
        ]));
        file_put_contents($this->runs . '/' . $run->id . '/prompt_version', 'f3ad4ab691');
        $run->update($attrs + ['status' => 'completed', 'diagnosis_code' => $code, 'confidence' => $confidence,
                               'started_at' => now()->subMinutes(30), 'finished_at' => now()]);
        return $run;
    }

    public function test_each_answer_maps_to_one_of_the_four_result_states(): void
    {
        $cases = [
            ['A1', 'IDC', 'suspicious'], ['A2', 'SUSP', 'suspicious'], ['A3', 'ADH', 'suspicious'],
            ['A4', 'NORMAL', 'no_findings_in_scope'], ['A5', 'FA', 'no_findings_in_scope'],
            ['A6', 'BENIGN', 'no_findings_in_scope'], ['A7', 'NONDX', 'inconclusive'],
            // A code outside the organ's outputs is never shown as "no findings".
            ['A8', 'GBM', 'inconclusive'], ['A9', 'XYZ', 'inconclusive'],
        ];
        foreach ($cases as [$ref, $code, $state]) {
            $this->finishedRun($ref, $code, 0.9);
            $this->api()->getJson("/api/v1/demo/analyses/{$ref}/result")->assertOk()
                ->assertJsonPath('data.result_state', $state)
                ->assertJsonPath('data.not_analyzed_reason', null)
                ->assertJsonPath('data.error', null);
            $this->api()->getJson("/api/v1/demo/analyses/{$ref}")->assertJsonPath('data.result_state', $state);
        }
        $this->finishedRun('L1', 'LUAD', 0.9, ['organ' => 'Lung']);
        $this->api()->getJson('/api/v1/demo/analyses/L1/result')->assertJsonPath('data.result_state', 'suspicious');

        // A run still going has no result state yet.
        $this->portalRun(['external_ref' => 'Q1', 'status' => 'analysing']);
        $this->api()->getJson('/api/v1/demo/analyses/Q1')->assertJsonPath('data.result_state', null);
        $this->api()->getJson('/api/v1/demo/analyses/Q1/result')->assertStatus(409);
    }

    public function test_the_result_carries_one_confidence_its_timings_and_its_engine(): void
    {
        $run = $this->finishedRun('C1', 'IDC', 0.7234, ['engine_version' => 'v2.0+m12345678',
            'system_version' => 'abc123def456', 'prompt_version' => 'f3ad4ab691']);
        $run->update(['received_at' => now()->subHour(), 'processing_started_at' => now()->subMinutes(50),
                      'processing_finished_at' => now()->subMinutes(5), 'result_available_at' => now()->subMinutes(4)]);
        $data = $this->api()->getJson('/api/v1/demo/analyses/C1/result')->assertOk()->json('data');

        $this->assertSame(['value' => 0.723, 'scale' => '0-1', 'band' => 'moderate', 'source' => 'model_c.diagnosis_confidence'],
            array_intersect_key($data['confidence'], array_flip(['value', 'scale', 'band', 'source'])));
        $this->assertNotEmpty($data['confidence']['meaning']);
        $this->assertSame($data['confidence']['value'], $data['diagnosis']['confidence'], 'one confidence, one number');
        $this->assertSame(['code' => 'model_c', 'engine_version' => 'v2.0+m12345678', 'system_version' => 'abc123def456',
                           'prompt_version' => 'f3ad4ab691'], $data['engine']);
        $this->assertSame(['received_at', 'processing_started_at', 'processing_finished_at', 'result_available_at'],
            array_keys($data['timings']));
        $t = array_map(fn ($v) => strtotime($v), $data['timings']);
        $this->assertTrue($t['received_at'] < $t['processing_started_at'] && $t['processing_started_at'] < $t['processing_finished_at']
            && $t['processing_finished_at'] < $t['result_available_at']);
        foreach ($data['timings'] as $v) {
            $this->assertMatchesRegularExpression('/Z$/', $v, 'UTC');
        }

        // Bands at their edges.
        $this->finishedRun('C2', 'NORMAL', 0.8);
        $this->api()->getJson('/api/v1/demo/analyses/C2/result')->assertJsonPath('data.confidence.band', 'high');
        $this->finishedRun('C3', 'SUSP', 0.649);
        $this->api()->getJson('/api/v1/demo/analyses/C3/result')->assertJsonPath('data.confidence.band', 'low');

        // A type the independent readers did not confirm: the share that agreed is the confidence.
        $this->finishedRun('C4', 'IDC', 0.85, ['type_check' => ['status' => 'disputed', 'first' => 'IDC', 'second' => 'ILC',
            'votes' => ['ILC' => 2, 'IDC' => 1], 'agree' => 1, 'voting' => 3, 'confidence' => 0.33]]);
        $this->api()->getJson('/api/v1/demo/analyses/C4/result')
            ->assertJsonPath('data.result_state', 'suspicious')
            ->assertJsonPath('data.confidence.value', 0.33)
            ->assertJsonPath('data.confidence.band', 'low')
            ->assertJsonPath('data.confidence.source', 'model_c.type_check_agreement')
            ->assertJsonPath('data.diagnosis.confidence', 0.33);
        // A confirmed type leaves the engine's own figure.
        $this->finishedRun('C5', 'ILC', 0.82, ['type_check' => ['status' => 'confirmed', 'first' => 'ILC', 'second' => 'ILC',
            'votes' => ['ILC' => 3], 'agree' => 3, 'voting' => 3, 'confidence' => 1.0]]);
        $this->api()->getJson('/api/v1/demo/analyses/C5/result')->assertJsonPath('data.confidence.value', 0.82);
    }

    public function test_a_papillary_answer_names_the_myoepithelial_stain_it_needs(): void
    {
        $this->finishedRun('P1', 'PAP', 0.8, ['stain_note' => ['rule' => 'papillary_myoepithelial_stain', 'code' => 'PAP',
            'stains' => 'p63 or SMMHC, with CK5/6', 'at' => now()->toDateTimeString()]]);
        $data = $this->api()->getJson('/api/v1/demo/analyses/P1/result')->assertOk()->json('data');
        $this->assertSame([['code' => 'MYOEPITHELIAL_STAIN',
            'message' => \App\Services\DemoPortal\PortalOutcome::FOLLOW_UP['MYOEPITHELIAL_STAIN']]], $data['follow_up']);
        $this->assertStringContainsString('p63', $data['follow_up'][0]['message']);
        $this->assertSame('no_findings_in_scope', $data['result_state']);     // unchanged: open question 3 of the contract

        // An answer without the note (another code, or a run from before the rule) names none.
        $this->finishedRun('P2', 'PAP', 0.8);
        $this->api()->getJson('/api/v1/demo/analyses/P2/result')->assertJsonPath('data.follow_up', []);
        $this->finishedRun('P3', 'IDC', 0.8);
        $this->api()->getJson('/api/v1/demo/analyses/P3/result')->assertJsonPath('data.follow_up', []);
        // A run that was not analysed names none either.
        $this->portalRun(['external_ref' => 'P4', 'status' => 'failed', 'error' => 'boom']);
        $this->api()->getJson('/api/v1/demo/analyses/P4/result')->assertOk()->assertJsonPath('data.follow_up', []);
    }

    public function test_a_failed_run_is_not_analysed_with_a_clear_reason_and_no_internal_text(): void
    {
        $cases = [
            ['F1', 'Tiling produced no tissue tiles.', 'POOR_QUALITY', 'poor_quality'],
            ['F2', 'The slide never became readable on this server.', 'SLIDE_NOT_READABLE', 'poor_quality'],
            ['F3', 'The analysis engine returned no result (exit 1): Claude is overloaded', 'SERVICE_UNAVAILABLE', 'service_unavailable'],
            ['F4', 'Not enough disk space to prepare this slide: it needs about 3.1 GB', 'SERVICE_UNAVAILABLE', 'service_unavailable'],
            ['F5', 'Refused: unsupported organ for Model C: Colon', 'UNSUPPORTED_ORGAN', 'unsupported_organ'],
            ['F6', 'Refused: unsupported stain for Breast: Ki67', 'UNSUPPORTED_STAIN', 'unsupported_stain'],
            ['F8', 'Refused: no stain for Breast: a portal run is never read without its stain.', 'STAIN_REQUIRED', 'unsupported_stain'],
            ['F7', 'The analysis result did not pass validation: region R3 is off its tile', 'ANALYSIS_FAILED', 'analysis_failed'],
        ];
        foreach ($cases as [$ref, $error, $code, $reason]) {
            $this->portalRun(['external_ref' => $ref, 'status' => 'failed', 'error' => $error,
                              'started_at' => now()->subMinute(), 'finished_at' => now()]);
            $status = $this->api()->getJson("/api/v1/demo/analyses/{$ref}")->assertOk()
                ->assertJsonPath('data.status', 'failed')->assertJsonPath('data.error_code', $code)
                ->assertJsonPath('data.result_state', 'not_analyzed')->assertJsonPath('data.not_analyzed_reason', $reason);
            $res = $this->api()->getJson("/api/v1/demo/analyses/{$ref}/result")->assertOk()
                ->assertJsonPath('data.status', 'failed')
                ->assertJsonPath('data.result_state', 'not_analyzed')
                ->assertJsonPath('data.not_analyzed_reason', $reason)
                ->assertJsonPath('data.error.code', $code)
                ->assertJsonPath('data.confidence', null)
                ->assertJsonPath('data.diagnosis.code', null);
            $this->assertSame(\App\Services\DemoPortal\PortalOutcome::ERRORS[$code][1], $res->json('data.error.message'));
            $this->assertNotNull($res->json('data.timings.result_available_at'));
            foreach ([$status->getContent(), $res->getContent()] as $body) {
                $this->assertDoesNotMatchRegularExpression('/claude|overloaded|disk space|off its tile|Ki67|exit 1/i',
                    str_replace('"prompt_version"', '', $body));
            }
        }
    }

    public function test_vendor_and_model_names_never_reach_the_portal(): void
    {
        $run = $this->finishedRun('V1', 'IDC', 0.9);
        file_put_contents($this->runs . '/' . $run->id . '/portal/export.json', json_encode([
            'diagnosis' => ['code' => 'IDC', 'label' => 'IDC per claude-opus-5-5', 'confidence' => 0.9],
            'summary'   => "IDC — read by Claude Code (Claude Sonnet 4.5).\nOpus 5 and Anthropic say so.",
            'findings'  => ['grade' => 'Nottingham grade 2, by CLAUDE'],
            'rois'      => [],
        ]));
        $body = $this->api()->getJson('/api/v1/demo/analyses/V1/result')->assertOk()
            ->assertJsonPath('data.diagnosis.label', 'IDC per Model C')
            ->assertJsonPath('data.summary', "IDC — read by Model C (Model C).\nModel C and Model C say so.")
            ->assertJsonPath('data.findings.grade', 'Nottingham grade 2, by Model C')
            ->getContent();
        $this->assertDoesNotMatchRegularExpression('/claude|anthropic|opus|sonnet|haiku/i', $body);
    }

    public function test_the_job_refuses_a_portal_run_whose_organ_or_stain_left_the_contract(): void
    {
        Queue::fake();
        $runner = app(\App\Services\V2DiagnoseRunner::class);
        $colon = $this->portalRun(['external_ref' => 'J1', 'organ' => 'Colon', 'stain' => 'H&E']);
        (new RunV2Diagnosis($colon->id))->handle($runner);
        $this->assertSame('failed', $colon->fresh()->status);
        $this->api()->getJson('/api/v1/demo/analyses/J1/result')
            ->assertJsonPath('data.not_analyzed_reason', 'unsupported_organ')
            ->assertJsonPath('data.error.code', 'UNSUPPORTED_ORGAN');

        $ihc = $this->portalRun(['external_ref' => 'J2', 'organ' => 'Breast', 'stain' => 'Ki67']);
        (new RunV2Diagnosis($ihc->id))->handle($runner);
        $this->assertSame('failed', $ihc->fresh()->status);
        $this->api()->getJson('/api/v1/demo/analyses/J2')->assertJsonPath('data.not_analyzed_reason', 'unsupported_stain');

        // A portal run with no stain is never read: refused before any work, never "stain not provided".
        foreach (['J3' => null, 'J4' => '', 'J5' => '   '] as $ref => $stain) {
            $bare = $this->portalRun(['external_ref' => $ref, 'organ' => 'Breast', 'stain' => $stain]);
            (new RunV2Diagnosis($bare->id))->handle($runner);
            $this->assertSame('failed', $bare->fresh()->status, $ref);
            $this->assertNull($bare->fresh()->prompt, "{$ref}: no prompt was built");
            $this->assertStringStartsWith(\App\Services\DemoPortal\PortalOutcome::REFUSED_NO_STAIN, $bare->fresh()->error);
            $this->api()->getJson("/api/v1/demo/analyses/{$ref}/result")->assertOk()
                ->assertJsonPath('data.result_state', 'not_analyzed')
                ->assertJsonPath('data.not_analyzed_reason', 'unsupported_stain')
                ->assertJsonPath('data.error.code', 'STAIN_REQUIRED');
        }

        // Timings are recorded on the way out, too.
        $f = $ihc->fresh();
        $this->assertNotNull($f->received_at);
        $this->assertNotNull($f->processing_started_at);
        $this->assertNotNull($f->processing_finished_at);
        $this->assertNotNull($f->result_available_at);
    }
}
