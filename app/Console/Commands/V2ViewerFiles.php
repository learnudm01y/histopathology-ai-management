<?php

namespace App\Console\Commands;

use App\Models\V2Diagnosis;
use App\Services\V2DiagnoseRunner;
use Illuminate\Console\Command;

/**
 * Build the files a finished run's page draws from, ahead of its first view.
 *
 *   php artisan v2:viewer-files            every completed run that lacks them
 *   php artisan v2:viewer-files 174 182    these runs
 *
 * Runs finish with them built; runs finished before 2026-12-07 left them to
 * the first view of their page, which waited seconds for them (run #174: 5 s).
 * A run whose files are current is skipped, so the command can be run again.
 */
class V2ViewerFiles extends Command
{
    protected $signature = 'v2:viewer-files {ids?* : run ids; every completed run when none}';

    protected $description = 'Build the viewer files of finished V2 Diagnose runs ahead of their first view';

    public function handle(V2DiagnoseRunner $runner): int
    {
        $runs = V2Diagnosis::where('status', 'completed')
            ->when($this->argument('ids'), fn ($q, $ids) => $q->whereIn('id', array_map('intval', $ids)))
            ->orderBy('id')->get();

        $built = $failed = 0;
        $t0 = microtime(true);
        foreach ($runs as $run) {
            $t = microtime(true);
            try {
                if ($runner->ensureViewerFiles($run)) {
                    $built++;
                    $this->line(sprintf('#%d built in %.1f s', $run->id, microtime(true) - $t));
                }
            } catch (\Throwable $e) {
                $failed++;
                $this->warn("#{$run->id} failed: " . mb_substr($e->getMessage(), 0, 200));
            }
        }
        $this->info(sprintf('%d of %d runs built, %d failed, %.0f s.', $built, $runs->count(), $failed,
            microtime(true) - $t0));
        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
