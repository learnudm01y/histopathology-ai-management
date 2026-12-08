<?php

namespace App\Console\Commands;

use App\Models\V2Diagnosis;
use App\Services\V2DiagnoseRunner;
use Illuminate\Console\Command;

/**
 * The independent type check (V2DiagnoseRunner::typeCheck) on runs that
 * finished before it existed, and its measure against the recorded classes.
 *
 *   php artisan v2:type-check              every completed IDC/ILC/MIXED run not yet checked
 *   php artisan v2:type-check 189 201      these runs
 *   php artisan v2:type-check --redo       check again runs already checked
 *   php artisan v2:type-check --report     only the measure, from what is recorded
 *
 * The crops are cut from the run's slide copy if it is still there, else from
 * the prepared slide, else straight from the archive (through the Drive mount).
 */
class V2TypeCheck extends Command
{
    protected $signature = 'v2:type-check {ids?* : run ids} {--redo : check again runs already checked}
        {--report : report only}';

    protected $description = 'Run the independent ductal/lobular type check on finished V2 Diagnose runs';

    public function handle(V2DiagnoseRunner $runner): int
    {
        $runs = V2Diagnosis::where('status', 'completed')->whereIn('diagnosis_code', V2DiagnoseRunner::TYPE_CHECKED)
            ->when($this->argument('ids'), fn ($q, $ids) => $q->whereIn('id', array_map('intval', $ids)))
            ->orderBy('id')->get();

        if (! $this->option('report')) {
            foreach ($runs as $run) {
                // Done means checked by the current method, the independent readers' votes.
                $done = isset($run->type_check['votes'])
                    && in_array($run->type_check['status'] ?? null, ['confirmed', 'disputed', 'undetermined'], true);
                if ($done && ! $this->option('redo')) {
                    continue;
                }
                $t = microtime(true);
                $placed = false;
                try {
                    // The run's own copy if it is still there, else a local copy made now: crops
                    // read through the Drive mount took 25-30 minutes a slide (2026-12-08).
                    $slide = $this->slideFor($runner, $run);
                    $mount = rtrim((string) config('services.gdrive_mount', '/mnt/gdrive'), '/');
                    if (! $slide || str_starts_with($slide, $mount . '/')) {
                        $slide = $runner->placeSlideCopy($run);
                        $placed = true;
                    }
                    $tc = $runner->typeCheck($run, (string) $run->diagnosis_code, $slide);
                } catch (\Throwable $e) {
                    $tc = ['status' => 'not_run', 'first' => $run->diagnosis_code, 'reason' => mb_substr($e->getMessage(), 0, 300),
                           'at' => now()->toDateTimeString()];
                } finally {
                    if ($placed) {
                        $runner->dropSlide($run);
                    }
                }
                $warnings = array_values(array_filter($run->warnings ?? [], fn ($w) => ! str_starts_with($w, 'Type not confirmed')));
                if ($w = V2DiagnoseRunner::typeWarning($tc)) {
                    $warnings[] = $w;
                }
                $run->update(['type_check' => $tc, 'warnings' => $warnings]);
                $this->line(sprintf('#%d %s → %s %s (%.0f s)%s', $run->id, $run->diagnosis_code, $tc['second'] ?? '-',
                    $tc['status'], microtime(true) - $t, $tc['status'] === 'not_run' ? ': ' . ($tc['reason'] ?? '') : ''));
            }
        }
        $this->report($runs->map->fresh());
        return self::SUCCESS;
    }

    private function slideFor(V2DiagnoseRunner $runner, V2Diagnosis $run): ?string
    {
        $tiling = json_decode((string) @file_get_contents($runner->runDir($run) . '/tiling.json'), true) ?: [];
        if (! empty($tiling['slide_file']) && is_file($tiling['slide_file'])) {
            return $tiling['slide_file'];
        }
        if ($cache = $runner->prepared($runner->preparedKey($run))) {
            $meta = json_decode((string) @file_get_contents("{$cache}/meta.json"), true) ?: [];
            if (! empty($meta['slide']) && is_file("{$cache}/{$meta['slide']}")) {
                return "{$cache}/{$meta['slide']}";
            }
        }
        return $runner->resolveWsi($run);
    }

    /** First reading, second reading and the confirmed answers against the recorded class. */
    private function report($runs): void
    {
        $rows = [];
        $n = ['first' => 0, 'second' => 0, 'confirmed' => 0, 'confirmed_right' => 0, 'checked' => 0, 'caught' => 0, 'wrong_first' => 0];
        foreach ($runs as $r) {
            $truth = $r->recordedClass();
            $tc = $r->type_check ?? [];
            if (! in_array($truth, ['IDC', 'ILC'], true) || ! in_array($tc['status'] ?? null, ['confirmed', 'disputed', 'undetermined'], true)) {
                continue;
            }
            $n['checked']++;
            $first = $r->diagnosis_code === $truth;
            $n['first'] += $first ? 1 : 0;
            $n['second'] += ($tc['second'] ?? null) === $truth ? 1 : 0;
            if (V2DiagnoseRunner::typeOutcome($tc) === 'confirmed') {
                $n['confirmed']++;
                $n['confirmed_right'] += $first ? 1 : 0;
            }
            if (! $first) {
                $n['wrong_first']++;
                $n['caught'] += V2DiagnoseRunner::typeOutcome($tc) !== 'confirmed' ? 1 : 0;
            }
            $tuning = in_array($r->sample_id, (array) config('v2_diagnose.tuning_samples', []), true);
            $rows[] = [$r->id, $truth, $r->diagnosis_code, $tc['second'] ?? '-', $tc['confidence'] ?? '-', V2DiagnoseRunner::typeOutcome($tc),
                       $tuning ? 'tuning' : 'held-out'];
        }
        $this->table(['run', 'truth', 'first', 'second', 'conf', 'status', 'set'], $rows);
        if (! $n['checked']) {
            return;
        }
        $this->line(sprintf('Checked %d runs with a recorded IDC/ILC class: first reading right %d, second reading right %d.',
            $n['checked'], $n['first'], $n['second']));
        $this->line(sprintf('Confirmed %d of %d (%d%%); right among the confirmed: %d of %d. Wrong first readings caught (not confirmed): %d of %d.',
            $n['confirmed'], $n['checked'], round(100 * $n['confirmed'] / $n['checked']), $n['confirmed_right'], $n['confirmed'],
            $n['caught'], $n['wrong_first']));
    }
}
