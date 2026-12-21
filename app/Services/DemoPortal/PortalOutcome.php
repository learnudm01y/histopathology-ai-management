<?php

namespace App\Services\DemoPortal;

use App\Models\V2Diagnosis;
use App\Services\V2DiagnoseRunner;
use Illuminate\Support\Carbon;

/**
 * What a portal run amounts to, in the contract's terms
 * (docs/portal/MODEL_C_CONTRACT.md, "Result fields"): its result state, why
 * it was not analysed, the error, its single confidence, its timings and
 * the engine that read it. Everything here is worked out on this site, once,
 * from the run's own record; the portal stores it and never recomputes it.
 *
 * Nothing from a run's own log leaves this class: errors are classified
 * into fixed codes with fixed messages.
 */
class PortalOutcome
{
    public const STATES = ['suspicious', 'inconclusive', 'no_findings_in_scope', 'not_analyzed'];

    public const REASONS = ['unsupported_organ', 'unsupported_stain', 'poor_quality', 'service_unavailable', 'analysis_failed'];

    /** Error code => [not_analyzed_reason, fixed message]. */
    public const ERRORS = [
        'UNSUPPORTED_ORGAN'   => ['unsupported_organ', 'Model C does not analyse this organ.'],
        'UNSUPPORTED_STAIN'   => ['unsupported_stain', 'Model C does not analyse this stain for this organ.'],
        'STAIN_REQUIRED'      => ['unsupported_stain', 'A slide is analysed only with its stain. Send the stain with the request.'],
        'POOR_QUALITY'        => ['poor_quality', 'The slide holds too little readable tissue to be analysed.'],
        'SLIDE_NOT_READABLE'  => ['poor_quality', 'The slide could not be read.'],
        'SERVICE_UNAVAILABLE' => ['service_unavailable', 'The analysis service was not available. Submit the slide again later.'],
        'ANALYSIS_FAILED'     => ['analysis_failed', 'The analysis could not be completed.'],
    ];

    /** The prefix RunV2Diagnosis gives a portal run it refuses for its organ or stain, or for having no stain. */
    public const REFUSED_ORGAN = 'Refused: unsupported organ';
    public const REFUSED_STAIN = 'Refused: unsupported stain';
    public const REFUSED_NO_STAIN = 'Refused: no stain';

    public function __construct(private readonly ModelCContract $contract) {}

    /**
     * The failed run's error code, from its internal error text (which
     * itself never leaves this site).
     */
    public function errorCode(V2Diagnosis $run): string
    {
        $e = (string) $run->error;
        return match (true) {
            str_starts_with($e, self::REFUSED_ORGAN) => 'UNSUPPORTED_ORGAN',
            str_starts_with($e, self::REFUSED_STAIN) => 'UNSUPPORTED_STAIN',
            str_starts_with($e, self::REFUSED_NO_STAIN) => 'STAIN_REQUIRED',
            (bool) preg_match('/not readable|never became readable/i', $e) => 'SLIDE_NOT_READABLE',
            (bool) preg_match('/produced no tissue tiles/i', $e) => 'POOR_QUALITY',
            (bool) preg_match('/engine returned no result|hit your (session|usage|weekly|daily) limit|usage limit reached'
                . '|subscription access|Not enough disk space|being prepared by another job for too long/i', $e) => 'SERVICE_UNAVAILABLE',
            default => 'ANALYSIS_FAILED',
        };
    }

    /** {code, message} for an error code. */
    public static function error(string $code): array
    {
        return ['code' => $code, 'message' => self::ERRORS[$code][1] ?? self::ERRORS['ANALYSIS_FAILED'][1]];
    }

    /**
     * result_state, not_analyzed_reason and error of a finished run; all
     * null while it is still running. $code: the answer as the result shows
     * it (defaults to the run's own).
     *
     * @return array{result_state: ?string, not_analyzed_reason: ?string, error: ?array}
     */
    public function state(V2Diagnosis $run, ?string $code = null): array
    {
        if ($run->status === 'completed') {
            $code ??= $run->diagnosis_code;
            if (trim((string) $code) === '') {
                // A completed run always has a validated code; without one there is no answer.
                return ['result_state' => 'not_analyzed', 'not_analyzed_reason' => 'analysis_failed',
                        'error' => self::error('ANALYSIS_FAILED')];
            }
            return ['result_state' => $this->contract->stateOf($this->contract->organ($run->organ), $code),
                    'not_analyzed_reason' => null, 'error' => null];
        }
        if ($run->isRunning()) {
            return ['result_state' => null, 'not_analyzed_reason' => null, 'error' => null];
        }
        $code = $this->errorCode($run);
        return ['result_state' => 'not_analyzed', 'not_analyzed_reason' => self::ERRORS[$code][0],
                'error' => self::error($code)];
    }

    /**
     * The one confidence of a completed answer, or null.
     *
     * value: the engine's own confidence in its diagnosis code (the
     * `confidence` it writes under the prompt's calibration rules), 0-1. For
     * a breast carcinoma whose type the independent second reading did not
     * confirm (type_check disputed, undetermined or low confidence), the
     * lower of that and the share of second readers who gave the same type.
     * band: high >= 0.80, moderate >= 0.65, else low (config).
     */
    public function confidence(V2Diagnosis $run, ?float $engine): ?array
    {
        if ($run->status !== 'completed' || $engine === null) {
            return null;
        }
        $value = max(0.0, min(1.0, $engine));
        $source = 'model_c.diagnosis_confidence';
        $tc = $run->type_check;
        if (is_array($tc) && in_array(V2DiagnoseRunner::typeOutcome($tc), ['disputed', 'undetermined', 'low_confidence'], true)) {
            $agreement = isset($tc['votes']) || V2DiagnoseRunner::typeOutcome($tc) === 'low_confidence'
                ? (float) ($tc['confidence'] ?? 0) : 0.0;
            if ($agreement < $value) {
                [$value, $source] = [$agreement, 'model_c.type_check_agreement'];
            }
        }
        $value = round($value, 3);
        $bands = (array) config('model_c_contract.confidence_bands');
        $band = match (true) {
            $value >= (float) ($bands['high'] ?? 0.80) => 'high',
            $value >= (float) ($bands['moderate'] ?? 0.65) => 'moderate',
            default => 'low',
        };
        return [
            'value'   => $value,
            'scale'   => '0-1',
            'band'    => $band,
            'source'  => $source,
            'meaning' => $source === 'model_c.type_check_agreement'
                ? 'Share of independent second readings that gave the same tumour type; lower than the engine\'s own '
                  . 'confidence, so it is the one reported. Not a probability of disease.'
                : 'The engine\'s own estimate, from 0 to 1, that its diagnosis code is right, calibrated by fixed rules '
                  . '(no carcinoma code below 0.65). Not a probability of disease and not a validated clinical measure.',
        ];
    }

    /**
     * When the request was received, when processing started and finished,
     * and when the result could be fetched (ISO-8601 UTC, null until then).
     * Runs from before these were recorded fall back to created_at,
     * started_at, finished_at and the time the portal's copy was made.
     */
    public function timings(V2Diagnosis $run, ?string $exportFile = null): array
    {
        $iso = fn ($t) => $t ? Carbon::parse($t)->utc()->toIso8601ZuluString() : null;
        $terminal = in_array($run->status, ['completed', 'failed'], true);
        $available = $run->result_available_at;
        if (! $available && $terminal) {
            $available = $exportFile && is_file($exportFile)
                ? Carbon::createFromTimestampUTC((int) filemtime($exportFile)) : $run->finished_at;
        }
        return [
            'received_at'            => $iso($run->received_at ?? $run->created_at),
            'processing_started_at'  => $iso($run->processing_started_at ?? $run->started_at),
            'processing_finished_at' => $terminal ? $iso($run->processing_finished_at ?? $run->finished_at) : null,
            'result_available_at'    => $iso($available),
        ];
    }

    /** Follow-up code => the sentence sent with it (contract section 4.6). */
    public const FOLLOW_UP = [
        'MYOEPITHELIAL_STAIN' => 'A myoepithelial stain (p63 or SMMHC) with CK5/6 is needed before this papillary lesion '
            . 'is called benign, to rule out papillary carcinoma and carcinoma within a papilloma.',
    ];

    /**
     * The tests a completed answer says are needed before it is relied on,
     * each {code, message}; empty when there are none. Worked out from the
     * run's own record: a papillary answer carries the stain note by a fixed
     * rule (V2DiagnoseRunner::stainNote), from the day the rule was given.
     *
     * @return list<array{code: string, message: string}>
     */
    public function followUp(V2Diagnosis $run): array
    {
        if ($run->status !== 'completed' || empty($run->stain_note)) {
            return [];
        }
        return [['code' => 'MYOEPITHELIAL_STAIN', 'message' => self::FOLLOW_UP['MYOEPITHELIAL_STAIN']]];
    }

    /**
     * The engine that read the run, as recorded when its analysis started;
     * the current one for a run from before that was recorded.
     */
    public function engine(V2Diagnosis $run, ?string $runDir = null): array
    {
        $prompt = $run->prompt_version
            ?: ($runDir && is_file("{$runDir}/prompt_version") ? trim((string) file_get_contents("{$runDir}/prompt_version")) : null);
        return [
            'code'           => $run->isGemini() ? 'hcma_ai_v3' : $this->contract->engineCode(),
            'engine_version' => $run->engine_version ?: $this->contract->engineVersion($run->claude_model),
            'system_version' => $run->system_version ?: $this->contract->systemVersion(),
            'prompt_version' => $prompt ?: 'unknown',
        ];
    }
}
