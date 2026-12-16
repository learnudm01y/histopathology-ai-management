<?php

namespace App\Services\DemoPortal;

use Illuminate\Support\Str;

/**
 * Model C's capability contract (config/model_c_contract.php): which organs
 * and stains the engine reads, what it can answer for each, and its
 * versions. The portal reads it from /capabilities; this site uses the same
 * lists to refuse anything else (DemoPortalController::store, RunV2Diagnosis).
 * docs/portal/MODEL_C_CONTRACT.md explains every field.
 */
class ModelCContract
{
    private static ?string $systemVersion = null;

    /** The contract as GET /capabilities serves it. */
    public function capabilities(): array
    {
        $modelVersion = $this->modelVersion();
        $organs = [];
        foreach ((array) config('model_c_contract.organs') as $key => $o) {
            $organs[] = [
                'routing_key'        => (string) $key,
                'catalog_codes'      => array_values((array) ($o['catalog_codes'] ?? [])),
                'display_name'       => (string) $o['display_name'],
                'supported'          => (bool) ($o['supported'] ?? false),
                'unsupported_reason' => ($o['supported'] ?? false) ? null : (string) ($o['unsupported_reason'] ?? 'Not supported.'),
                'stains'             => array_values((array) ($o['stains'] ?? [])),
                'outputs'            => array_values(array_map(fn (array $x) => [
                    'code'         => (string) $x['code'],
                    'display_name' => (string) $x['display_name'],
                    'category'     => (string) $x['category'],
                ], (array) ($o['outputs'] ?? []))),
                'model_version'      => $modelVersion,
            ];
        }

        return [
            'contract_version' => (string) config('model_c_contract.contract_version'),
            'generated_at'     => now('UTC')->toIso8601ZuluString(),
            'engine'           => [
                'code'           => $this->engineCode(),
                'display_name'   => (string) config('demo_portal.model_name'),
                'engine_version' => $this->engineVersion(),
                'system_version' => $this->systemVersion(),
            ],
            'organs'           => $organs,
            'open_questions'   => array_values((array) config('model_c_contract.open_questions')),
        ];
    }

    public function engineCode(): string
    {
        return (string) config('model_c_contract.engine.code', 'model_c');
    }

    /**
     * The organ an input names — its routing key, one of its catalog codes,
     * or its display/engine name; case, spaces, "-" and "_" are ignored —
     * with its routing key as 'key'. Null when no organ is named, supported
     * or not.
     */
    public function organ(?string $input): ?array
    {
        $want = self::norm($input);
        if ($want === '') {
            return null;
        }
        foreach ((array) config('model_c_contract.organs') as $key => $o) {
            $names = array_merge([(string) $key], (array) ($o['catalog_codes'] ?? []),
                [(string) ($o['display_name'] ?? ''), (string) ($o['engine_organ'] ?? '')]);
            if (in_array($want, array_map([self::class, 'norm'], $names), true)) {
                return ['key' => (string) $key] + $o;
            }
        }
        return null;
    }

    /** The organ when it is named and supported; else null. */
    public function supportedOrgan(?string $input): ?array
    {
        $o = $this->organ($input);
        return $o && ! empty($o['supported']) ? $o : null;
    }

    /**
     * The canonical stain for an input, when the organ reads it (by any of
     * its accepted spellings); null when the stain is not accepted.
     */
    public function stain(array $organ, string $input): ?string
    {
        $want = self::compact($input);
        foreach ((array) ($organ['stains'] ?? []) as $canonical) {
            $spellings = array_merge([$canonical], (array) (config('model_c_contract.stains')[$canonical] ?? []));
            if (in_array($want, array_map([self::class, 'compact'], $spellings), true)) {
                return $canonical;
            }
        }
        return null;
    }

    /** The category the organ's outputs give a code (malignant|benign|normal|other), or null when it is not one of them. */
    public function category(?array $organ, ?string $code): ?string
    {
        $code = strtoupper(trim((string) $code));
        foreach ((array) ($organ['outputs'] ?? []) as $x) {
            if (strtoupper((string) $x['code']) === $code) {
                return (string) $x['category'];
            }
        }
        return null;
    }

    /**
     * The portal result state of an engine answer, by the fixed mapping in
     * config/model_c_contract.php: the code's own entry in state_by_code,
     * else its category's state; a code outside the organ's outputs (or no
     * code) is inconclusive.
     */
    public function stateOf(?array $organ, ?string $code): string
    {
        $code = strtoupper(trim((string) $code));
        if ($code === '') {
            return 'inconclusive';
        }
        $category = $this->category($organ, $code);
        if ($category === null) {
            return 'inconclusive';
        }
        return (string) (config('model_c_contract.state_by_code')[$code]
            ?? config('model_c_contract.state_by_category')[$category] ?? 'inconclusive');
    }

    /**
     * The engine's version: the pipeline release plus a fingerprint of the
     * model id it runs on ("v2.0+m1a2b3c4"). The model id itself is the
     * provider's and never leaves this site.
     */
    public function engineVersion(?string $modelId = null): string
    {
        $model = $modelId ?: (string) config('v2_diagnose.claude.model');
        return (string) config('model_c_contract.engine.version', 'v2.0') . '+m' . substr(sha1($model), 0, 8);
    }

    /** The live prompt's version (V2DiagnoseRunner::promptVersion), or 'unknown'. */
    public function promptVersion(): string
    {
        try {
            return app(\App\Services\V2DiagnoseRunner::class)->promptVersion();
        } catch (\Throwable) {
            return 'unknown';
        }
    }

    /** What an organ's analysis runs as today: one engine and one prompt read every organ. */
    public function modelVersion(): string
    {
        return $this->engineVersion() . '/p' . $this->promptVersion();
    }

    /**
     * The deployed code's version: config model_c_contract.system_version,
     * else the git checkout's HEAD commit (12 hex), else 'unknown'. Read
     * from the files, without running git.
     */
    public function systemVersion(): string
    {
        $set = trim((string) config('model_c_contract.system_version'));
        if ($set !== '') {
            return $set;
        }
        return self::$systemVersion ??= self::gitHead(base_path()) ?? 'unknown';
    }

    /** HEAD's commit of the checkout at $root (12 hex), or null. Handles worktrees and packed refs. */
    public static function gitHead(string $root): ?string
    {
        $git = rtrim($root, '/\\') . '/.git';
        if (is_file($git) && preg_match('/^gitdir:\s*(.+)$/m', (string) @file_get_contents($git), $m)) {
            $git = trim($m[1]);
            if (! preg_match('#^([A-Za-z]:)?[/\\\\]#', $git)) {
                $git = rtrim($root, '/\\') . '/' . $git;
            }
        }
        if (! is_dir($git)) {
            return null;
        }
        $head = trim((string) @file_get_contents("{$git}/HEAD"));
        if (preg_match('/^[0-9a-f]{40}$/', $head)) {
            return substr($head, 0, 12);
        }
        if (! preg_match('#^ref:\s*(refs/\S+)$#', $head, $m)) {
            return null;
        }
        $ref = $m[1];
        $common = $git;
        if (is_file("{$git}/commondir")) {
            $c = trim((string) @file_get_contents("{$git}/commondir"));
            $common = preg_match('#^([A-Za-z]:)?[/\\\\]#', $c) ? $c : "{$git}/{$c}";
        }
        foreach ([$git, $common] as $dir) {
            $sha = trim((string) @file_get_contents("{$dir}/{$ref}"));
            if (preg_match('/^[0-9a-f]{40}$/', $sha)) {
                return substr($sha, 0, 12);
            }
        }
        foreach (@file("{$common}/packed-refs", FILE_IGNORE_NEW_LINES) ?: [] as $line) {
            if (preg_match('/^([0-9a-f]{40}) (\S+)$/', $line, $p) && $p[2] === $ref) {
                return substr($p[1], 0, 12);
            }
        }
        return null;
    }

    /** For tests: forget the git version read earlier. */
    public static function flushCache(): void
    {
        self::$systemVersion = null;
    }

    /** An organ name for matching: lower case, "-"/"_" as spaces, single spaces. */
    private static function norm(?string $s): string
    {
        return Str::of((string) $s)->replace(['-', '_'], ' ')->squish()->lower()->toString();
    }

    /** A stain name for matching: lower case, no spaces. */
    private static function compact(?string $s): string
    {
        return preg_replace('/\s+/u', '', mb_strtolower(trim((string) $s)));
    }
}
