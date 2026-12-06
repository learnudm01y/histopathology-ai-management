<?php

/*
 * Speed and accuracy of V2 Diagnose runs, from the database and each run's
 * own records (progress.json, claude_calls.jsonl, tool_calls.jsonl).
 *
 *   php scripts/v2_speed_report.php csv 130-157 158-183     one row per run
 *   php scripts/v2_speed_report.php summary 130-157 158-183 by group, and paired
 *
 * A run's group is the experiment named in its stage log ("E2: ..."), E1 for
 * runs that name none. Times are seconds:
 *   total   started_at → finished_at (queue wait excluded)
 *   prep    started_at → the analysis starting (fetch, tiling, view images,
 *           or linking a slide prepared in advance)
 *   claude  the model's calls, as the runner timed them
 *   other   the rest: checking the result, converting it to slide coordinates
 */

$base = getenv('APP_BASE') ?: dirname(__DIR__);   // APP_BASE: run a copy from elsewhere
require "{$base}/vendor/autoload.php";
$app = require "{$base}/bootstrap/app.php";
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Models\V2Diagnosis;

$mode = $argv[1] ?? 'csv';
$ids = [];
foreach (array_slice($argv, 2) as $range) {
    $p = array_map('intval', explode('-', $range));
    $ids = array_merge($ids, range($p[0], $p[1] ?? $p[0]));
}
$runner = app(App\Services\V2DiagnoseRunner::class);

$rows = [];
$runs = V2Diagnosis::with(['sample:id,entity_submitter_id,file_name,category_id,disease_subtype_id',
        'sample.category:id,label_en', 'sample.diseaseSubtype:id,name'])
    ->whereIn('id', $ids)->orderBy('id')->get();
foreach ($runs as $r) {
    $dir = $runner->runDir($r);
    $events = $r->events ?? [];
    $group = 'E1';
    foreach ($events as $e) {
        if (preg_match('/\b(E\d+):/', (string) ($e['message'] ?? ''), $m)) {
            $group = $m[1];
            break;
        }
    }
    $progress = json_decode((string) @file_get_contents("{$dir}/progress.json"), true)['started'] ?? [];
    $calls = array_values(array_filter(array_map(fn ($l) => json_decode($l, true),
        @file("{$dir}/claude_calls.jsonl", FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [])));
    $claude = $api = 0;
    foreach ($calls as $c) {
        $claude += (int) ($c['seconds'] ?? 0);
        $api += (int) ((json_decode((string) ($c['stdout'] ?? ''), true)['duration_api_ms'] ?? 0) / 1000);
    }
    $t0 = $r->started_at?->timestamp;
    $t1 = $r->finished_at?->timestamp;
    $analysis = $progress['survey'] ?? $progress['report'] ?? null;
    $total = $t0 && $t1 ? $t1 - $t0 : null;
    $prep = $t0 && $analysis ? max(0, $analysis - $t0) : null;
    $verdict = $r->verdict()['result'] ?? null;
    // A run that waited for the usage limit was timed across the wait; its
    // answer counts, its times do not.
    $waited = (bool) array_filter($events, fn ($e) => ($e['status'] ?? null) === 'waiting_quota');
    $rows[] = [
        'run' => $r->id, 'group' => $group, 'sample' => $r->sample_id,
        'slide' => $r->sample?->entity_submitter_id ?: $r->sample?->file_name,
        'truth' => $r->recordedClass(), 'answer' => $r->diagnosis_code, 'confidence' => $r->confidence,
        'result' => $r->status === 'failed' ? 'failed' : $verdict,
        'model' => $r->claude_model, 'speed' => $r->usage['speed'] ?? null,
        'fast_mode' => $r->usage['fast_mode_state'] ?? null,
        'tiles' => $r->patches, 'total' => $total, 'prep' => $prep, 'claude' => $calls ? $claude : null,
        'api' => $calls ? $api : null, 'other' => $total !== null && $prep !== null && $calls ? $total - $prep - $claude : null,
        'output_tokens' => $r->usage['output_tokens'] ?? null, 'turns' => $r->num_turns,
        'tool_calls' => count(@file("{$dir}/tool_calls.jsonl", FILE_SKIP_EMPTY_LINES) ?: []),
        'regions' => $r->regions_count, 'status' => $r->status, 'waited_for_limit' => $waited ? 1 : 0,
        'error' => $r->error ? mb_substr(preg_replace('/\s+/', ' ', $r->error), 0, 160) : null,
    ];
}

if ($mode === 'csv') {
    $out = fopen('php://stdout', 'w');
    fputcsv($out, array_keys($rows[0] ?? ['run' => null]));
    foreach ($rows as $row) {
        fputcsv($out, $row);
    }
    exit(0);
}

$median = function (array $v) {
    $v = array_values(array_filter($v, fn ($x) => $x !== null));
    if (! $v) {
        return '-';
    }
    sort($v);
    $n = count($v);
    return $n % 2 ? $v[intdiv($n, 2)] : ($v[$n / 2 - 1] + $v[$n / 2]) / 2;
};
$by = [];
foreach ($rows as $row) {
    $by[$row['group']][] = $row;
}
ksort($by);
foreach ($by as $g => $rs) {
    $done = array_filter($rs, fn ($x) => $x['status'] === 'completed' && ! $x['waited_for_limit']);
    $res = array_count_values(array_map(fn ($x) => (string) $x['result'], $rs));
    $scored = ($res['correct'] ?? 0) + ($res['partial'] ?? 0) + ($res['wrong'] ?? 0);
    printf("%s  runs %d (timed %d; waited for the usage limit %d)  model %s  speed %s\n", $g, count($rs), count($done),
        count(array_filter($rs, fn ($x) => $x['waited_for_limit'])),
        implode('/', array_unique(array_filter(array_column($rs, 'model')))) ?: '-',
        implode('/', array_unique(array_filter(array_column($rs, 'speed')))) ?: '-');
    printf("    median s: total %s  prep %s  claude %s  other %s   output tokens %s  tool calls %s\n",
        $median(array_column($done, 'total')), $median(array_column($done, 'prep')),
        $median(array_column($done, 'claude')), $median(array_column($done, 'other')),
        $median(array_column($done, 'output_tokens')), $median(array_column($done, 'tool_calls')));
    printf("    within 120 s: %d of %d completed (prep included);  claude+other within 120 s: %d\n",
        count(array_filter($done, fn ($x) => $x['total'] !== null && $x['total'] <= 120)), count($done),
        count(array_filter($done, fn ($x) => $x['claude'] !== null && $x['claude'] + $x['other'] <= 120)));
    printf("    accuracy: %s — %s\n", json_encode($res),
        $scored ? round(100 * ($res['correct'] ?? 0) / $scored) . "% correct of {$scored} scored" : 'nothing scored');
}

// Paired: the same slide across groups.
$bySample = [];
foreach ($rows as $row) {
    $bySample[$row['sample']][$row['group']] = $row;
}
$groups = array_keys($by);
echo "\npaired by slide (answer result total-seconds):\n";
printf("%-8s %-7s %s\n", 'sample', 'truth', implode('  ', array_map(fn ($g) => str_pad($g, 22), $groups)));
foreach ($bySample as $s => $gs) {
    if (count($gs) < 2) {
        continue;
    }
    $any = reset($gs);
    printf("%-8s %-7s %s\n", $s, $any['truth'], implode('  ', array_map(fn ($g) => str_pad(isset($gs[$g])
        ? ($gs[$g]['answer'] ?? '-') . ' ' . ($gs[$g]['result'] ?? '-') . ' ' . ($gs[$g]['total'] ?? '-') : '', 22), $groups)));
}
