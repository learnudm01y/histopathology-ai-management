<?php

namespace App\Services;

use App\Models\DataSource;
use App\Models\ServerName;
use App\Models\TrainingRun;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Process;
use RuntimeException;
use Throwable;

/**
 * Follows the mobile training: reads its state from the GPU machine, stores it in training_runs,
 * and shapes what the monitoring page shows.
 */
class MobileTrainingMonitor
{
    private const SNAPSHOT = 'mobile-training.snapshot';
    private const OUTSIDE = 'stanford_large';
    private const SAME_SOURCE = 'crcval7k';

    // ── Reading ───────────────────────────────────────────────────────────

    /** One round: machine state, then the training's own files. Never throws; a problem is kept and shown. */
    public function sync(): array
    {
        $snapshot = array_merge($this->snapshot(), ['checked_at' => now()->toIso8601String(), 'problem' => null]);

        // Between rounds there is no machine: it is deleted once its results are archived.
        if (! config('mobile_training.pod_id')) {
            $snapshot = array_merge($snapshot, ['machine' => ['running' => false, 'gpu' => null], 'gpu' => null]);
            Cache::forever(self::SNAPSHOT, $snapshot);

            return $snapshot;
        }

        try {
            $pod = $this->pod();
            $snapshot['machine'] = [
                'running' => ($pod['desiredStatus'] ?? null) === 'RUNNING',
                'gpu'     => $pod['machine']['gpuDisplayName'] ?? null,
            ];
            if ($snapshot['machine']['running']) {
                $feed = $this->readFeed($pod);
                $this->store($feed);
                $snapshot['feed_at'] = $feed['utc'];
                $snapshot['gpu'] = $feed['gpu'] ?? null;
                $snapshot['log'] = array_slice(array_filter($feed['log'] ?? [], 'is_string'), -12);
            } else {
                $snapshot['gpu'] = null;
            }
        } catch (Throwable $e) {
            report($e);
            $snapshot['problem'] = $e instanceof RuntimeException
                ? $e->getMessage()
                : 'The training state could not be read. Details are in the server log.';
        }

        Cache::forever(self::SNAPSHOT, $snapshot);

        return $snapshot;
    }

    public function snapshot(): array
    {
        return Cache::get(self::SNAPSHOT, []);
    }

    private function pod(): array
    {
        $id = config('mobile_training.pod_id');
        $key = ServerName::whereNotNull('runpod_api_key')->first()?->runpod_api_key
            ?? throw new RuntimeException('No server has a RunPod key.');

        try {
            $pod = (new RunPodService($key))->getPod($id);
        } catch (Throwable) {        // the client's own message can carry the request address, key included
            throw new RuntimeException('RunPod did not answer.');
        }

        return $pod ?? throw new RuntimeException('The training machine was not found on RunPod.');
    }

    /** The key is limited on the machine to one command, so whatever is asked, the answer is the feed. */
    private function readFeed(array $pod): array
    {
        $port = collect($pod['runtime']['ports'] ?? [])
            ->first(fn ($p) => ($p['privatePort'] ?? null) === 22 && ($p['isIpPublic'] ?? false));
        if (! $port) {
            throw new RuntimeException('The training machine is starting; it has no address yet.');
        }

        $result = Process::timeout(30)->run([
            'ssh', '-i', config('mobile_training.ssh_key'), '-p', (string) $port['publicPort'],
            '-o', 'BatchMode=yes', '-o', 'IdentitiesOnly=yes', '-o', 'ConnectTimeout=10', '-o', 'LogLevel=ERROR',
            // The machine gets a new identity at every start, so there is none to remember.
            '-o', 'StrictHostKeyChecking=no', '-o', 'UserKnownHostsFile=/dev/null',
            config('mobile_training.ssh_user') . '@' . $port['ip'], 'feed',
        ]);
        $feed = json_decode($result->output(), true);
        if (! $result->successful() || ! is_array($feed) || ! is_array($feed['experiments'] ?? null) || ! isset($feed['utc'])) {
            throw new RuntimeException('The training machine is on but its state could not be read.');
        }

        return $feed;
    }

    /** One training_runs row per experiment. What is already stored and not in the feed is kept. */
    public function store(array $feed): void
    {
        $runs = $this->runs();
        $modelId = $runs->first()?->feature_model_id;

        foreach ($feed['experiments'] as $name => $data) {
            $hash = sha1(json_encode($data));
            $run = $runs->get($name);
            if ($run && ($run->metrics['feed_sha1'] ?? null) === $hash) {
                continue;
            }
            $run ??= new TrainingRun([
                'feature_model_id' => $modelId, 'model_type' => 'small_cnn', 'label_type' => 'tissue_tile', 'n_classes' => 9,
                'sample_count' => config("mobile_training.experiments.$name.images", 0),
                'use_class_weights' => false, 'hierarchy_consistent_inference' => false,
                'epochs' => $data['config']['epochs'] ?? 30, 'learning_rate' => $data['config']['lr'] ?? 0.1,
            ]);
            $seeds = collect($data['seeds'] ?? []);
            $status = $this->statusOf($data);
            $run->fill([
                'status'      => $status,
                'metrics'     => array_merge($run->metrics ?? [], [
                    'project'    => config('mobile_training.project'), 'experiment' => $name, 'feed_sha1' => $hash,
                    'live'       => $data,
                    'evaluation' => $data['evaluation'] ?? $run->metrics['evaluation'] ?? null,
                ]),
                'started_at'  => $this->time($seeds->pluck('started_utc')->filter()->min()),
                'finished_at' => $status === 'processing' ? null : $this->time($seeds->pluck('ended_utc')->filter()->max()),
            ])->save();
        }
    }

    private function statusOf(array $data): string
    {
        $states = collect($data['seeds'] ?? [])->pluck('state');
        if ($states->contains('failed')) {
            return 'failed';
        }
        $done = $states->filter(fn ($s) => $s === 'finished')->count() >= config('mobile_training.repeats');

        return $done && ! empty($data['evaluation']) ? 'completed' : 'processing';
    }

    private function time(?string $utc): ?Carbon
    {
        return $utc ? Carbon::parse($utc)->setTimezone(config('app.timezone')) : null;
    }

    /** @return Collection<string, TrainingRun> by experiment name */
    private function runs(): Collection
    {
        return TrainingRun::where('metrics->project', config('mobile_training.project'))->orderBy('id')->get()
            ->keyBy(fn (TrainingRun $r) => $r->metrics['experiment']);
    }

    // ── Showing ───────────────────────────────────────────────────────────

    public function page(): array
    {
        $snapshot = $this->snapshot();
        $feedAt = isset($snapshot['feed_at']) ? Carbon::parse($snapshot['feed_at']) : null;
        $on = (bool) ($snapshot['machine']['running'] ?? false);
        $fresh = $on && $feedAt?->gt(now()->subMinutes(config('mobile_training.stale_after_minutes')));
        $experiments = $this->runs()->map(fn (TrainingRun $r, string $name) => $this->experiment($r, $name, $on))->values();

        return [
            'machine'     => ['on' => $on, 'name' => $snapshot['machine']['gpu'] ?? null, 'gpu' => $on ? ($snapshot['gpu'] ?? null) : null],
            'checked_at'  => $snapshot['checked_at'] ?? null,
            'feed_at'     => $feedAt?->toIso8601String(),
            'fresh'       => $fresh,
            'problem'     => $snapshot['problem'] ?? null,
            'log'         => $snapshot['log'] ?? [],
            'active'      => $experiments->firstWhere('active', true)['name'] ?? null,
            'experiments' => $experiments->all(),
        ];
    }

    /** The running experiment only, for the dashboard. */
    public function active(): ?array
    {
        $page = $this->page();

        return collect($page['experiments'])->firstWhere('active', true)
            ? ['fresh' => $page['fresh']] + collect($page['experiments'])->firstWhere('active', true) : null;
    }

    public function datasets(): Collection
    {
        return DataSource::where('description', 'like', 'Mobile training,%')->orderBy('id')->get(['name', 'full_name', 'base_url', 'description']);
    }

    private function experiment(TrainingRun $run, string $name, bool $machineOn): array
    {
        $live = $run->metrics['live'] ?? [];
        $about = config("mobile_training.experiments.$name", []);
        $seeds = collect($live['seeds'] ?? []);
        $epochs = (int) ($live['config']['epochs'] ?? $run->epochs ?: 30);
        $repeats = max((int) config('mobile_training.repeats'), $seeds->count());
        $current = $seeds->first(fn ($s) => ($s['state'] ?? null) === 'running');
        $evaluation = $run->metrics['evaluation'] ?? [];
        $outside = $this->scores($evaluation[self::OUTSIDE] ?? null);

        $done = $seeds->sum(fn ($s) => $this->epochsDone($s, $epochs));
        $left = max($repeats * $epochs - $done, 0);
        $pace = $seeds->flatMap(fn ($s) => collect($s['history'] ?? [])->pluck('seconds'))->filter()->take(-5)->avg();
        $training = $run->status === 'processing';

        return [
            'name'     => $name,
            'title'    => $about['title'] ?? $name,
            'about'    => $about['about'] ?? null,
            'caution'  => $about['caution'] ?? null,
            'status'   => $run->status,
            'active'   => $training && $machineOn,
            'phase'    => match (true) {
                $run->status === 'completed' => 'Finished',
                $run->status === 'failed'    => 'Failed',
                ! $machineOn                 => 'Paused, the machine is off',
                $left <= 0                   => 'Training done, checking the results',
                default                      => 'Training',
            },
            'percent'  => $training ? min(round(100 * $done / ($repeats * $epochs), 1), 99.9) : ($run->status === 'completed' ? 100 : null),
            'seconds_left' => $training && $machineOn && $pace && $left > 0 ? (int) round($left * $pace) : null,
            'repeats'  => $repeats,
            'epochs'   => $epochs,
            'current'  => $current ? [
                'repeat' => $seeds->keys()->search($seeds->search($current)) + 1,
                'epoch'  => $current['status']['epoch'] ?? null,
                'loss'   => $current['status']['loss'] ?? null,
                'images_per_second' => $current['status']['images_per_second'] ?? null,
            ] : null,
            'images'   => $run->sample_count ?: null,
            'started_at'  => $run->started_at?->toIso8601String(),
            'finished_at' => $run->finished_at?->toIso8601String(),
            'curves'   => $seeds->map(fn ($s) => $s['history'] ?? [])->values()->all(),
            'selected_on' => ($live['config']['field_um'] ?? 64) > 64 ? self::SAME_SOURCE : self::OUTSIDE,
            'outside'  => $outside,
            'same_source' => $this->scores($evaluation[self::SAME_SOURCE] ?? null, 'full_9class'),
            'colour_only' => $live['colour_only'] ?? null,
            'decisions'   => $live['decisions'] ?? [],
            'archive'     => $run->gdrive_output_dir,
        ];
    }

    private function epochsDone(array $seed, int $epochs): float
    {
        if (($seed['state'] ?? null) === 'finished') {
            return $epochs;
        }
        $finished = count($seed['history'] ?? []);
        $status = $seed['status'] ?? [];
        $inside = ($status['state'] ?? null) === 'training' && ($status['epoch'] ?? 0) == $finished + 1 && ($status['steps'] ?? 0) > 0
            ? $status['step'] / $status['steps'] : 0;

        return min($finished + $inside, $epochs);
    }

    private function scores(?array $s, string $scope = 'headline'): ?array
    {
        if (! $s || isset($s['skipped']) || ! isset($s[$scope])) {
            return null;
        }

        return [
            'score'    => $s[$scope]['macro_f1']['mean'] ?? null,
            'spread'   => $s[$scope]['macro_f1']['sd'] ?? null,
            'answered' => $s['coverage']['mean'] ?? null,
            'error'    => $s['risk']['mean'] ?? null,        // among the images it answers
            'recall'   => collect($s['recall'] ?? [])->map(fn ($r) => $r['mean'] ?? null)->all(),
        ];
    }
}
