<?php

namespace App\Jobs;

use App\Services\PortalStep;

use App\Models\V2Diagnosis;
use App\Services\DemoPortal\DemoAnalyses;
use App\Services\DemoPortal\ModelCContract;
use App\Services\DemoPortal\PortalOutcome;
use App\Services\V2DiagnoseRunner;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * One V2 Diagnose run, start to finish, on one worker.
 *
 * Tried once. A run that dies half-way is marked failed with its reason and
 * re-run from the page as a fresh attempt: re-sending a slide to Claude
 * automatically would double the cost of every failure without anyone
 * deciding to.
 */
class RunV2Diagnosis implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;

    /** Slightly under the connection's retry_after, so the queue never hands it out twice. */
    public int $timeout = 7200;

    /** How long a slide that is still arriving is waited for (~3 h at 2 min). */
    private const MAX_WAITS = 90;

    /** Until when the analysis model's subscription limit holds (unix time), shared by every worker. */
    private const QUOTA_KEY = 'v2:quota_until';

    /**
     * Each engine has its own subscription, so each has its own limit: a
     * Diagnostic 3 run that met its limit no longer parks the V2 runs
     * working beside it, nor they it.
     */
    public static function quotaKey(V2Diagnosis $run): string
    {
        return match (true) {
            $run->isGemini() => 'v4:quota_until',
            $run->isCodex() => 'v3:quota_until',
            default => self::QUOTA_KEY,
        };
    }

    /**
     * $analyseOnly: the slide was already tiled and prepared when the model's
     * usage limit stopped the run, so it resumes at the analysis.
     */
    public function __construct(public readonly int $runId, public readonly int $wait = 0,
                                public readonly bool $analyseOnly = false)
    {
        $this->onConnection(config('v2_diagnose.queue_connection'));
        // Demo portal runs have a queue of their own, which the workers serve first.
        $row = V2Diagnosis::whereKey($runId)->first(['origin', 'engine']);
        $this->onQueue(match (true) {
            $row?->isGemini() ?? false => config('v2_diagnose.gemini_queue'),
            // Diagnostic 3 (Codex) on a queue of its own: a Claude run never waits behind it, nor it behind one.
            $row?->isCodex() ?? false => config('v2_diagnose.codex_queue', 'v3'),
            $row?->origin === DemoAnalyses::ORIGIN => config('demo_portal.queue'),
            default => config('v2_diagnose.queue'),
        });
    }

    public function handle(V2DiagnoseRunner $runner): void
    {
        // Claim the run. Only a queued or waiting run can be claimed, so a
        // duplicate delivery finds nothing to do instead of paying twice.
        $claimed = V2Diagnosis::whereKey($this->runId)
            ->whereIn('status', ['queued', 'waiting_slide', 'waiting_quota'])
            ->update(['status' => 'tiling', 'started_at' => now()]);
        if (! $claimed) {
            return;
        }
        $run = V2Diagnosis::findOrFail($this->runId);
        // The first time a worker took this attempt up; a run parked on the
        // usage limit and resumed keeps it.
        if (! $run->processing_started_at) {
            $run->update(['processing_started_at' => $run->started_at ?? now()]);
        }

        try {
            // A portal run is read only for an organ and stain the contract
            // lists (checked again here: the contract may have changed since
            // the request was accepted).
            if ($run->origin === DemoAnalyses::ORIGIN) {
                PortalStep::measure($run, 'admit', fn () => $this->admitPortalRun($run));
            }
            // A reading is only worth scoring if the model never saw the
            // answer: refuse before any work is spent on the slide.
            if ($leaks = PortalStep::measure($run, 'safety', fn () => $runner->blindingLeaks($run))) {
                throw new \RuntimeException('Refused: the case details name the slide, its archive or its recorded '
                    . 'diagnosis (' . implode(', ', $leaks) . '). Remove them so the slide is read blind.');
            }

            $ready = $this->analyseOnly && is_file($runner->runDir($run) . '/manifest.json')
                && is_dir($runner->runDir($run) . '/patches');
            if (! $ready) {
                // A slide is prepared once (V2DiagnoseRunner::buildPrepared) and
                // every run on it reuses that. While another job prepares this
                // slide, the run waits for it instead of preparing it twice.
                $key = $runner->preparedKey($run);
                $lock = $runner->preparedLock($key);
                if (! $lock->get()) {
                    $this->waitForPreparation($run);
                    return;
                }
                try {
                    $wsi = PortalStep::measure($run, 'resolve', fn () => $runner->resolveWsi($run));
                    $cache = PortalStep::measure($run, 'cache', fn () => $runner->prepared($key));
                    if ($cache) {
                        $run->stage('preparing', 'The slide was prepared in advance: its tiles, view images and '
                            . 'density measurement are reused.');
                    } else {
                        if (! $wsi) {
                            $this->waitForSlide($run);
                            return;
                        }
                        $t = config('v2_diagnose.tiling');
                        $run->stage('tiling', "Cutting the whole slide into {$t['patch_size']} px tiles at "
                            . "{$t['target_mpp']} µm/px — every tile that holds tissue.");
                        $cache = $runner->buildPrepared($key, $wsi, $run);
                    }
                    PortalStep::measure($run, 'link_tiles', fn () => $runner->usePrepared($run, $cache, $wsi));
                } finally {
                    $lock->release();
                }
                if (! $run->sample_id) {
                    \Illuminate\Support\Facades\File::deleteDirectory($cache);   // nothing else can reuse it
                }
                $runner->evictPrepared();
            }

            // The model's usage limit is shared: while it holds, wait for it
            // instead of spending a call that can only report it again.
            if (($until = (int) Cache::get(self::quotaKey($run), 0)) > time()) {
                $this->waitForQuota($run, $runner, Carbon::createFromTimestampUTC($until));
                return;
            }
            // A run that waited for the usage limit gave its slide copy back.
            PortalStep::measure($run, 'ensure_slide', fn () => $runner->ensureSlide($run));

            $prompt = PortalStep::measure($run, 'prompt', fn () => $runner->buildPrompt($run));
            file_put_contents($runner->runDir($run) . '/prompt.md', $prompt);
            file_put_contents($runner->runDir($run) . '/prompt_version', $runner->promptVersion($run));
            // A run queued for a model comparison keeps the model it was given.
            // The versions it is read with are recorded now, for its result.
            // The engine's model: Claude's for V2 Diagnose, Codex's for Diagnostic 3
            // ("codex" when the CLI's own default serves the run).
            $model = $run->claude_model ?: ($run->defaultModel() ?: ($run->isCodex() ? 'codex' : null));
            $contract = app(ModelCContract::class);
            $run->update(['prompt' => $prompt, 'claude_model' => $model,
                          'engine_version' => $contract->engineVersion($model),
                          'system_version' => $contract->systemVersion(),
                          'prompt_version' => $runner->promptVersion($run)]);
            $run->stage('analysing', "Sending {$run->patches} tiles to the AI analysis model.");
            $sheets = (int) ceil($run->patches / 16);
            $runner->mark($run, 'survey', 'Sending the tiles to the AI analysis model', 0, $sheets);

            $out = PortalStep::measure($run, 'inference', fn () => $runner->analyse($run, $prompt));
            $this->account($run, $out);
            if ($reset = $this->quotaReset($out)) {
                $this->waitForQuota($run, $runner, $reset);
                return;
            }
            PortalStep::measure($run, 'model_guard', fn () => $this->guard($runner, $run));
            $session = $out['session_id'] ?? null;

            $run->stage('finalising', 'Checking the result and converting it to slide coordinates.');
            $runner->mark($run, 'finalising', 'Diagnosis received — checking it and converting it to slide coordinates');
            $final = $this->claudeEnding ? $this->unfinished() : PortalStep::measure($run, 'finalize', fn () => $runner->finalize($run));

            $attempts = (int) config('v2_diagnose.' . ($run->engine ?? 'claude') . '.repair_attempts', 2);
            for ($i = 1; empty($final['ok']) && $i <= $attempts && $session; $i++) {
                $run->stage('analysing', "The result failed validation; sent back to the AI analysis model for correction (repair {$i}/{$attempts}).");
                $runner->mark($run, 'report', "The report failed a check — the AI analysis model is correcting it (repair {$i} of {$attempts})", null, null, 0.5);
                $out = PortalStep::measure($run, 'repair', fn () => $runner->analyse($run, $this->repairPrompt($final['errors'] ?? []), $session));
                $this->account($run, $out);
                if ($reset = $this->quotaReset($out)) {
                    $this->waitForQuota($run, $runner, $reset);
                    return;
                }
                PortalStep::measure($run, 'model_guard', fn () => $this->guard($runner, $run));
                $session = $out['session_id'] ?? $session;
                $run->stage('finalising', 'Checking the repaired result.');
                $runner->mark($run, 'finalising', 'Corrected diagnosis received — checking it again');
                $final = $this->claudeEnding ? $this->unfinished() : PortalStep::measure($run, 'finalize', fn () => $runner->finalize($run));
            }

            if (empty($final['ok'])) {
                throw new \RuntimeException($this->claudeEnding
                    ? "{$this->claudeEnding}. The reading was not finished, so its draft was not recorded as an answer."
                    : 'The analysis result did not pass validation: '
                      . implode(' | ', array_slice($final['errors'] ?? ['unknown'], 0, 8)));
            }

            // A breast carcinoma's type is read a second time, independently,
            // while the slide is still here; it counts only if both agree.
            $typeCheck = null;
            // A run queued to compare first readings may leave the check out (options.type_check).
            if (($run->options['type_check'] ?? true) && $runner->needsTypeCheck($final['diagnosis_code'] ?? null)) {
                $run->stage('finalising', 'Checking the tumour type with a second, independent reading of 40x crops.');
                $runner->mark($run, 'finalising', 'Checking the tumour type with a second, independent reading');
                try {
                    $typeCheck = PortalStep::measure($run, 'type_check', fn () => $runner->typeCheck($run, (string) $final['diagnosis_code']));
                } catch (\Throwable $e) {
                    $typeCheck = ['status' => 'not_run', 'first' => strtoupper((string) $final['diagnosis_code']),
                                  'reason' => mb_substr($e->getMessage(), 0, 300), 'at' => now()->toDateTimeString()];
                }
            }

            // A benign answer is read again by independent readers who are not
            // told it, from the slide's most cellular places; it stands only if
            // they agree. The first reading is never changed by it.
            $benignCheck = null;
            if (($run->options['benign_check'] ?? true) && $runner->needsBenignCheck($run, $final['diagnosis_code'] ?? null)) {
                $run->stage('finalising', 'Checking the benign answer with independent readings of the most cellular places.');
                $runner->mark($run, 'finalising', 'Checking the benign answer with independent readings');
                try {
                    $benignCheck = PortalStep::measure($run, 'benign_check', fn () => $runner->benignCheck($run, (string) $final['diagnosis_code']));
                } catch (\Throwable $e) {
                    $benignCheck = ['status' => 'not_run', 'first' => strtoupper((string) $final['diagnosis_code']),
                                    'reason' => mb_substr($e->getMessage(), 0, 300), 'at' => now()->toDateTimeString()];
                }
            }

            // A papillary answer carries a fixed note that a myoepithelial stain
            // is needed before it is called benign (config stain_note): a rule, no reading.
            $stainNote = $runner->stainNote($run, $final['diagnosis_code'] ?? null);

            PortalStep::measure($run, 'cleanup', fn () => $runner->cleanup($run));
            PortalStep::measure($run, 'engine_store', fn () => $run->update([
                'summary'       => $final['summary'] ?? null,
                'diagnosis_code' => $final['diagnosis_code'] ?? null,
                'diagnosis'     => $final['diagnosis'] ?? null,
                'confidence'    => $final['confidence'] ?? null,
                'regions_count' => $final['regions'] ?? 0,
                'sam_refined'   => (bool) ($final['sam_refined'] ?? false),
                'warnings'      => array_values(array_filter([...($final['warnings'] ?? []),
                    $typeCheck ? V2DiagnoseRunner::typeWarning($typeCheck) : null,
                    $stainNote ? V2DiagnoseRunner::STAIN_NOTE_WARNING : null,
                    $benignCheck ? V2DiagnoseRunner::benignWarning($benignCheck) : null])),
                'type_check'    => $typeCheck,
                'benign_check'  => $benignCheck,
                'stain_note'    => $stainNote,
                'finished_at'   => now(),
                'processing_finished_at' => now(),
            ]));
            // What the run page draws from, built now so its first view does not wait for it.
            try {
                PortalStep::measure($run, 'viewer', fn () => $runner->ensureViewerFiles($run));
            } catch (\Throwable $e) {
                Log::warning("[V2Diagnose] run #{$run->id}: viewer files left to the first view: {$e->getMessage()}");
            }
            // The portal's copy of the result, ready before the portal sees "completed".
            if ($run->origin === DemoAnalyses::ORIGIN) {
                try {
                    PortalStep::measure($run, 'export', fn () => app(DemoAnalyses::class)->export($run));
                } catch (\Throwable $e) {
                    Log::warning("[V2Diagnose] run #{$run->id}: portal export left to the first request: {$e->getMessage()}");
                }
            }
            $run->update(['result_available_at' => now()]);
            $run->stage('completed', 'Done — ' . ($final['regions'] ?? 0) . ' regions drawn on the slide.');
        } catch (\Throwable $e) {
            $runner->dropSlide($run);
            Log::error("[V2Diagnose] run #{$run->id} failed: {$e->getMessage()}");
            $run->update(['error' => mb_substr($e->getMessage(), 0, 4000)] + self::ended());
            $run->stage('failed', 'Failed: ' . mb_substr($e->getMessage(), 0, 300));
        } finally {
            if ($run->isGemini()) {
                \Illuminate\Support\Facades\File::deleteDirectory($runner->runDir($run) . '/.gemini-home');
            }
        }
    }

    /** The times a run that has ended records: finished, and its outcome there to be fetched. */
    private static function ended(): array
    {
        return ['finished_at' => now(), 'processing_finished_at' => now(), 'result_available_at' => now()];
    }

    /**
     * Refuse a portal run whose organ or stain the contract does not list, or
     * that has no stain at all: a sample is never analysed without its stain
     * (owner's decision, 2026-12-16). PortalOutcome::REFUSED_*: the portal is told
     * unsupported_organ or unsupported_stain (error UNSUPPORTED_STAIN or
     * STAIN_REQUIRED). The run's organ and stain are put in the contract's
     * own names. Admin runs never come here and keep "stain not provided".
     */
    private function admitPortalRun(V2Diagnosis $run): void
    {
        $contract = app(ModelCContract::class);
        $organ = $contract->supportedOrgan($run->organ);
        if (! $organ) {
            throw new \RuntimeException(PortalOutcome::REFUSED_ORGAN . ' for Model C: ' . mb_substr((string) $run->organ, 0, 100));
        }
        $given = trim((string) $run->stain);
        if ($given === '') {
            throw new \RuntimeException(PortalOutcome::REFUSED_NO_STAIN . " for {$organ['display_name']}: "
                . 'a portal run is never read without its stain.');
        }
        $stain = $contract->stain($organ, $given);
        if (! $stain) {
            throw new \RuntimeException(PortalOutcome::REFUSED_STAIN . " for {$organ['display_name']}: " . mb_substr($given, 0, 100));
        }
        if ($run->organ !== $organ['engine_organ'] || $run->stain !== $stain) {
            $run->update(['organ' => $organ['engine_organ'], 'stain' => $stain]);
        }
    }

    public function failed(\Throwable $e): void
    {
        // Reached when the worker itself kills the job (timeout), where the
        // catch above never runs.
        $run = V2Diagnosis::find($this->runId);
        if ($run && $run->isRunning()) {
            $run->update(['error' => mb_substr($e->getMessage(), 0, 4000)] + self::ended());
            $run->stage('failed', 'Failed: the worker stopped the run (' . class_basename($e) . ').');
        }
    }

    /**
     * When the model's subscription limit resets, if this call ended on it:
     * the CLI answers "You've hit your session limit · resets 8:40am (UTC)"
     * instead of analysing (runs #99-#115 failed on it). Null otherwise.
     */
    private function quotaReset(array $out): ?Carbon
    {
        $text = (string) ($out['result'] ?? '');
        if (! preg_match('/hit your (session|usage|weekly|daily) limit|usage limit reached/i', $text)) {
            return null;
        }
        $at = null;
        if (preg_match('/resets\s+([^()·]+?)\s*\((UTC)\)/i', $text, $m)) {
            try {
                $at = Carbon::parse(trim($m[1]), 'UTC');
                if ($at->isPast()) {
                    $at->addDay();
                }
            } catch (\Throwable) {
                $at = null;
            }
        }
        return $at ?? now('UTC')->addHour();
    }

    /**
     * Park the run until the limit resets: the tiles stay, the result fields
     * stay empty, and the job comes back for the analysis alone. Runs are
     * spread over a few minutes after the reset so they do not all start at once.
     */
    private function waitForQuota(V2Diagnosis $run, V2DiagnoseRunner $runner, Carbon $until): void
    {
        Cache::put(self::quotaKey($run), $until->timestamp, $until);
        // A parked run keeps its tiles, not its slide copy: a long batch parked
        // at once would otherwise hold every slide on disk (ensureSlide puts it back).
        $runner->dropSlide($run);
        $run->update(['summary' => null, 'diagnosis_code' => null, 'diagnosis' => null, 'confidence' => null]);
        $run->stage('waiting_quota', "Waiting for the analysis model's usage limit to reset at "
            . $until->format('Y-m-d H:i') . ' UTC; the slide is prepared and will be analysed then.');
        $runner->mark($run, 'queued', 'Waiting for the usage limit to reset at ' . $until->format('H:i') . ' UTC');
        self::dispatch($this->runId, 0, true)->delay($until->copy()->addMinutes(3 + $this->runId % 10));
    }

    /** Another job is preparing this slide: look again in thirty seconds, then link what it built. */
    private function waitForPreparation(V2Diagnosis $run): void
    {
        if ($this->wait >= 4 * self::MAX_WAITS) {
            $run->update(['error' => 'The slide was being prepared by another job for too long.'] + self::ended());
            $run->stage('failed', 'Failed: the slide was being prepared by another job for too long.');
            return;
        }
        $run->stage('waiting_slide', 'Waiting for the slide to finish being prepared by another job.');
        app(V2DiagnoseRunner::class)->mark($run, 'fetching', 'Waiting for the slide to finish being prepared');
        self::dispatch($this->runId, $this->wait + 1)->delay(now()->addSeconds(30));
    }

    /** The slide is still on its way in: look again in two minutes. */
    private function waitForSlide(V2Diagnosis $run): void
    {
        if ($this->wait >= self::MAX_WAITS) {
            $run->update(['error' => 'The slide never became readable on this server.'] + self::ended());
            $run->stage('failed', 'Failed: the slide never became readable on this server.');
            return;
        }
        $run->stage('waiting_slide', 'Waiting for the slide to finish arriving (storage: '
            . ($run->sample?->storage_status ?? 'unknown') . ').');
        app(V2DiagnoseRunner::class)->mark($run, 'fetching', 'Waiting for the slide to finish arriving in storage'
            . ' (checked ' . ($this->wait + 1) . ' ' . ($this->wait ? 'times' : 'time') . ')');
        self::dispatch($this->runId, $this->wait + 1)->delay(now()->addMinutes(2));
    }

    private function account(V2Diagnosis $run, array $out): void
    {
        // Tokens are what a run really takes from a subscription's usage;
        // cost_usd is only the CLI's estimate at API prices (see the view).
        $usage = $run->usage ?? [];
        foreach (['input_tokens', 'output_tokens', 'cache_read_input_tokens', 'cache_creation_input_tokens'] as $k) {
            $usage[$k] = ($usage[$k] ?? 0) + (int) ($out['usage'][$k] ?? 0);
        }
        // Which speed actually served the call ("fast" or "standard"), and why
        // fast mode was off when it was: asking for it does not guarantee it.
        if (isset($out['usage']['speed'])) {
            $usage['speed'] = isset($usage['speed']) && $usage['speed'] !== $out['usage']['speed']
                ? 'mixed' : $out['usage']['speed'];
        }
        foreach (['fast_mode_state', 'fast_mode_disabled_reason'] as $k) {
            if (isset($out[$k])) {
                $usage[$k] = $out[$k];
            }
        }

        $run->update([
            'claude_session_id' => $out['session_id'] ?? $run->claude_session_id,
            'usage'       => $usage,
            'cost_usd'    => round(($run->cost_usd ?? 0) + (float) ($out['total_cost_usd'] ?? 0), 4),
            'duration_ms' => ($run->duration_ms ?? 0) + (int) ($out['duration_ms'] ?? 0),
            'num_turns'   => ($run->num_turns ?? 0) + (int) ($out['num_turns'] ?? 0),
        ]);
        // An error ending leaves the result.json the model was writing as it
        // read, and a draft is well-formed from the first batch of sheets on:
        // runs #134/#135 were cut off by the account and their "pending"
        // drafts were recorded as answers. So an error ending is never
        // finalized; the session is resumed to finish (unfinished()).
        $this->claudeEnding = ! empty($out['is_error'])
            ? 'The analysis ended with ' . ($out['subtype'] ?? 'an error') . ': '
              . mb_substr((string) ($out['result'] ?? ''), 0, 300)
            : null;
    }

    private ?string $claudeEnding = null;

    /** The answer to a call that ended on an error: its draft is not a reading, so it goes back to be finished. */
    private function unfinished(): array
    {
        return ['ok' => false, 'errors' => ["The analysis stopped before it was finished ({$this->claudeEnding}), "
            . 'so result.json is only a draft. Finish reading the slide as the instructions set out, complete '
            . 'every field of result.json, and validate it.']];
    }

    /**
     * Stop a run whose model stepped outside its folder or whose helper
     * script changed: its answer may not come from the tissue alone, and
     * finalize would execute the changed script.
     */
    private function guard(V2DiagnoseRunner $runner, V2Diagnosis $run): void
    {
        if ($v = $runner->integrityViolations($run)) {
            throw new \RuntimeException('Integrity check failed, result discarded: '
                . implode(' | ', array_slice($v, 0, 8)));
        }
    }

    private function repairPrompt(array $errors): string
    {
        return "Your result.json failed validation with these errors:\n- "
            . implode("\n- ", array_slice($errors, 0, 40))
            . "\n\nFix result.json, run the validate helper until it reports ok, then reply DONE.";
    }
}
