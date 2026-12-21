<?php

namespace App\Console\Commands;

use App\Models\V2Diagnosis;
use App\Services\V2DiagnoseRunner;
use Illuminate\Console\Command;

/**
 * The independent benign check (V2DiagnoseRunner::benignCheck) on finished
 * runs, and its measure against the recorded classes.
 *
 *   php artisan v2:benign-check                    every finished benign answer of the check's organs not yet checked
 *   php artisan v2:benign-check 293 303            these runs
 *   php artisan v2:benign-check --readers=codex    readers of this engine, whatever engine read the run
 *   php artisan v2:benign-check 297 --simulate     a run whose answer was not benign, read as if it were:
 *                                                  would the check have caught a missed carcinoma?
 *   php artisan v2:benign-check --report           only the measure, from what is recorded
 *
 * A check made here, after the run finished, is not the run's own: every
 * record goes to storage/app/v2_diagnose/benign_check_apart.jsonl, never onto
 * the run, so no run's page or score shows a check it was not given. Only a
 * check given inside the run (RunV2Diagnosis, when switched on) is kept on it.
 * The report counts both.
 *
 * The crops are cut from the run's slide copy if it is still there, else from
 * the prepared slide, else from a local copy of the archive slide made for it.
 */
class V2BenignCheck extends Command
{
    protected $signature = 'v2:benign-check {ids?* : run ids} {--redo : check again runs already checked}
        {--readers= : codex or claude; the run\'s own engine by default}
        {--simulate : read runs whose answer was not benign, as if it were}
        {--report : report only}';

    protected $description = 'Run the independent benign check on finished V2 Diagnose runs';

    public function handle(V2DiagnoseRunner $runner): int
    {
        $engine = $this->option('readers') ?: null;
        if ($engine !== null && ! in_array($engine, V2Diagnosis::ENGINES, true)) {
            $this->error("Unknown readers: {$engine}");
            return self::FAILURE;
        }
        $simulate = (bool) $this->option('simulate');
        if ($simulate && ! $this->argument('ids')) {
            $this->error('--simulate needs the run ids to read');
            return self::FAILURE;
        }
        $ids = $this->argument('ids') ? array_map('intval', $this->argument('ids')) : null;

        if (! $this->option('report')) {
            $organs = (array) config('v2_diagnose.benign_check.organs', []);
            $runs = V2Diagnosis::where('status', 'completed')
                ->when($ids, fn ($q) => $q->whereIn('id', $ids),
                    fn ($q) => $q->whereIn('diagnosis_code', V2DiagnoseRunner::BENIGN_CHECKED)->whereIn('organ', $organs))
                ->orderBy('id')->get();
            $done = [];
            foreach (self::apartRecords() as $rec) {
                $done[self::key($rec)] = true;
            }
            foreach ($runs as $run) {
                $benign = in_array(strtoupper((string) $run->diagnosis_code), V2DiagnoseRunner::BENIGN_CHECKED, true);
                if ($benign === $simulate) {
                    $this->warn("#{$run->id} {$run->diagnosis_code}: " . ($simulate
                        ? 'a benign answer: checked without --simulate'
                        : 'not a benign answer: only with --simulate'));
                    continue;
                }
                $readers = $engine ?? ($run->engine ?? 'claude');
                if (! $this->option('redo') && isset($done[self::key(['run' => $run->id, 'simulated' => $simulate, 'engine' => $readers])])) {
                    continue;
                }
                $t = microtime(true);
                $placed = false;
                try {
                    $slide = $this->slideFor($runner, $run);
                    $mount = rtrim((string) config('services.gdrive_mount', '/mnt/gdrive'), '/');
                    if (! $slide || str_starts_with($slide, $mount . '/')) {
                        $slide = $runner->placeSlideCopy($run);
                        $placed = true;
                    }
                    $bc = $runner->benignCheck($run, $simulate ? 'BENIGN' : (string) $run->diagnosis_code, $slide, $engine);
                } catch (\Throwable $e) {
                    $bc = ['status' => 'not_run', 'first' => $simulate ? 'BENIGN' : $run->diagnosis_code, 'engine' => $readers,
                           'reason' => mb_substr($e->getMessage(), 0, 300), 'at' => now()->toDateTimeString()];
                } finally {
                    if ($placed) {
                        $runner->dropSlide($run);
                    }
                }
                file_put_contents(self::apartFile(), json_encode(['run' => $run->id, 'sample' => $run->sample_id,
                    'run_engine' => $run->engine ?? 'claude', 'simulated' => $simulate,
                    'truth' => $run->recordedClass(), 'answer' => $run->diagnosis_code] + $bc,
                    JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n", FILE_APPEND);
                $this->line(sprintf('#%d %s%s → %s %s (%.0f s)%s', $run->id, $run->diagnosis_code,
                    $simulate ? ' (as if benign)' : '',
                    V2DiagnoseRunner::benignVotesText($bc) ?: '-', $bc['status'], microtime(true) - $t,
                    in_array($bc['status'], ['not_run', 'void'], true) ? ': ' . ($bc['reason'] ?? '') : ''));
            }
        }
        $this->report($ids);
        return self::SUCCESS;
    }

    public static function apartFile(): string
    {
        return storage_path('app/v2_diagnose/benign_check_apart.jsonl');
    }

    /** Every check kept apart from its run, oldest first. */
    public static function apartRecords(): array
    {
        $file = self::apartFile();
        if (! is_file($file)) {
            return [];
        }
        return array_values(array_filter(array_map(fn ($l) => json_decode($l, true),
            file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES)), 'is_array'));
    }

    /** One check per run, way of reading and readers' engine: a later one replaces an earlier one. */
    private static function key(array $rec): string
    {
        return ($rec['run'] ?? '?') . '|' . (empty($rec['simulated']) ? 'own' : 'simulated') . '|' . ($rec['engine'] ?? '-');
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

    /**
     * Benign answers that stood and that were left open, against the recorded
     * class: the checks kept apart (the latest of each run, way and readers;
     * how many earlier ones were replaced is said) and those given in a run.
     */
    private function report(?array $ids): void
    {
        $tuning = array_flip((array) config('v2_diagnose.tuning_samples', []));
        $recs = [];
        $replaced = 0;
        foreach (self::apartRecords() as $rec) {
            if ($ids && ! in_array((int) ($rec['run'] ?? 0), $ids, true)) {
                continue;
            }
            $k = self::key($rec);
            $replaced += isset($recs[$k]) ? 1 : 0;
            $recs[$k] = $rec + ['source' => empty($rec['simulated']) ? 'after the run' : 'as if benign'];
        }
        $inRun = V2Diagnosis::whereNotNull('benign_check')->when($ids, fn ($q) => $q->whereIn('id', $ids))->orderBy('id')->get();
        foreach ($inRun as $r) {
            $recs["in-run|{$r->id}"] = (array) $r->benign_check + ['run' => $r->id, 'sample' => $r->sample_id,
                'truth' => $r->recordedClass(), 'answer' => $r->diagnosis_code, 'source' => 'in the run'];
        }
        $rows = [];
        $n = [];
        foreach ($recs as $bc) {
            $truth = $bc['truth'] ?? '-';
            $counted = in_array($bc['status'] ?? null, ['confirmed', 'disputed', 'undetermined'], true);
            $set = isset($tuning[$bc['sample'] ?? 0]) ? 'tuning' : 'held-out';
            $rows[] = [$bc['run'], $truth, $bc['answer'] ?? '-', V2DiagnoseRunner::benignVotesText($bc) ?: '-',
                       $bc['status'] ?? '-', $counted ? $set : '-', $bc['engine'] ?? '-', $bc['source']];
            if (! $counted) {
                continue;
            }
            $kind = in_array($truth, ['PB', 'Normal'], true) ? 'benign' : 'carcinoma';
            $open = V2DiagnoseRunner::benignOpen($bc) ? 'open' : 'stood';
            $n[$set][$kind][$open] = ($n[$set][$kind][$open] ?? 0) + 1;
        }
        usort($rows, fn ($a, $b) => [$a[0], $a[7]] <=> [$b[0], $b[7]]);
        $this->table(['run', 'truth', 'answer', 'votes', 'status', 'set', 'readers', 'checked'], $rows);
        foreach ($n as $set => $kinds) {
            foreach ($kinds as $kind => $c) {
                $total = ($c['stood'] ?? 0) + ($c['open'] ?? 0);
                $this->line(sprintf('%-8s %-9s %d checked: benign answer stood %d, left open %d%s', $set, $kind, $total,
                    $c['stood'] ?? 0, $c['open'] ?? 0, $kind === 'benign' ? ' (flagged without need)' : ' (missed carcinoma caught)'));
            }
        }
        if ($replaced) {
            $this->line("{$replaced} earlier check(s) of the same run, way and readers replaced by a later one (all kept in the log).");
        }
    }
}
