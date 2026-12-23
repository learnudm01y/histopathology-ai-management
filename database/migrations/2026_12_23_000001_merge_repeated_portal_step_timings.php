<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * One row per run and step. A step that runs many times (every image read,
 * a second model pass) adds its time and its count to that row instead of
 * writing a row each time. Rows written before this change are merged the
 * same way: earliest start, latest end, summed time, number of runs.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('portal_step_timings', function (Blueprint $table) {
            $table->unsignedInteger('calls')->default(1);
            $table->unsignedInteger('open_calls')->default(0);
        });

        DB::table('portal_step_timings')->where('state', 'running')->update(['open_calls' => 1]);

        $groups = DB::table('portal_step_timings')
            ->select('diagnosis_id', 'step')->groupBy('diagnosis_id', 'step')
            ->havingRaw('COUNT(*) > 1')->get();
        foreach ($groups as $group) {
            DB::transaction(function () use ($group) {
                $rows = DB::table('portal_step_timings')
                    ->where('diagnosis_id', $group->diagnosis_id)->where('step', $group->step)
                    ->orderBy('id')->lockForUpdate()->get();
                $states = $rows->pluck('state');
                $open = $rows->sum('open_calls');
                $finished = $rows->pluck('finished_at')->filter();
                $durations = $rows->pluck('duration_ms')->filter(fn ($ms) => $ms !== null);
                DB::table('portal_step_timings')->where('id', $rows->first()->id)->update([
                    'started_at' => $rows->min('started_at'),
                    'finished_at' => $finished->isEmpty() ? null : $finished->max(),
                    'duration_ms' => $durations->isEmpty() ? null : $durations->sum(),
                    'calls' => $rows->count(),
                    'open_calls' => $open,
                    'state' => $states->contains('failed') ? 'failed' : ($open > 0 ? 'running' : 'completed'),
                ]);
                DB::table('portal_step_timings')->whereIn('id', $rows->skip(1)->pluck('id'))->delete();
            });
        }

        Schema::table('portal_step_timings', function (Blueprint $table) {
            $table->unique(['diagnosis_id', 'step']);
        });
    }

    public function down(): void
    {
        Schema::table('portal_step_timings', function (Blueprint $table) {
            $table->dropUnique(['diagnosis_id', 'step']);
            $table->dropColumn(['calls', 'open_calls']);
        });
    }
};
