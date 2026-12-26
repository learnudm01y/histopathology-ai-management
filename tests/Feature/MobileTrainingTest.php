<?php

namespace Tests\Feature;

use App\Models\TrainingRun;
use App\Models\User;
use App\Services\MobileTrainingMonitor;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/** The Mobile Training page: what it stores from the machine, what it shows, and what it does when the machine is silent. */
class MobileTrainingTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Schema::create('users', function (Blueprint $t) {
            $t->id(); $t->string('name'); $t->string('email'); $t->string('password'); $t->rememberToken(); $t->timestamps();
        });
        Schema::create('servers_names', function (Blueprint $t) {
            $t->id(); $t->string('name'); $t->string('runpod_api_key')->nullable(); $t->timestamps();
        });
        Schema::create('data_sources', function (Blueprint $t) {
            $t->id(); $t->string('name'); $t->string('full_name')->nullable(); $t->string('base_url')->nullable(); $t->text('description')->nullable();
            $t->boolean('is_active')->default(true); $t->timestamps();
        });
        Schema::create('training_runs', function (Blueprint $t) {
            $t->id();
            foreach (['training_head_id', 'feature_model_id', 'server_id', 'organ_id'] as $c) { $t->unsignedBigInteger($c)->nullable(); }
            $t->string('status')->default('pending'); $t->integer('sample_count')->default(0); $t->string('label_type'); $t->json('label_map')->nullable();
            $t->string('model_type'); $t->integer('epochs'); $t->decimal('learning_rate', 10, 8); $t->integer('n_classes');
            $t->boolean('use_class_weights')->default(true); $t->boolean('hierarchy_consistent_inference')->default(true);
            $t->json('metrics')->nullable(); $t->string('gdrive_output_dir')->nullable(); $t->string('model_gdrive_path')->nullable();
            $t->timestamp('started_at')->nullable(); $t->timestamp('finished_at')->nullable(); $t->timestamps();
        });
        DB::table('servers_names')->insert(['name' => 'pod', 'runpod_api_key' => 'secret-key']);
        config(['mobile_training.pod_id' => 'pod1']);
        Http::preventStrayRequests();
        Process::preventStrayProcesses();
    }

    private function machine(string $status = 'RUNNING'): void
    {
        Http::fake(['api.runpod.io/*' => Http::response(['data' => ['myself' => ['pods' => [[
            'id' => 'pod1', 'desiredStatus' => $status, 'machine' => ['gpuDisplayName' => 'RTX A5000'],
            'runtime' => $status === 'RUNNING' ? ['ports' => [['ip' => '192.0.2.1', 'isIpPublic' => true, 'privatePort' => 22, 'publicPort' => 2222]]] : null,
        ]]]]])]);
    }

    private function feed(array $seeds, ?array $evaluation = null): array
    {
        return ['utc' => now()->toIso8601String(), 'gpu' => ['name' => 'RTX A5000', 'load_percent' => 99], 'log' => ['<b>line</b>'],
            'experiments' => ['exp5_more_data' => ['config' => ['epochs' => 30, 'lr' => 0.1, 'field_um' => 64], 'seeds' => $seeds,
                'evaluation' => $evaluation, 'colour_only' => 0.77, 'decisions' => []]]];
    }

    private function repeat(string $state, int $rounds, ?array $status = null): array
    {
        return ['state' => $state, 'status' => $status, 'started_utc' => '2026-12-25T02:48:00+00:00', 'ended_utc' => $state === 'finished' ? '2026-12-25T04:10:00+00:00' : null,
            'history' => array_map(fn ($e) => ['epoch' => $e, 'loss' => 1 / $e, 'train_accuracy' => 0.9, 'score' => 0.9, 'seconds' => 100, 'stanford_large' => 0.9, 'crcval7k' => 0.8], $rounds ? range(1, $rounds) : [])];
    }

    public function test_only_signed_in_users_see_it(): void
    {
        $this->get('/admin/mobile-training')->assertRedirect('/admin/login');
        $this->getJson('/admin/mobile-training/status')->assertUnauthorized();
    }

    public function test_a_running_training_is_stored_once_and_shown(): void
    {
        $this->machine();
        Process::fake(['*' => Process::result(json_encode($this->feed([
            's0' => $this->repeat('finished', 30),
            's1' => $this->repeat('running', 14, ['state' => 'training', 'epoch' => 15, 'epochs' => 30, 'step' => 50, 'steps' => 100, 'loss' => 0.12, 'images_per_second' => 4000]),
        ])))]);

        $this->artisan('mobile-training:sync')->assertSuccessful();
        $this->artisan('mobile-training:sync')->assertSuccessful();

        $run = TrainingRun::sole();
        $this->assertSame('processing', $run->status);
        $this->assertSame(660000, $run->sample_count);
        $this->assertNull($run->model_gdrive_path);          // would list it among the slide models

        $this->actingAs(new User(['name' => 'a']));
        $e = $this->getJson('/admin/mobile-training/status')->assertOk()->assertJsonPath('active', 'exp5_more_data')
            ->assertJsonPath('fresh', true)->assertJsonPath('problem', null)->json('experiments.0');
        $this->assertEquals(49.4, $e['percent']);             // 30 + 14.5 of 90 rounds
        $this->assertSame(4550, $e['seconds_left']);
        $this->assertSame(['repeat' => 2, 'epoch' => 15], ['repeat' => $e['current']['repeat'], 'epoch' => $e['current']['epoch']]);
        $this->get('/admin/mobile-training')->assertOk()->assertSee('Mobile Training')->assertDontSee('<b>line</b>', false)->assertDontSee('secret-key');
    }

    public function test_a_finished_training_shows_its_scores_and_keeps_what_was_stored(): void
    {
        $summary = ['stanford_large' => ['headline' => ['macro_f1' => ['mean' => 0.97, 'sd' => 0.01]], 'full_9class' => ['macro_f1' => ['mean' => 0.9, 'sd' => 0]],
            'coverage' => ['mean' => 0.8], 'risk' => ['mean' => 0.08], 'recall' => ['STR' => ['mean' => 0.95]]], 'crcval7k' => ['skipped' => 'x']];
        TrainingRun::forceCreate(['status' => 'processing', 'label_type' => 'tissue_tile', 'model_type' => 'small_cnn', 'epochs' => 30, 'learning_rate' => 0.1, 'n_classes' => 9,
            'gdrive_output_dir' => 'drive:x', 'metrics' => ['project' => 'mobile-training', 'experiment' => 'exp5_more_data', 'code_commit' => 'abc']]);

        app(MobileTrainingMonitor::class)->store($this->feed(array_fill_keys(['s0', 's1', 's2'], $this->repeat('finished', 30)), $summary));

        $run = TrainingRun::sole();
        $this->assertSame(['completed', 'abc', 'drive:x'], [$run->status, $run->metrics['code_commit'], $run->gdrive_output_dir]);
        $this->assertNotNull($run->finished_at);
        $e = app(MobileTrainingMonitor::class)->page()['experiments'][0];
        $this->assertSame([0.97, 0.95, null], [$e['outside']['score'], $e['outside']['recall']['STR'], $e['same_source']]);
        $this->assertSame(0.08, $e['outside']['error']);
        $this->assertFalse($e['active']);
    }

    public function test_done_but_not_evaluated_is_still_in_progress(): void
    {
        app(MobileTrainingMonitor::class)->store($this->feed(array_fill_keys(['s0', 's1', 's2'], $this->repeat('finished', 30))));
        $this->assertSame('processing', TrainingRun::sole()->status);
    }

    public function test_a_silent_machine_is_reported_without_losing_the_last_state_or_the_key(): void
    {
        $this->machine();
        Process::fake(['*' => Process::result('', 'refused', 255)]);
        Cache::forever('mobile-training.snapshot', ['feed_at' => now()->subHour()->toIso8601String(), 'log' => ['old']]);

        $this->artisan('mobile-training:sync')->assertFailed();
        $page = app(MobileTrainingMonitor::class)->page();
        $this->assertStringContainsString('could not be read', $page['problem']);
        $this->assertSame([false, ['old']], [$page['fresh'], $page['log']]);

        Http::swap(new \Illuminate\Http\Client\Factory());
        Http::fake(fn () => throw new \Exception('https://api.runpod.io/graphql?api_key=secret-key failed'));
        $this->assertStringNotContainsString('secret-key', app(MobileTrainingMonitor::class)->sync()['problem']);
    }

    public function test_with_no_machine_between_rounds_nothing_is_asked_and_nothing_is_wrong(): void
    {
        config(['mobile_training.pod_id' => null]);
        Http::fake();

        $this->artisan('mobile-training:sync')->expectsOutput('The machine is off.')->assertSuccessful();

        Http::assertNothingSent();
        $this->assertNull(app(MobileTrainingMonitor::class)->snapshot()['problem']);
    }

    public function test_a_stopped_machine_leaves_the_training_paused(): void
    {
        app(MobileTrainingMonitor::class)->store($this->feed(['s0' => $this->repeat('running', 3)]));
        $this->machine('EXITED');
        $this->artisan('mobile-training:sync')->assertSuccessful();
        $page = app(MobileTrainingMonitor::class)->page();
        $this->assertNull($page['active']);
        $this->assertSame('Paused, the machine is off', $page['experiments'][0]['phase']);
    }
}
