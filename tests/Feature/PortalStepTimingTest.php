<?php

namespace Tests\Feature;

use App\Models\V2Diagnosis;
use App\Services\PortalStep;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/** A step that runs many times keeps one row: its runs are counted and their times added. */
class PortalStepTimingTest extends TestCase
{
    private const MIGRATIONS = ['2026_09_27_000001_create_v2_diagnoses_table', '2026_09_27_000002_add_usage_to_v2_diagnoses_table',
        '2026_09_28_000001_add_diagnosis_code_to_v2_diagnoses_table', '2026_12_07_000001_add_origin_to_v2_diagnoses_table',
        '2026_12_07_000002_add_type_check_to_v2_diagnoses_table', '2026_12_08_000001_add_confirmatory_to_v2_diagnoses_table',
        '2026_12_08_000002_add_options_to_v2_diagnoses_table', '2026_12_16_200001_add_portal_result_fields_to_v2_diagnoses_table',
        '2026_12_16_230001_add_engine_to_v2_diagnoses_table', '2026_12_18_000001_add_benign_check_to_v2_diagnoses_table',
        '2026_12_19_000001_add_stain_note_to_v2_diagnoses_table', '2026_12_21_001054_create_portal_step_timings_table'];

    private const MERGE = '2026_12_23_000001_merge_repeated_portal_step_timings';

    protected function setUp(): void
    {
        parent::setUp();
        Schema::create('users', function (Blueprint $t) {
            $t->id(); $t->string('name'); $t->string('email'); $t->string('password');
            $t->rememberToken(); $t->timestamps();
        });
        foreach (self::MIGRATIONS as $m) {
            (require database_path("migrations/{$m}.php"))->up();
        }
        Schema::disableForeignKeyConstraints(); // the runs need no user, sample or slide here
    }

    private function diagnosis(string $ref = 'DM-1', string $origin = 'portal'): V2Diagnosis
    {
        return V2Diagnosis::create(['origin' => $origin, 'external_ref' => $ref, 'organ' => 'Breast', 'status' => 'analysing']);
    }

    public function test_repeated_runs_of_a_step_share_one_row_with_their_count_and_total_time(): void
    {
        (require database_path('migrations/'.self::MERGE.'.php'))->up();
        $run = $this->diagnosis();
        $first = PortalStep::start($run, 'image_read');
        $second = PortalStep::start($run, 'image_read');
        $this->assertSame($first, $second);
        $this->assertSame('running', DB::table('portal_step_timings')->value('state'));

        PortalStep::finish($first, hrtime(true) - 1_500_000_000, true);
        $row = DB::table('portal_step_timings')->first();
        $this->assertSame('running', $row->state, 'one read is still open');
        PortalStep::finish($second, hrtime(true) - 2_500_000_000, true);
        PortalStep::measure($run, 'image_read', fn () => null);

        $row = DB::table('portal_step_timings')->first();
        $this->assertSame(1, DB::table('portal_step_timings')->count());
        $this->assertSame([3, 0, 'completed'], [(int) $row->calls, (int) $row->open_calls, $row->state]);
        $this->assertGreaterThanOrEqual(4000, (int) $row->duration_ms);
        $this->assertLessThan(4500, (int) $row->duration_ms);
    }

    public function test_one_failed_run_marks_the_step_failed_and_a_later_success_keeps_it(): void
    {
        (require database_path('migrations/'.self::MERGE.'.php'))->up();
        $run = $this->diagnosis();
        PortalStep::measure($run, 'finalize', fn () => ['ok' => false]);
        PortalStep::measure($run, 'finalize', fn () => ['ok' => true]);
        $row = DB::table('portal_step_timings')->first();
        $this->assertSame(['failed', 2], [$row->state, (int) $row->calls]);
    }

    public function test_steps_of_other_runs_and_non_portal_runs_are_kept_apart(): void
    {
        (require database_path('migrations/'.self::MERGE.'.php'))->up();
        PortalStep::measure($this->diagnosis('DM-1'), 'prompt', fn () => null);
        PortalStep::measure($this->diagnosis('DM-2'), 'prompt', fn () => null);
        PortalStep::measure($this->diagnosis('A-1', 'admin'), 'prompt', fn () => null);
        $this->assertSame(2, DB::table('portal_step_timings')->count());
    }

    public function test_rows_written_before_the_change_are_merged_into_one_per_step(): void
    {
        $run = $this->diagnosis();
        $other = $this->diagnosis('DM-2');
        $rows = [
            [$run->id, 'image_read', '2026-12-23 04:07:38.087000', '2026-12-23 04:07:46.003000', 7916, 'completed'],
            [$run->id, 'image_read', '2026-12-23 04:07:38.699000', '2026-12-23 04:07:42.669000', 3970, 'completed'],
            [$run->id, 'image_read', '2026-12-23 04:08:13.824000', null, null, 'running'],
            [$run->id, 'prompt', '2026-12-23 04:07:30.000000', '2026-12-23 04:07:31.000000', 1000, 'completed'],
            [$other->id, 'image_read', '2026-12-23 05:00:00.000000', '2026-12-23 05:00:01.000000', 1000, 'failed'],
        ];
        foreach ($rows as [$id, $step, $from, $to, $ms, $state]) {
            DB::table('portal_step_timings')->insert(['diagnosis_id' => $id, 'step' => $step, 'started_at' => $from,
                'finished_at' => $to, 'duration_ms' => $ms, 'state' => $state]);
        }

        (require database_path('migrations/'.self::MERGE.'.php'))->up();

        $this->assertSame(3, DB::table('portal_step_timings')->count());
        $read = DB::table('portal_step_timings')->where('diagnosis_id', $run->id)->where('step', 'image_read')->first();
        $this->assertSame(['2026-12-23 04:07:38.087000', '2026-12-23 04:07:46.003000', 11886, 3, 1, 'running'],
            [$read->started_at, $read->finished_at, (int) $read->duration_ms, (int) $read->calls, (int) $read->open_calls, $read->state]);
        $this->assertSame(1, (int) DB::table('portal_step_timings')->where('step', 'prompt')->value('calls'));
        $this->assertSame('failed', DB::table('portal_step_timings')->where('diagnosis_id', $other->id)->value('state'));
        $this->assertTrue(Schema::hasColumns('portal_step_timings', ['calls', 'open_calls']));
    }
}
