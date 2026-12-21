<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One V2 Diagnose run. The parsed result (level-0 coordinates) lives on disk
 * as final.json in the run directory; this row holds everything needed to
 * find, filter and audit it.
 */
class V2Diagnosis extends Model
{
    protected $table = 'v2_diagnoses';

    public const RUNNING = ['queued', 'waiting_slide', 'waiting_quota', 'tiling', 'preparing', 'analysing', 'finalising'];

    protected $fillable = [
        'sample_id', 'user_id', 'origin', 'engine', 'external_ref', 'organ', 'stain', 'age', 'sex', 'race', 'clinical_notes',
        'status', 'stage_message', 'events',
        'wsi_path', 'slide_width', 'slide_height', 'base_mpp', 'patch_size', 'target_mpp',
        'scale_l0', 'patches', 'run_dir',
        'claude_model', 'claude_session_id', 'prompt', 'raw_output', 'cost_usd',
        'duration_ms', 'num_turns', 'usage',
        'summary', 'diagnosis_code', 'diagnosis', 'confidence', 'regions_count', 'sam_refined', 'warnings', 'type_check', 'benign_check', 'stain_note', 'confirmatory', 'options', 'error',
        'started_at', 'finished_at',
        // The portal result's timings and versions (docs/portal/MODEL_C_CONTRACT.md).
        'received_at', 'processing_started_at', 'processing_finished_at', 'result_available_at',
        'engine_version', 'system_version', 'prompt_version',
    ];

    protected $casts = [
        'events'      => 'array',
        'usage'       => 'array',
        'warnings'    => 'array',
        'type_check'  => 'array',
        'benign_check' => 'array',
        'stain_note'  => 'array',
        'confirmatory' => 'array',
        'options'     => 'array',
        'sam_refined' => 'boolean',
        'base_mpp'    => 'float',
        'target_mpp'  => 'float',
        'scale_l0'    => 'float',
        'cost_usd'    => 'float',
        'confidence'  => 'float',
        'started_at'  => 'datetime',
        'finished_at' => 'datetime',
        'received_at'            => 'datetime',
        'processing_started_at'  => 'datetime',
        'processing_finished_at' => 'datetime',
        'result_available_at'    => 'datetime',
    ];

    /** Every run is received when it is created, whoever creates it. */
    protected static function booted(): void
    {
        static::creating(function (self $run) {
            $run->received_at ??= now();
        });
    }

    public function sample(): BelongsTo
    {
        return $this->belongsTo(Sample::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** Codes that mean carcinoma, invasive or in situ. */
    private const MALIGNANT = ['IDC', 'ILC', 'MIXED', 'DCIS', 'LCIS', 'MUC', 'TUB', 'MPC', 'MBC', 'MED'];

    /** Other codes for the same recorded diagnosis: counted as right. */
    private const SAME = [
        'LGG'  => ['ASTRO', 'OLIGO', 'ODG', 'OA', 'DA', 'AA', 'AO'],   // grade 2-3 diffuse gliomas
        'PRAD' => ['ACINAR', 'PCA'],
    ];

    /** The right family but another type or grade: counted as partial. */
    private const NEAR = [
        'GBM'  => ['LGG', 'ASTRO', 'OLIGO', 'ODG', 'OA', 'DA', 'AA', 'AO'],
        'LGG'  => ['GBM'],
        'LUAD' => ['NSCLC', 'ADSQ', 'PSC', 'PLEO'],   // pleomorphic/sarcomatoid: a non-small cell carcinoma
        'LUSC' => ['NSCLC', 'ADSQ', 'PSC', 'PLEO'],
    ];

    /** Codes that say no tumour was found. */
    private const NO_TUMOUR = ['NORMAL', 'BENIGN', 'NONDX', 'FA', 'SA', 'PAP', 'UDH', 'FCC', 'ADH', 'ALH', 'FEA'];

    /** Codes that name a benign lesion. */
    private const BENIGN_LESION = ['BENIGN', 'FA', 'PHY', 'UDH', 'FCC', 'ADENOSIS', 'PASH', 'FIBROCYSTIC', 'SA', 'PAP'];

    /** Atypia: not carcinoma, but more than a benign lesion. */
    private const ATYPIA = ['ADH', 'ALH', 'FEA'];

    /**
     * The diagnosis recorded for the slide in the archive, as a class the
     * answer can be compared with: IDC, ILC, PB, Normal — or null when the
     * slide carries no label (an upload, a slide nobody has classified).
     */
    public function recordedClass(): ?string
    {
        return self::classOf($this->sample);
    }

    /** The recorded class of any archive slide (see recordedClass). */
    public static function classOf(?Sample $s): ?string
    {
        if (! $s) {
            return null;
        }
        $sub = strtolower((string) $s->diseaseSubtype?->name);
        $cat = strtolower((string) $s->category?->label_en);
        return match (true) {
            $sub === 'idc' => 'IDC',
            $sub === 'ilc' => 'ILC',
            str_contains($sub, 'benign') || $cat === 'benign' => 'PB',
            $cat === 'normal' => 'Normal',
            $sub !== '' => strtoupper($s->diseaseSubtype->name),
            default => null,
        };
    }

    /**
     * The answer against the recorded diagnosis: correct, partial or wrong,
     * with the reason — the same rules as the evaluation report
     * (reports/v2_eval_2026-09-28.csv). Null when there is nothing to compare:
     * the run has not finished or the slide has no recorded diagnosis.
     *
     * @return array{result: string, truth: string, reason: string}|null
     */
    public function verdict(): ?array
    {
        $truth = $this->recordedClass();
        if (! $truth || $this->status !== 'completed' || ! $this->diagnosis_code) {
            return null;
        }
        $code = strtoupper($this->diagnosis_code);
        [$result, $reason] = $this->judge($truth, $code);
        // A breast carcinoma's type stands only when the independent second
        // reading agrees (type_check). When it does not, the run itself says
        // the type is not confirmed, so it is scored as tumour found, type open.
        $tc = $this->type_check;
        if (in_array($truth, ['IDC', 'ILC'], true) && in_array($code, ['IDC', 'ILC', 'MIXED'], true)
            && in_array(\App\Services\V2DiagnoseRunner::typeOutcome($tc), ['disputed', 'undetermined', 'low_confidence'], true)) {
            [$result, $reason] = ['partial', "tumour found; type not confirmed — {$code} on the first reading, "
                . ($tc['second'] ?? '?') . ' on the independent second'
                . (($tc['second'] ?? null) === $code ? ' at only ' . ($tc['confidence'] ?? '?') : '') . ' (E-cadherin needed)'];
        }
        // A benign answer stands only when the independent readings of the
        // slide's most cellular places agree (benign_check). When they do not,
        // the run itself says a myoepithelial stain is needed: on a carcinoma
        // the tumour was missed by the first reading but the case is left
        // open, and on a benign slide the case is flagged without need.
        $bc = $this->benign_check;
        if (\App\Services\V2DiagnoseRunner::benignOpen($bc) && in_array($code, \App\Services\V2DiagnoseRunner::BENIGN_CHECKED, true)) {
            $votes = \App\Services\V2DiagnoseRunner::benignVotesText($bc);
            if ($result === 'wrong') {
                [$result, $reason] = ['partial', "{$reason}, but the benign answer was not confirmed by independent readings "
                    . "({$votes}): a myoepithelial stain is needed"];
            } elseif ($result === 'correct') {
                [$result, $reason] = ['partial', "{$reason}, but not confirmed by independent readings ({$votes}): "
                    . 'flagged for a myoepithelial stain without need'];
            }
        }
        // A papillary answer that carried the stain note (by rule, no reading)
        // did not close a carcinoma as benign: the tumour was missed by the
        // reading, but the run said a myoepithelial stain was needed first. On
        // a papilloma that stain is what practice asks anyway, so a right
        // answer stays right; an answer on normal tissue stays wrong.
        $sn = $this->stain_note;
        if (! empty($sn['code']) && strtoupper($sn['code']) === $code && $result === 'wrong'
            && ! in_array($truth, ['PB', 'Normal'], true)) {
            [$result, $reason] = ['partial', "{$reason}, but the answer carried the rule's note that a myoepithelial "
                . 'stain is needed before it is called benign'];
        }
        // The AI left the case open and named the test that settles it; with
        // that test's result entered the case has its final diagnosis. Counted
        // apart from the AI's own answers: the AI did not give it, the test did.
        if ($result === 'partial' && ($final = $this->finalDiagnosis())) {
            if ($this->judge($truth, $final['code'])[0] === 'correct') {
                [$result, $reason] = ['completed', "the AI left it open ({$reason}); with {$final['basis']} "
                    . "the case is {$final['code']}, as recorded"];
            } else {
                $reason .= "; with {$final['basis']} the case is {$final['code']}, which is not the recorded {$truth}";
            }
        }
        // A slide whose own tissue contradicts its recorded diagnosis (the
        // diagnosis is the case's, the slide may come from another block) is
        // under review: neither right nor wrong until a pathologist decides.
        // What the answer would have scored stays on the record.
        if ($note = config('v2_diagnose.label_review')[$this->sample_id] ?? null) {
            return ['result' => 'review', 'truth' => $truth, 'scored_as' => $result,
                    'reason' => "the recorded diagnosis is under review for this slide: {$note} (scored as {$result} until then: {$reason})"];
        }
        return ['result' => $result, 'truth' => $truth, 'reason' => $reason];
    }

    /**
     * The AI's own answer against the recorded class, before the type check or
     * any test: what the first reading got right or wrong, never hidden by what
     * came after it. Null when there is nothing to compare.
     */
    public function firstReadingResult(): ?string
    {
        $truth = $this->recordedClass();
        if (! $truth || $this->status !== 'completed' || ! $this->diagnosis_code) {
            return null;
        }
        return $this->judge($truth, strtoupper($this->diagnosis_code))[0];
    }

    /** A code against the recorded class: [correct|partial|wrong, why]. */
    private function judge(string $truth, string $code): array
    {
        return match ($truth) {
            'Normal' => match (true) {
                in_array($code, ['NORMAL', 'BENIGN'], true) => ['correct', 'no disease called on normal tissue'],
                $code === 'NONDX' => ['partial', 'no cancer called, but reported as non-diagnostic rather than normal'],
                $code === 'SUSP' => ['partial', 'no cancer called, but flagged as suspicious on normal tissue'],
                default => ['wrong', "{$code} called on normal tissue"],
            },
            'PB' => match (true) {
                in_array($code, self::BENIGN_LESION, true) => ['correct', 'benign lesion called'],
                $code === 'NORMAL' => ['partial', 'no cancer called, but the benign lesion was missed'],
                in_array($code, [...self::ATYPIA, 'SUSP'], true) => ['partial', "no cancer called, but overcalled as {$code}"],
                default => ['wrong', "{$code} called on a benign lesion"],
            },
            default => match (true) {
                $code === $truth || in_array($code, self::SAME[$truth] ?? [], true) => ['correct', 'right type'],
                $code === 'MIXED' && in_array($truth, ['IDC', 'ILC'], true) => ['partial', 'mixed ductal-lobular called'],
                in_array($code, self::NEAR[$truth] ?? [], true) => ['partial', "tumour found, typed as the related {$code}"],
                $code === 'SUSP' => ['partial', 'tumour suspected but not called'],
                in_array($code, self::NO_TUMOUR, true) => ['wrong', "the tumour was missed ({$code})"],
                default => ['wrong', "tumour found, but typed as {$code}"],
            },
        };
    }

    /** The confirmatory tests a run left open can be settled with. */
    public const CONFIRM_TESTS = [
        'e_cadherin' => 'E-cadherin immunostain (ductal versus lobular)',
        'other'      => 'Another test (molecular panel, immunostains, deeper levels)',
    ];

    /** E-cadherin: membranous staining is ductal; loss, or aberrant cytoplasmic staining, is lobular. */
    public const E_CADHERIN = ['positive' => 'IDC', 'negative' => 'ILC', 'aberrant' => 'ILC'];

    /**
     * The final diagnosis a confirmatory test gave the case, or null.
     *
     * @return array{code: string, basis: string, by: ?string, at: ?string, note: ?string}|null
     */
    public function finalDiagnosis(): ?array
    {
        $c = $this->confirmatory;
        if (empty($c['final_code'])) {
            return null;
        }
        $basis = ($c['test'] ?? null) === 'e_cadherin'
            ? 'E-cadherin ' . ($c['result'] ?? '?')
            : trim(($c['test_name'] ?? 'a test') . (empty($c['result']) ? '' : ': ' . $c['result']));
        return ['code' => strtoupper($c['final_code']), 'basis' => $basis, 'by' => $c['by'] ?? null,
                'at' => $c['at'] ?? null, 'note' => $c['note'] ?? null];
    }

    /** The outcomes the results list can be filtered by, in display order. */
    public const OUTCOMES = [
        'correct'  => '✓ Correct',
        'partial'  => '≈ Partial',
        'completed' => '✔ Completed by a test',
        'wrong'    => '✗ Wrong',
        'review'   => '⚑ Label under review',
        'unscored' => 'Completed, no recorded diagnosis',
        'failed'   => 'Failed',
        'running'  => 'In progress',
    ];

    /** Where the run stands: its verdict when it has one, otherwise its state. */
    public function outcome(): string
    {
        if ($v = $this->verdict()) {
            return $v['result'];
        }
        return match (true) {
            $this->status === 'completed' => 'unscored',
            $this->isRunning() => 'running',
            default => (string) $this->status,
        };
    }

    /** The agent CLIs a run can be read by: Claude Code (V2 Diagnose) Codex (Diagnostic 3), or Gemini (Diagnostic v4). */
    public const ENGINES = ['claude', 'codex', 'gemini'];

    /** Whether Codex (Diagnostic 3) reads this run; every older run is Claude's. */
    public function isCodex(): bool
    {
        return ($this->engine ?? 'claude') === 'codex';
    }

    public function isGemini(): bool
    {
        return $this->engine === 'gemini';
    }

    public static function geminiReady(): bool
    {
        $file = config('v2_diagnose.gemini.status_path');
        $status = json_decode((string) @file_get_contents($file), true);
        $age = time() - (int) ($status['checkedAt'] ?? 0);
        return $age >= 0 && $age < 180 && ($status['gemini'] ?? false) === true;
    }

    public static function publicMessage(?string $message): ?string
    {
        if ($message === null) {
            return null;
        }
        return preg_replace('/\b(?:claude|anthropic|codex|openai|gemini|antigravity|gpt-\d|helium|hydrogen)[\w.-]*(?: (?:Code|CLI))?\b/i', 'HCMA-AI', $message);
    }

    /** Stable public IDs, independent of which options are enabled today. */
    public static function versionOptions(): array
    {
        $versions = [
            'gemini-helium-low' => 'V3.1',
            'gemini-helium-medium' => 'V3.2',
            'gemini-helium-high' => 'V3.3',
            'gemini-helium-xhigh' => 'V3.4',
            'gemini-4-hydrogen-low' => 'V3.5',
            'gemini-4-hydrogen-medium' => 'V3.6',
            'gemini-4-hydrogen-high' => 'V3.7',
            'gemini-4-hydrogen-xhigh' => 'V3.8',
        ];
        $options = [];
        $models = self::geminiModels();
        sort($models);
        foreach ($models as $i => $id) {
            $options[$versions[$id] ?? ('V3.' . (103 + $i))] = $id;
        }
        ksort($options, SORT_NATURAL);
        return $options;
    }

    public static function geminiModels(): array
    {
        if (!self::geminiReady()) {
            return [];
        }
        $status = json_decode((string) @file_get_contents(config('v2_diagnose.gemini.status_path')), true);
        return array_values(array_filter((array) ($status['geminiModels'] ?? []),
            fn ($id) => is_string($id) && preg_match('/^gemini-[a-z0-9.-]{1,80}$/D', $id)));
    }

    /** The model this run's engine uses when the run names none. */
    public function defaultModel(): string
    {
        if ($this->isGemini()) {
            return $this->options['gemini_model'] ?? self::geminiModels()[0] ?? 'default';
        }
        return (string) config('v2_diagnose.' . ($this->engine ?? 'claude') . '.model');
    }

    public function isRunning(): bool
    {
        return in_array($this->status, self::RUNNING, true);
    }

    /** Move to a stage and append it to the log, in one write. */
    public function stage(string $status, string $message): void
    {
        $events = $this->events ?? [];
        $events[] = ['at' => now()->toDateTimeString(), 'status' => $status, 'message' => $message];
        $this->update(['status' => $status, 'stage_message' => $message, 'events' => $events]);
    }

    /** The drawable result, or null before a run finishes. */
    public function finalResult(): ?array
    {
        $path = $this->run_dir ? $this->run_dir . '/final.json' : null;
        if (! $path || ! is_file($path)) {
            return null;
        }
        return json_decode((string) file_get_contents($path), true) ?: null;
    }

    /**
     * What the run page needs from the drawing: coverage, checks, warnings and
     * the written report, from view_meta.json (a few kilobytes). view.json also
     * holds the tumour mask, which on a large slide took ~100 MB to decode,
     * past the page's memory limit, only to print the coverage line. The
     * browser loads view.json itself. A run exported before view_meta.json
     * existed falls back to view.json.
     */
    public function viewData(): ?array
    {
        if (! $this->run_dir) {
            return null;
        }
        foreach (['view_meta.json', 'view.json'] as $name) {
            if (is_file($path = "{$this->run_dir}/{$name}")) {
                return json_decode((string) file_get_contents($path), true) ?: null;
            }
        }
        return null;
    }
}
