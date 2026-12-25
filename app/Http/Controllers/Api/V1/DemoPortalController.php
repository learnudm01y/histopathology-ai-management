<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Services\DemoPortal\DemoAnalyses;
use App\Services\DemoPortal\ModelCContract;
use App\Services\DemoPortal\PortalOutcome;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Symfony\Component\HttpFoundation\Response;

/**
 * The demo portal's API (/api/v1/demo, verify.demo_portal).
 *
 * Responses are { "data": … } or { "error": { "code", "message" } }. Error
 * messages are fixed text: nothing from a run's own log reaches the portal.
 * /capabilities is the exception: the contract itself, unwrapped, in the
 * shape docs/portal/MODEL_C_CONTRACT.md fixes.
 */
class DemoPortalController extends Controller
{
    public function __construct(private readonly DemoAnalyses $analyses,
                                private readonly ModelCContract $contract) {}

    /** Model C's capability contract (config/model_c_contract.php, docs/portal/MODEL_C_CONTRACT.md). */
    public function capabilities(): JsonResponse
    {
        return response()->json($this->contract->capabilities())
            ->header('Cache-Control', 'private, max-age=300');
    }

    public function health(): JsonResponse
    {
        return response()->json(['data' => [
            'status' => 'ok',
            'model'  => (string) config('demo_portal.model_name'),
            'queue'  => $this->analyses->queue(),
            'time'   => now()->toIso8601String(),
        ]]);
    }

    public function store(Request $request): JsonResponse
    {
        $v = Validator::make($request->all(), [
            'reference'  => ['required', 'string', 'regex:/^[A-Za-z0-9_-]{1,64}$/'],
            'model'      => ['sometimes', 'required', 'string', 'max:87', 'prohibited_unless:engine,gemini'],
            'engine'     => ['sometimes', 'required', 'string', 'in:hcma-v1,claude,codex,gemini'],
            'slide_path' => ['required', 'string', 'max:1000'],
            'organ'      => ['required', 'string', 'max:64', 'regex:/^[A-Za-z0-9 _-]+$/'],
            'stain'      => ['nullable', 'string', 'max:40', 'regex:/^[A-Za-z0-9 &-]+$/'],
        ]);
        if ($v->fails()) {
            return $this->error('VALIDATION_FAILED', 'The request is not valid.', 422, $v->errors()->toArray());
        }
        $in = $v->validated();

        // A sample is never analysed without its stain (owner's decision, 2026-12-16):
        // a request without one is refused before anything is looked up or created.
        if (trim((string) ($in['stain'] ?? '')) === '') {
            return $this->error('STAIN_REQUIRED', PortalOutcome::error('STAIN_REQUIRED')['message'], 422);
        }
        $model = $in['model'] ?? null;
        // The portal names its first engine HCMA-V1 (owner decision, 25 Dec 2026);
        // the former name is still accepted from a portal not yet updated.
        $engine = ['hcma-v1' => 'claude'][$in['engine'] ?? 'hcma-v1'] ?? $in['engine'];
        if ($run = $this->analyses->find($in['reference'])) {
            if (($run->engine ?? 'claude') !== $engine || ($model !== null && ($run->options['gemini_model'] ?? null) !== $model)) {
                return $this->error('ENGINE_CONFLICT', 'This reference belongs to another engine or model.', 409);
            }
            return response()->json(['data' => $this->analyses->status($run)], 200);
        }
        $preferred = $engine === 'gemini' ? \App\Models\V2Diagnosis::preferredGeminiModel() : null;
        if ($engine === 'gemini' && $preferred === null) {
            return $this->error('ENGINE_UNAVAILABLE', 'The requested engine is unavailable.', 503);
        }
        if ($model !== null && $model !== $preferred) {
            return $this->error('MODEL_UNAVAILABLE', 'The selected model is unavailable.', 422);
        }
        $model = $preferred;
        // Only what the contract lists goes to the engine; the text sent never does.
        [$organ, $stain, $refused] = $this->analyses->admit($in['organ'], $in['stain']);
        if ($refused) {
            return $this->error($refused, PortalOutcome::error($refused)['message'], 422);
        }
        $slide = $this->analyses->slide($in['slide_path']);
        if (! $slide) {
            return $this->error('SLIDE_NOT_READABLE', 'The slide cannot be read from the hand-over folder.', 422);
        }
        if ($this->analyses->atCapacity()) {
            return $this->error('CAPACITY_REACHED', 'The analysis queue is full. Try again later.', 429);
        }

        [$run, $created] = $this->analyses->submit($in['reference'], $slide, $organ, $stain, $engine, $model);
        if (($run->engine ?? 'claude') !== $engine || ($model !== null && ($run->options['gemini_model'] ?? null) !== $model)) {
            return $this->error('ENGINE_CONFLICT', 'This reference belongs to another engine or model.', 409);
        }
        return response()->json(['data' => $this->analyses->status($run)], $created ? 202 : 200);
    }

    public function show(string $reference): JsonResponse
    {
        $run = $this->analyses->find($reference);
        return $run ? response()->json(['data' => $this->analyses->status($run)]) : $this->notFound();
    }

    public function result(string $reference): JsonResponse
    {
        $run = $this->analyses->find($reference);
        if (! $run) {
            return $this->notFound();
        }
        // A failed run has a result too: not analysed, with the reason.
        if (! in_array($run->status, ['completed', 'failed'], true)) {
            return $this->error('RESULT_NOT_READY', 'The analysis has not completed.', 409);
        }
        try {
            return response()->json(['data' => $this->analyses->result($run)]);
        } catch (\Throwable $e) {
            Log::error("[DemoPortal] result of run #{$run->id}: {$e->getMessage()}");
            return $this->error('RESULT_NOT_READY', 'The result is being prepared. Try again shortly.', 409);
        }
    }

    public function file(string $reference, string $name): Response
    {
        $run = $this->analyses->find($reference);
        if (! $run) {
            return $this->notFound();
        }
        try {
            $path = $this->analyses->file($run, $name);
        } catch (\Throwable $e) {
            Log::error("[DemoPortal] file {$name} of run #{$run->id}: {$e->getMessage()}");
            return $this->error('RESULT_NOT_READY', 'The result is being prepared. Try again shortly.', 409);
        }
        if (! $path) {
            return $this->notFound();
        }
        return response()->file($path, [
            'Content-Type'  => str_ends_with($name, '.png') ? 'image/png' : 'image/jpeg',
            'Cache-Control' => 'private, max-age=86400',
        ]);
    }

    private function notFound(): JsonResponse
    {
        return $this->error('NOT_FOUND', 'No such analysis.', 404);
    }

    private function error(string $code, string $message, int $status, array $fields = []): JsonResponse
    {
        return response()->json(['error' => array_filter([
            'code' => $code, 'message' => $message, 'fields' => $fields ?: null,
        ])], $status);
    }
}
