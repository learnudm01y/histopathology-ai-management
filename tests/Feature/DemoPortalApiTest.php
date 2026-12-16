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
                  '2026_12_08_000002_add_options_to_v2_diagnoses_table'] as $m) {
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
            'demo_portal.daily_limit' => 5,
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

    public function test_the_daily_limit_answers_429(): void
    {
        Queue::fake();
        config(['demo_portal.daily_limit' => 1]);
        $this->submit('DM-1')->assertStatus(202);
        $this->submit('DM-9')->assertStatus(429)->assertJsonPath('error.code', 'CAPACITY_REACHED');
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
        $this->assertDoesNotMatchRegularExpression('/claude|anthropic|opus|prompt|cost/i', $res->getContent());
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
        $this->assertSame('2026-12-16.1', $doc['contract_version']);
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
        $this->assertNotEmpty($doc['open_questions']);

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
}
