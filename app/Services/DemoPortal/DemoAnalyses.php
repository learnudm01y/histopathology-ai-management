<?php

namespace App\Services\DemoPortal;

use App\Jobs\RunV2Diagnosis;
use App\Models\V2Diagnosis;
use App\Services\V2DiagnoseRunner;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Symfony\Component\Process\Process;

/**
 * The demo portal's view of V2 Diagnose runs (config/demo_portal.php).
 *
 * A portal run is an ordinary V2 run with origin 'portal' and the portal's
 * reference, on a queue the workers serve first. What leaves this class is
 * a projection: status in the portal's terms and, once finished, the
 * exported result (scripts/portal_export.py) with the contract's result
 * fields (PortalOutcome). Stage messages, error text, transcripts and usage
 * stay here.
 *
 * Organ and stain come only from the contract's allow-lists
 * (ModelCContract): what the portal sends is matched against them and the
 * contract's own names are stored and sent to the engine, never the text the
 * portal sent.
 */
class DemoAnalyses
{
    public const ORIGIN = 'portal';

    /** Files a result may be fetched as. */
    public const FILE_PATTERN = '/^(overview\.jpg|heatmap\.png|roi-(0[1-9]|1[0-2])\.jpg)$/';

    private const SLIDE_EXTENSIONS = '/\.(svs|tiff?|ndpi|scn)$/i';

    public function __construct(private readonly V2DiagnoseRunner $runner,
                                private readonly ModelCContract $contract,
                                private readonly PortalOutcome $outcome) {}

    public function find(string $reference): ?V2Diagnosis
    {
        return V2Diagnosis::where('origin', self::ORIGIN)->where('external_ref', $reference)->first();
    }

    /** The slide at $path, resolved, when it is a readable slide under a hand-over folder; else null. */
    public function slide(string $path): ?string
    {
        $real = realpath($path);
        if (! $real || ! is_file($real) || ! is_readable($real) || ! preg_match(self::SLIDE_EXTENSIONS, $real)) {
            return null;
        }
        foreach ((array) config('demo_portal.slide_roots') as $root) {
            $root = realpath($root);
            if ($root && str_starts_with($real, rtrim($root, '/\\') . DIRECTORY_SEPARATOR)) {
                return $real;
            }
        }
        return null;
    }

    /** Bound outstanding work independently of the portal's account allowances. */
    public function atCapacity(): bool
    {
        return V2Diagnosis::where('origin', self::ORIGIN)
            ->whereIn('status', V2Diagnosis::RUNNING)
            ->count() >= max(0, (int) config('demo_portal.queue_limit'));
    }

    /**
     * The organ and stain a request names, as the contract names them:
     * [organ entry, canonical stain, null] when both are admitted, else
     * [.., .., error code]. Anything not on the contract's lists is refused,
     * never passed on as text. A sample is never analysed without its stain
     * (owner's decision, 2026-12-16): no stain is STAIN_REQUIRED.
     *
     * @return array{0: ?array, 1: ?string, 2: ?string}
     */
    public function admit(string $organ, ?string $stain): array
    {
        if ($stain === null || trim($stain) === '') {
            return [null, null, 'STAIN_REQUIRED'];
        }
        $o = $this->contract->supportedOrgan($organ);
        if (! $o) {
            return [null, null, 'UNSUPPORTED_ORGAN'];
        }
        $canonical = $this->contract->stain($o, $stain);
        return $canonical ? [$o, $canonical, null] : [$o, null, 'UNSUPPORTED_STAIN'];
    }

    /**
     * Start a run for the reference, or find the one it already started.
     * $organ is the contract's entry (admit()), $stain its canonical name.
     *
     * @return array{0: V2Diagnosis, 1: bool} the run, and whether it is new
     */
    public function submit(string $reference, string $slide, array $organ, string $stain, string $engine = 'claude', ?string $model = null): array
    {
        if (!in_array($engine, V2Diagnosis::ENGINES, true)) {
            throw new \InvalidArgumentException('Unknown analysis engine.');
        }
        if ($run = $this->find($reference)) {
            return [$run, false];
        }
        try {
            $run = V2Diagnosis::create([
                'origin'       => self::ORIGIN,
                'external_ref' => $reference,
                'engine'       => $engine,
                'options'      => $model === null ? null : ['gemini_model' => $model],
                'organ'        => (string) $organ['engine_organ'],
                'stain'        => $stain,
                'wsi_path'     => $slide,
                'status'       => 'queued',
            ]);
        } catch (QueryException $e) {
            // The same reference sent twice at once: the unique key let one in.
            if ($run = $this->find($reference)) {
                return [$run, false];
            }
            throw $e;
        }
        $run->stage('queued', 'Queued from the demo portal.');
        RunV2Diagnosis::dispatch($run->id);
        return [$run, true];
    }

    /** The run's state in the portal's terms. */
    public function status(V2Diagnosis $run): array
    {
        [$status, $label] = match ($run->status) {
            'queued', 'waiting_slide' => ['queued', 'Waiting in the queue'],
            'waiting_quota'           => ['waiting', 'Waiting for analysis capacity'],
            'tiling', 'preparing'     => ['preparing', 'Preparing the slide'],
            'analysing'               => ['analysing', $run->isGemini() ? 'HCMA-AI V3 is reading the slide' : 'Model C is reading the slide'],
            'finalising'              => ['finalising', 'Finalising the result'],
            'completed'               => ['completed', 'Completed'],
            default                   => ['failed', 'The analysis could not be completed'],
        };

        $state = $this->outcome->state($run);
        return [
            'reference'        => $run->external_ref,
            'status'           => $status,
            'stage_label'      => $label,
            'reader'           => match ($run->engine) { 'gemini' => 'v3', 'codex' => 'v2', default => 'v1' },
            'progress_percent' => $this->progress($run, $status),
            'waiting_reason'   => $status === 'waiting' ? 'capacity' : null,
            'error_code'       => $status === 'failed' ? $state['error']['code'] ?? 'ANALYSIS_FAILED' : null,
            'model'            => $run->isGemini() ? 'HCMA-AI V3' : (string) config('demo_portal.model_name'),
            'created_at'       => $run->created_at?->toIso8601String(),
            'started_at'       => $run->started_at?->toIso8601String(),
            'finished_at'      => $status === 'completed' || $status === 'failed'
                ? $run->finished_at?->toIso8601String() : null,
            // The contract's result fields (null while running): separate from status.
            'result_state'        => $state['result_state'],
            'not_analyzed_reason' => $state['not_analyzed_reason'],
            'error'               => $state['error'],
        ];
    }

    /**
     * The finished result: the completed answer, exported on first use, or
     * for a failed run the not-analysed outcome. Null while the run is still
     * going. Either way it carries the contract's result fields.
     */
    public function result(V2Diagnosis $run): ?array
    {
        if ($run->status === 'failed') {
            return $this->notAnalysed($run);
        }
        if ($run->status !== 'completed') {
            return null;
        }
        $file = $this->export($run) . '/export.json';
        $x = json_decode((string) file_get_contents($file), true) ?: [];

        $dx = $x['diagnosis'] ?? [];
        $findings = array_filter(array_map(fn ($v) => $this->clean($v), (array) ($x['findings'] ?? [])));
        $code = $this->clean($dx['code'] ?? $run->diagnosis_code);
        $engine = isset($dx['confidence']) ? (float) $dx['confidence']
            : ($run->confidence !== null ? (float) $run->confidence : null);
        // The one confidence: diagnosis.confidence is the same number, kept for older readers.
        $confidence = $this->outcome->confidence($run, $engine);
        $state = $this->outcome->state($run, $code);

        return [
            'reference' => $run->external_ref,
            'status'    => 'completed',
            'model'     => $run->isGemini() ? 'HCMA-AI V3' : (string) config('demo_portal.model_name'),
            'result_state'        => $state['result_state'],
            'not_analyzed_reason' => $state['not_analyzed_reason'],
            'confidence'          => $confidence,
            'timings'             => $this->outcome->timings($run, $file),
            'engine'              => $this->outcome->engine($run, $this->runner->runDir($run)),
            'error'               => $state['error'],
            'follow_up'           => $this->outcome->followUp($run),
            'diagnosis' => [
                'code'       => $code,
                'label'      => $this->clean($dx['label'] ?? $run->diagnosis),
                'confidence' => $confidence['value'] ?? null,
            ],
            'summary'   => $this->clean($x['summary'] ?? $run->summary),
            'findings'  => $findings ?: null,
            'slide'     => $x['slide'] ?? null,
            'overview'  => $x['overview'] ?? null,
            'heatmap'   => $x['heatmap'] ?? null,
            'rois'      => array_values(array_map(fn (array $r) => [
                'rank'   => (int) $r['rank'],
                'id'     => (string) $r['id'],
                'label'  => $this->clean($r['label'] ?? '') ?? '',
                'score'  => (float) $r['score'],
                'note'   => $this->clean($r['note'] ?? '') ?? '',
                'box_l0' => $r['box_l0'],
                'box'    => $r['box'],
                'file'   => $r['file'],
            ], array_slice((array) ($x['rois'] ?? []), 0, (int) config('demo_portal.max_regions', 12)))),
            'coverage'  => $x['coverage'] ?? null,
        ];
    }

    /** A failed run's result: not analysed, why, and the fixed error; no answer. */
    private function notAnalysed(V2Diagnosis $run): array
    {
        $state = $this->outcome->state($run);
        return [
            'reference' => $run->external_ref,
            'status'    => 'failed',
            'model'     => $run->isGemini() ? 'HCMA-AI V3' : (string) config('demo_portal.model_name'),
            'result_state'        => $state['result_state'],
            'not_analyzed_reason' => $state['not_analyzed_reason'],
            'confidence'          => null,
            'timings'             => $this->outcome->timings($run),
            'engine'              => $this->outcome->engine($run, $this->runner->runDir($run)),
            'error'               => $state['error'],
            'follow_up'           => [],
            'diagnosis' => ['code' => null, 'label' => null, 'confidence' => null],
            'summary'   => null,
            'findings'  => null,
            'slide'     => null,
            'overview'  => null,
            'heatmap'   => null,
            'rois'      => [],
            'coverage'  => null,
        ];
    }

    /** A result file's path, or null. */
    public function file(V2Diagnosis $run, string $name): ?string
    {
        if ($run->status !== 'completed' || ! preg_match(self::FILE_PATTERN, $name)) {
            return null;
        }
        $path = $this->export($run) . '/' . $name;
        return is_file($path) ? $path : null;
    }

    /**
     * RUN/portal: the result as the portal sees it, made once by
     * scripts/portal_export.py and swapped in whole, so a reader never sees
     * half of it.
     */
    public function export(V2Diagnosis $run): string
    {
        $dir = $this->runner->runDir($run);
        $out = "{$dir}/portal";
        if (is_file("{$out}/export.json")) {
            return $out;
        }
        return Cache::lock("demo-portal:export:{$run->id}", 600)->block(300, function () use ($dir, $out) {
            if (is_file("{$out}/export.json")) {
                return $out;
            }
            $tmp = "{$out}.tmp" . getmypid();
            File::deleteDirectory($tmp);
            $p = new Process([config('v2_diagnose.python'), base_path('scripts/portal_export.py'), $dir, $tmp,
                              '--regions', (string) config('demo_portal.max_regions', 12)]);
            $p->setTimeout(600);
            $p->run();
            if (! $p->isSuccessful() || ! is_file("{$tmp}/export.json")) {
                File::deleteDirectory($tmp);
                throw new \RuntimeException('Portal export failed: ' . mb_substr(trim($p->getErrorOutput()), -800));
            }
            File::deleteDirectory($out);
            if (! @rename($tmp, $out)) {
                File::deleteDirectory($tmp);
                throw new \RuntimeException('Portal export could not be put in place.');
            }
            return $out;
        });
    }

    /** Portal runs waiting and running now. */
    public function queue(): array
    {
        $rows = V2Diagnosis::where('origin', self::ORIGIN)->whereIn('status', V2Diagnosis::RUNNING)
            ->pluck('status');
        $waiting = $rows->filter(fn ($s) => in_array($s, ['queued', 'waiting_slide', 'waiting_quota'], true))->count();
        return ['waiting' => $waiting, 'running' => $rows->count() - $waiting];
    }

    /**
     * The run page's own overall percentage (V2DiagnoseRunner::progress: each
     * step owns a fixed band, so it only moves forward). A step's own count
     * cannot be used alone: the survey reaches 100% of its sheets and the
     * report then starts again from its own 35%.
     */
    private function progress(V2Diagnosis $run, string $status): ?int
    {
        if ($status === 'completed') {
            return 100;
        }
        if (in_array($status, ['failed', 'waiting', 'queued'], true)) {
            return null;
        }
        try {
            return (int) $this->runner->progress($run)['percent'];
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Text bound for the portal, with any vendor, tool or model name replaced
     * by the model's: "Claude", "Claude Code", a model id such as
     * "claude-opus-5-5" or "Claude Sonnet 4.5", "Opus 5", "Anthropic".
     */
    private function clean(mixed $v): ?string
    {
        if (! is_string($v) || trim($v) === '') {
            return null;
        }
        $vendor = '/\b(?:claude(?:[\s-]+(?:code|opus|sonnet|haiku|\d+(?:[.-]\d+)*))*'
            . '|(?:opus|sonnet|haiku)[\s-]+\d+(?:[.-]\d+)*|anthropic)\b/i';
        return trim(preg_replace($vendor, (string) config('demo_portal.model_name'), $v));
    }
}
