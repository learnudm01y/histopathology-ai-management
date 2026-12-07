<?php

namespace App\Services\DemoPortal;

use App\Jobs\RunV2Diagnosis;
use App\Models\Organ;
use App\Models\V2Diagnosis;
use App\Services\V2DiagnoseRunner;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;

/**
 * The demo portal's view of V2 Diagnose runs (config/demo_portal.php).
 *
 * A portal run is an ordinary V2 run with origin 'portal' and the portal's
 * reference, on a queue the workers serve first. What leaves this class is
 * a projection: status in the portal's terms and, once finished, the
 * exported result (scripts/portal_export.py). Stage messages, errors,
 * transcripts, usage and timings stay here.
 */
class DemoAnalyses
{
    public const ORIGIN = 'portal';

    /** Files a result may be fetched as. */
    public const FILE_PATTERN = '/^(overview\.jpg|heatmap\.png|roi-(0[1-9]|1[0-2])\.jpg)$/';

    private const SLIDE_EXTENSIONS = '/\.(svs|tiff?|ndpi|scn)$/i';

    public function __construct(private readonly V2DiagnoseRunner $runner) {}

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

    /** True when today's portal runs have reached the daily limit. */
    public function atCapacity(): bool
    {
        return V2Diagnosis::where('origin', self::ORIGIN)
            ->where('created_at', '>=', now('UTC')->startOfDay())
            ->count() >= max(0, (int) config('demo_portal.daily_limit'));
    }

    /**
     * Start a run for the reference, or find the one it already started.
     *
     * @return array{0: V2Diagnosis, 1: bool} the run, and whether it is new
     */
    public function submit(string $reference, string $slide, string $organ, ?string $stain): array
    {
        if ($run = $this->find($reference)) {
            return [$run, false];
        }
        try {
            $run = V2Diagnosis::create([
                'origin'       => self::ORIGIN,
                'external_ref' => $reference,
                'organ'        => $this->organName($organ),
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
            'analysing'               => ['analysing', 'Model C is reading the slide'],
            'finalising'              => ['finalising', 'Finalising the result'],
            'completed'               => ['completed', 'Completed'],
            default                   => ['failed', 'The analysis could not be completed'],
        };

        return [
            'reference'        => $run->external_ref,
            'status'           => $status,
            'stage_label'      => $label,
            'progress_percent' => $this->progress($run, $status),
            'waiting_reason'   => $status === 'waiting' ? 'capacity' : null,
            'error_code'       => $status === 'failed' ? $this->errorCode($run) : null,
            'model'            => (string) config('demo_portal.model_name'),
            'created_at'       => $run->created_at?->toIso8601String(),
            'started_at'       => $run->started_at?->toIso8601String(),
            'finished_at'      => $status === 'completed' || $status === 'failed'
                ? $run->finished_at?->toIso8601String() : null,
        ];
    }

    /** The finished result, exported on first use. Null while the run has not completed. */
    public function result(V2Diagnosis $run): ?array
    {
        if ($run->status !== 'completed') {
            return null;
        }
        $x = json_decode((string) file_get_contents($this->export($run) . '/export.json'), true) ?: [];

        $dx = $x['diagnosis'] ?? [];
        $findings = array_filter(array_map(fn ($v) => $this->clean($v), (array) ($x['findings'] ?? [])));

        return [
            'reference' => $run->external_ref,
            'model'     => (string) config('demo_portal.model_name'),
            'diagnosis' => [
                'code'       => $this->clean($dx['code'] ?? $run->diagnosis_code),
                'label'      => $this->clean($dx['label'] ?? $run->diagnosis),
                'confidence' => isset($dx['confidence']) ? round((float) $dx['confidence'], 3)
                    : ($run->confidence !== null ? round($run->confidence, 3) : null),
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

    private function errorCode(V2Diagnosis $run): string
    {
        return preg_match('/not readable|never became readable/i', (string) $run->error)
            ? 'SLIDE_NOT_READABLE' : 'ANALYSIS_FAILED';
    }

    /** The organ as this site names it: the portal sends its own key ("breast"). */
    private function organName(string $organ): string
    {
        $key = Str::of($organ)->replace(['-', '_'], ' ')->squish()->lower()->toString();
        return Organ::whereRaw('LOWER(name) = ?', [$key])->value('name') ?? Str::title($key);
    }

    /** Text bound for the portal, with any vendor or tool name replaced by the model's. */
    private function clean(mixed $v): ?string
    {
        if (! is_string($v) || trim($v) === '') {
            return null;
        }
        return trim(preg_replace('/\b(claude(\s+code)?|anthropic)\b/i', (string) config('demo_portal.model_name'), $v));
    }
}
