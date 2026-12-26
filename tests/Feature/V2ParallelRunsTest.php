<?php

namespace Tests\Feature;

use App\Jobs\RunV2Diagnosis;
use App\Models\V2Diagnosis;
use App\Services\V2DiagnoseRunner;
use Illuminate\Support\Facades\File;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/**
 * Several portal analyses run side by side, one worker each. What they share
 * must hold up under that: the tiling slots, the usage limit and the sign-in.
 */
class V2ParallelRunsTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = storage_path('framework/testing/v2_heavy_' . bin2hex(random_bytes(4)));
        config(['v2_diagnose.heavy' => ['slots' => 1, 'wait' => 0, 'dir' => $this->dir, 'poll_ms' => 50]]);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->dir);
        parent::tearDown();
    }

    public function test_only_as_many_slides_are_cut_at_once_as_there_are_slots(): void
    {
        $runner = app(V2DiagnoseRunner::class);

        $first = $runner->heavySlot();
        try {
            $runner->heavySlot();
            $this->fail('a second slide was cut while the only slot was taken');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('waited too long for its turn', $e->getMessage());
        }
        $runner->releaseHeavySlot($first);
        $runner->releaseHeavySlot($runner->heavySlot());   // free again once released

        config(['v2_diagnose.heavy.slots' => 2]);
        $a = $runner->heavySlot();
        $b = $runner->heavySlot();
        $this->expectException(\RuntimeException::class);
        try {
            $runner->heavySlot();
        } finally {
            $runner->releaseHeavySlot($a);
            $runner->releaseHeavySlot($b);
        }
    }

    public function test_a_waiting_slide_takes_the_slot_when_it_comes_free(): void
    {
        $runner = app(V2DiagnoseRunner::class);
        config(['v2_diagnose.heavy.wait' => 30]);

        // Another worker holds the slot for a moment, as a tiling would.
        $holder = $this->holdSlotInAnotherProcess(seconds: 2);
        $t0 = microtime(true);
        $slot = $runner->heavySlot();
        $waited = microtime(true) - $t0;
        $runner->releaseHeavySlot($slot);
        $holder->wait();

        $this->assertGreaterThan(0.5, $waited, 'it waited for the other worker');
        $this->assertLessThan(20, $waited, 'and went as soon as the slot was free');
    }

    public function test_a_worker_that_dies_holding_a_slot_frees_it(): void
    {
        $runner = app(V2DiagnoseRunner::class);
        config(['v2_diagnose.heavy.wait' => 20]);

        $holder = $this->holdSlotInAnotherProcess(seconds: 600);
        $holder->stop(0);                       // killed mid-tiling, nothing released by hand

        $t0 = microtime(true);
        $runner->releaseHeavySlot($runner->heavySlot());
        $this->assertLessThan(10, microtime(true) - $t0, 'no lock outlives its holder');
    }

    public function test_each_engine_waits_only_for_its_own_usage_limit(): void
    {
        $keys = array_map(fn (string $engine) => RunV2Diagnosis::quotaKey(new V2Diagnosis(['engine' => $engine])),
            ['claude', 'codex', 'gemini']);

        $this->assertSame(['v2:quota_until', 'v3:quota_until', 'v4:quota_until'], $keys);
    }

    public function test_a_sign_in_being_renewed_by_another_process_is_recognised(): void
    {
        // The message the CLI prints while another process renews the sign-in.
        $this->assertTrue(V2DiagnoseRunner::loginBusy('Failed to refresh OAuth token: another CLI process is '
            . 'refreshing it or exited mid-refresh. This is usually transient; retry in a minute'));
        $this->assertFalse(V2DiagnoseRunner::loginBusy('{"type":"result","is_error":true,"result":"Prompt is too long"}'));
        $this->assertFalse(V2DiagnoseRunner::loginBusy('You have hit your session limit'));
    }

    /** A PHP process that takes slot 0 and keeps it for $seconds. */
    private function holdSlotInAnotherProcess(int $seconds): Process
    {
        File::ensureDirectoryExists($this->dir);
        $file = $this->dir . '/slot-0.lock';
        $ready = $this->dir . '/held';
        $code = '$f = fopen(' . var_export($file, true) . ', "c"); flock($f, LOCK_EX); '
            . 'touch(' . var_export($ready, true) . '); sleep(' . $seconds . ');';
        $p = new Process([PHP_BINARY, '-r', $code]);
        $p->start();
        for ($i = 0; $i < 200 && ! is_file($ready); $i++) {
            usleep(50_000);
        }
        $this->assertFileExists($ready, 'the other process took the slot');
        return $p;
    }
}
