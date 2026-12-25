<?php

namespace App\Services;

use App\Models\V2Diagnosis;
use App\Models\Sample;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Symfony\Component\Process\Process;

/**
 * The stages of one V2 Diagnose run, in order.
 *
 *   prepare   scripts/v2_tools.py tile + prepare, once per slide, into the
 *             prepared-slide cache (PREPARED/<sample>)      → tiles, view images, sheets, density
 *   use       the cache linked into the run folder, the slide beside it    → RUN/…, SLIDES/<run>.svs
 *   analyse   claude -p (headless), the prompt on stdin     → RUN/result.json
 *   finalize  scripts/v2_tools.py finalize                  → RUN/final.json (level-0 coordinates)
 *
 * A slide is prepared once, by whichever comes first: a run, or
 * PrepareV2Slide when the slide is uploaded or warmed up in advance
 * (php artisan v2:prepare). Every later run on it — a re-run, an evaluation
 * repeat — starts at the analysis.
 *
 * Claude only ever writes view-pixel coordinates; the conversion to slide
 * pixels is Python's, so the numbers drawn on the slide never depend on a
 * language model doing arithmetic. A result that fails validation goes back
 * to the same Claude session with the errors, a bounded number of times.
 */
class V2DiagnoseRunner
{
    public function runDir(V2Diagnosis $run): string
    {
        return rtrim((string) config('v2_diagnose.runs_dir'), '/\\') . '/' . $run->id;
    }

    /**
     * Run a finished run again under its own id: same slide, same case
     * details, a fresh analysis. The previous attempt's folder is kept beside
     * it as <id>.attemptN (the evidence of what it answered and which tools it
     * called), its outcome is written into the stage log, and every result
     * field is cleared, so the page and the evaluation see only the new answer.
     */
    public function rerunInPlace(V2Diagnosis $run): void
    {
        if ($run->isRunning()) {
            throw new \RuntimeException("Run #{$run->id} is still {$run->status}.");
        }
        if ($run->isGemini()) {
            $model = V2Diagnosis::preferredGeminiModel() ?? throw new \RuntimeException('HCMA-AI V3 is unavailable.');
            $run->options = array_replace($run->options ?? [], ['gemini_model' => $model]);
        }
        $dir = $this->runDir($run);
        $kept = null;
        if (is_dir($dir)) {
            for ($n = 1; is_dir("{$dir}.attempt{$n}"); $n++);
            if (! @rename($dir, "{$dir}.attempt{$n}")) {
                throw new \RuntimeException("Could not set the previous attempt of run #{$run->id} aside.");
            }
            $kept = basename($dir) . ".attempt{$n}";
        }
        $previous = $run->status === 'completed'
            ? trim(($run->diagnosis_code ?? '?') . ' ' . ($run->confidence ?? ''))
            : 'failed — ' . mb_substr((string) $run->error, 0, 200);

        $run->update(array_fill_keys(['stage_message', 'slide_width', 'slide_height', 'base_mpp', 'patch_size',
            'target_mpp', 'scale_l0', 'patches', 'run_dir', 'claude_model', 'claude_session_id', 'prompt',
            'raw_output', 'cost_usd', 'duration_ms', 'num_turns', 'usage', 'summary', 'diagnosis_code',
            'diagnosis', 'confidence', 'regions_count', 'warnings', 'type_check', 'error', 'started_at', 'finished_at',
            'processing_started_at', 'processing_finished_at', 'result_available_at',
            'engine_version', 'system_version', 'prompt_version'], null)
            + ['sam_refined' => false]);
        $run->stage('queued', "Re-run in place. Previous attempt: {$previous}"
            . ($kept ? "; its folder is kept as {$kept}." : '.'));
        \App\Jobs\RunV2Diagnosis::dispatch($run->id);
    }

    /** Where the slide can be read from right now, or null. */
    public function resolveWsi(V2Diagnosis $run): ?string
    {
        if ($run->wsi_path && is_file($run->wsi_path)) {
            return $run->wsi_path;
        }
        return $this->resolveSampleWsi($run->sample);
    }

    /** Where an archive slide can be read from right now (the Drive mount), or null. */
    public function resolveSampleWsi(?Sample $sample): ?string
    {
        if ($sample && $sample->wsi_remote_path) {
            $mount = rtrim((string) config('services.gdrive_mount', '/mnt/gdrive'), '/');
            $path = $mount . '/' . ltrim((string) $sample->wsi_remote_path, '/');
            if (is_file($path)) {
                return $path;
            }
        }
        return null;
    }

    /** Format of a prepared slide: 2 stores tiles at the view scale and reads full resolution from the slide. */
    public const PREPARED_FORMAT = 2;

    /** The cache key of a run's slide: its archive sample, or the run itself when it has none. */
    public function preparedKey(V2Diagnosis $run): string
    {
        return $run->sample_id ? (string) $run->sample_id : "run-{$run->id}";
    }

    public function preparedDir(string $key): string
    {
        return rtrim((string) config('v2_diagnose.prepared.dir'), '/\\') . '/' . $key;
    }

    /** Held while a slide is being prepared or linked into a run, so it is never prepared twice at once. */
    public function preparedLock(string $key): \Illuminate\Contracts\Cache\Lock
    {
        return Cache::lock("v2:prepare:{$key}", 7200);
    }

    /** The prepared copy of a slide when it is complete and made with today's tiling settings, else null. */
    public function prepared(string $key): ?string
    {
        $dir = $this->preparedDir($key);
        $meta = $this->readJson("{$dir}/meta.json");
        $t = config('v2_diagnose.tiling');
        $ok = (int) ($meta['format'] ?? 0) === self::PREPARED_FORMAT
            && (int) ($meta['patch_size'] ?? 0) === (int) $t['patch_size']
            && abs((float) ($meta['target_mpp'] ?? 0) - (float) $t['target_mpp']) < 1e-9
            && (int) ($meta['stored_px'] ?? 0) === (int) $t['stored_px']
            && is_file("{$dir}/manifest.json") && is_file("{$dir}/" . ($meta['slide'] ?? '-'));
        return $ok ? $dir : null;
    }

    /**
     * Prepare a slide once, into the cache: copy it off Drive, tile it at the
     * view scale, build the view images, contact sheets and density. Returns
     * the cache folder. With a run, its page shows the progress.
     *
     * The build goes to a temporary folder renamed into place at the end, so
     * a half-built slide is never taken for a prepared one.
     */
    public function buildPrepared(string $key, string $wsi, ?V2Diagnosis $run = null): string
    {
        $t = config('v2_diagnose.tiling');
        $final = $this->preparedDir($key);
        $build = $final . '.build-' . getmypid() . '-' . bin2hex(random_bytes(3));
        File::ensureDirectoryExists($build);
        $env = $run ? ['V2_PROGRESS' => $this->runDir($run) . '/progress_py.json'] : [];
        if ($run) {
            File::ensureDirectoryExists($this->runDir($run));
        }
        // Room first: the slide is copied here, and a slide read through the
        // Drive mount also lands in the mount's own cache on the same disk (two
        // 3-4 GB slides took 15 GB in four minutes, 2026-11-25). Copied straight
        // from Drive with rclone, it is on the disk once.
        $mount = rtrim((string) config('services.gdrive_mount', '/mnt/gdrive'), '/');
        $viaMount = str_starts_with($wsi, $mount . '/') && ! $this->rcloneFetch();
        $reserve = (int) ((float) (@filesize($wsi) ?: 0) * ($viaMount ? 2.2 : 1.3));
        $this->evictPrepared($reserve);
        $free = (float) @disk_free_space(dirname($final));
        if ($free > 0 && $free - $reserve < 3 * 1024 ** 3) {
            File::deleteDirectory($build);
            throw new \RuntimeException(sprintf('Not enough disk space to prepare this slide: it needs about %.1f GiB including the safety reserve '
                . 'and %.1f GiB are free.', 3 + $reserve / 1024 ** 3, $free / 1024 ** 3));
        }
        $seconds = [];
        try {
            // Tiling reads thousands of scattered regions, and on the Drive mount
            // each one is a network round trip (18 tiles in 30 minutes, measured),
            // so the slide is copied in first. It stays beside the tiles: zoom and
            // survey read their full-resolution crops from it during the analysis.
            $slide = 'slide.' . strtolower(pathinfo($wsi, PATHINFO_EXTENSION) ?: 'svs');
            $t0 = microtime(true);
            PortalStep::measure($run, 'fetch', fn () => $this->placeSlide($wsi, "{$build}/{$slide}", $run));
            $seconds['fetch'] = round(microtime(true) - $t0, 1);

            // The whole slide, every tile that holds tissue — not patch_extract.py,
            // which samples for training: a 100-tile random cap and a half-tissue
            // rule left 70% of the tissue unread on the first production runs.
            // Tiles are stored at the view scale, read from the pyramid level
            // nearest it: on a 40x slide 11x faster than cutting them at full
            // resolution (2026-11-25), which only zoom and survey need.
            if ($run) {
                $this->mark($run, 'tiling', 'Finding the tissue on the slide');
            }
            // Cutting is the one step that needs most of the server: it waits
            // for a free slot, outside the measured step so that "tiling"
            // stays the cutting time alone.
            $slot = $this->heavySlot($run);
            try {
                $t0 = microtime(true);
                $result = PortalStep::measure($run, 'tiling', fn () => $this->python([
                    base_path('scripts/v2_tools.py'), 'tile', $build, "{$build}/{$slide}",
                    '--patch', (string) $t['patch_size'],
                    '--mpp', (string) $t['target_mpp'],
                    '--workers', (string) max(1, $t['workers']),
                    '--stored-px', (string) $t['stored_px'],
                ], 6 * 3600, false, $env));
                $seconds['tile'] = round(microtime(true) - $t0, 1);
            } finally {
                $this->releaseHeavySlot($slot);
            }
            if (empty($result['patches_extracted'])) {
                throw new \RuntimeException('Tiling produced no tissue tiles.');
            }
            file_put_contents("{$build}/tiling.json", json_encode($result, JSON_PRETTY_PRINT));

            if ($run) {
                $cov = isset($result['coverage']) ? ', covering ' . round($result['coverage'] * 100, 1) . '% of the tissue' : '';
                $run->stage('preparing', "{$result['patches_extracted']} tiles cut{$cov}. Building view images, "
                    . 'contact sheets and the density measurement.');
                $this->mark($run, 'preparing', 'Building the view images the AI model will read');
            }
            $t0 = microtime(true);
            PortalStep::measure($run, 'prepare', fn () => $this->python([base_path('scripts/v2_tools.py'), 'prepare', $build], 3600, false, $env));
            $seconds['prepare'] = round(microtime(true) - $t0, 1);

            $bytes = 0;
            foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($build, \FilesystemIterator::SKIP_DOTS)) as $f) {
                $bytes += $f->getSize();
            }
            file_put_contents("{$build}/meta.json", json_encode([
                'format' => self::PREPARED_FORMAT, 'key' => $key, 'slide' => $slide,
                'patch_size' => (int) $t['patch_size'], 'target_mpp' => (float) $t['target_mpp'],
                'stored_px' => (int) $t['stored_px'], 'tiles' => (int) $result['patches_extracted'],
                'wsi_bytes' => @filesize($wsi) ?: null, 'bytes' => $bytes, 'seconds' => $seconds,
                'built_at' => time(), 'used_at' => time(),
            ], JSON_PRETTY_PRINT));

            File::deleteDirectory($final);          // an outdated format, if any
            if (! @rename($build, $final)) {
                throw new \RuntimeException('Could not put the prepared slide in place.');
            }
        } finally {
            if (is_dir($build)) {
                File::deleteDirectory($build);
            }
        }
        return $final;
    }

    /**
     * Take one of the config('v2_diagnose.heavy.slots') slots for cutting a
     * slide, waiting for one to come free. A slot is an exclusive lock on its
     * own file, so a worker that dies frees it at once; a cache lock would
     * hold the others back until it expired. Returns the open lock file.
     *
     * @return resource
     */
    public function heavySlot(?V2Diagnosis $run = null)
    {
        $cfg = config('v2_diagnose.heavy');
        $slots = max(1, (int) ($cfg['slots'] ?? 1));
        $dir = rtrim((string) $cfg['dir'], '/\\');
        File::ensureDirectoryExists($dir);
        $deadline = microtime(true) + max(0, (int) ($cfg['wait'] ?? 3600));
        $told = false;
        while (true) {
            for ($i = 0; $i < $slots; $i++) {
                $fh = fopen("{$dir}/slot-{$i}.lock", 'c');
                if ($fh === false) {
                    throw new \RuntimeException("Could not open the tiling slot file in {$dir}.");
                }
                if (flock($fh, LOCK_EX | LOCK_NB)) {
                    if ($run && $told) {
                        $this->mark($run, 'tiling', 'Finding the tissue on the slide');
                    }
                    return $fh;
                }
                fclose($fh);
            }
            if (microtime(true) >= $deadline) {
                throw new \RuntimeException('The slide waited too long for its turn to be cut into tiles; '
                    . 'the server was busy with other slides.');
            }
            if ($run && ! $told) {
                $this->mark($run, 'tiling', 'Waiting for another slide to finish being cut');
                $told = true;
            }
            usleep((int) (config('v2_diagnose.heavy.poll_ms', 2000) * 1000));
        }
    }

    /** @param resource $slot from heavySlot() */
    public function releaseHeavySlot($slot): void
    {
        if (is_resource($slot)) {
            flock($slot, LOCK_UN);
            fclose($slot);
        }
    }

    /**
     * Link a prepared slide into a run: the tiles, view images and sheets are
     * hard links (nothing in a run writes to them), the small files and the
     * masks are copied, and the slide is linked beside the run — outside its
     * folder, where the model's file tools cannot reach it.
     */
    public function usePrepared(V2Diagnosis $run, string $cache, ?string $wsi = null): void
    {
        $dir = $this->runDir($run);
        File::ensureDirectoryExists($dir);
        foreach (['patches' => true, 'view' => true, 'sheets' => true, 'masks' => false] as $sub => $link) {
            File::deleteDirectory("{$dir}/{$sub}");
            if (! is_dir("{$cache}/{$sub}")) {
                continue;
            }
            File::ensureDirectoryExists("{$dir}/{$sub}");
            foreach (scandir("{$cache}/{$sub}") ?: [] as $f) {
                if ($f !== '.' && $f !== '..') {
                    $this->linkOrCopy("{$cache}/{$sub}/{$f}", "{$dir}/{$sub}/{$f}", $link);
                }
            }
        }
        foreach (['tiling.json', 'density.json', 'manifest.json', 'overview.jpg', 'thumb.jpg', 'coverage.jpg'] as $f) {
            if (is_file("{$cache}/{$f}")) {
                copy("{$cache}/{$f}", "{$dir}/{$f}");
            }
        }
        $meta = $this->readJson("{$cache}/meta.json");
        $this->dropSlide($run);
        $slide = $this->slidePath($run, pathinfo((string) ($meta['slide'] ?? 'slide.svs'), PATHINFO_EXTENSION));
        File::ensureDirectoryExists(dirname($slide));
        $this->linkOrCopy("{$cache}/{$meta['slide']}", $slide, true);

        $tiling = $this->readJson("{$dir}/tiling.json");
        $tiling['slide_file'] = $slide;
        $tiling['thumb_file'] = "{$dir}/thumb.jpg";
        file_put_contents("{$dir}/tiling.json", json_encode($tiling, JSON_PRETTY_PRINT));
        $meta['used_at'] = time();
        @file_put_contents("{$cache}/meta.json", json_encode($meta, JSON_PRETTY_PRINT));
        // When the slide was prepared and what each part took: a run on a slide
        // prepared in advance shows those times on its fetch, tile and prepare
        // steps, after the cache entry itself is gone.
        @file_put_contents("{$dir}/prepared.json", json_encode(
            ['built_at' => $meta['built_at'] ?? null, 'seconds' => $meta['seconds'] ?? null]));

        $this->installTools($run);
        $this->installSkills($run);
        $run->update([
            'run_dir'      => $dir,
            'wsi_path'     => $wsi ?? $run->wsi_path,
            'slide_width'  => $tiling['slide_width'] ?? null,
            'slide_height' => $tiling['slide_height'] ?? null,
            'base_mpp'     => $tiling['base_mpp'] ?? null,
            'patch_size'   => $tiling['patch_size'] ?? null,
            'target_mpp'   => $tiling['target_mpp'] ?? null,
            'scale_l0'     => $tiling['scale_l0_px_per_out_px'] ?? null,
            'patches'      => $tiling['patches_extracted'] ?? null,
        ]);
    }

    /**
     * Claude runs the helpers from inside the run directory, so they are
     * copied there: the prompt names one fixed relative path, and the run
     * keeps the exact version of the tool it was analysed with. The model
     * runs this file and finalize runs it after the model: it is made
     * read-only and its hash kept, so a changed copy is caught before
     * anything executes it again (see integrityViolations()).
     */
    public function installTools(V2Diagnosis $run): void
    {
        $dir = $this->runDir($run);
        File::ensureDirectoryExists("{$dir}/tools");
        $tools = "{$dir}/tools/v2_tools.py";
        if (is_file($tools)) {
            @chmod($tools, 0644);
            @unlink($tools);
        }
        copy(base_path('scripts/v2_tools.py'), $tools);
        @chmod($tools, 0444);
        file_put_contents("{$dir}/tools.sha256", hash_file('sha256', $tools));
    }

    // ── Codex skills (Diagnostic 3) ─────────────────────────────────────

    /**
     * The Codex skills a run is read with, Diagnostic 3 only: the run's own
     * list when it was queued with one (options.skills; an empty list means
     * none), else the configured list (V3_CODEX_SKILLS). A skill is kept only
     * for the organs it is written for (config v2_diagnose.codex_skills); a
     * name that is not there fails the run instead of reading it without.
     *
     * @return list<string>
     */
    public function skillsFor(V2Diagnosis $run): array
    {
        if (! $run->isCodex()) {
            return [];
        }
        $known = (array) config('v2_diagnose.codex_skills', []);
        $out = [];
        foreach ((array) ($run->options['skills'] ?? config('v2_diagnose.codex.skills', [])) as $name) {
            $name = (string) $name;
            if (! isset($known[$name]) || ! preg_match('/^[a-z0-9][a-z0-9-]*$/', $name)
                || ! is_file($this->skillSource($name) . '/SKILL.md')) {
                throw new \RuntimeException("Unknown skill: {$name}");
            }
            $organs = array_map('strtolower', (array) ($known[$name]['organs'] ?? []));
            if (in_array(strtolower((string) $run->organ), $organs, true)) {
                $out[] = $name;
            }
        }
        return array_values(array_unique($out));
    }

    /** Where a skill is kept in the application: resources/codex-skills/<name>. */
    public function skillSource(string $name): string
    {
        return resource_path("codex-skills/{$name}");
    }

    /** sha256 over every file of a skill folder, names and contents, so any change shows. */
    public static function skillHash(string $root): string
    {
        $files = [];
        foreach (File::allFiles($root, true) as $f) {
            $files[str_replace('\\', '/', $f->getRelativePathname())] = hash_file('sha256', $f->getPathname());
        }
        ksort($files);
        return hash('sha256', (string) json_encode($files));
    }

    /**
     * Codex lists the skills of the folder it works in, under .agents/skills
     * (codex 0.178, checked 2026-12-17), so a run's skills are copied there:
     * the model reads them inside its own folder, as the isolation requires,
     * and the run keeps the exact version it was read with. The copies are
     * read-only and their hashes are kept and checked like the helper's
     * (integrityViolations()).
     */
    public function installSkills(V2Diagnosis $run): void
    {
        $dir = $this->runDir($run);
        $root = "{$dir}/.agents/skills";
        if (is_dir("{$dir}/.agents")) {
            foreach (File::allFiles("{$dir}/.agents", true) as $f) {
                @chmod($f->getPathname(), 0644);
            }
            File::deleteDirectory("{$dir}/.agents");
        }
        @unlink("{$dir}/atlas.json");
        File::deleteDirectory("{$dir}/atlas");
        $hashes = [];
        foreach ($this->skillsFor($run) as $name) {
            File::copyDirectory($this->skillSource($name), "{$root}/{$name}");
            foreach (File::allFiles("{$root}/{$name}", true) as $f) {
                @chmod($f->getPathname(), 0444);
            }
            $hashes[$name] = self::skillHash("{$root}/{$name}");
        }
        if ($hashes) {
            file_put_contents("{$dir}/skills.sha256", json_encode($hashes, JSON_PRETTY_PRINT));
        } else {
            @unlink("{$dir}/skills.sha256");
        }
        $this->installAtlas($run);
    }

    // ── Reference atlas (Diagnostic 3, skill breast-type-atlas) ──────────

    /** The atlas a skill shows, by id (config v2_diagnose.codex_skills.<name>.atlas), or null. */
    public function atlasOf(string $skill): ?string
    {
        $id = config("v2_diagnose.codex_skills.{$skill}.atlas");
        return is_string($id) && preg_match('/^[a-z0-9][a-z0-9.-]*$/', $id) ? $id : null;
    }

    /** Where an atlas is kept: <atlas_dir>/<id>, holding index.json and plates/. */
    public function atlasRoot(string $id): string
    {
        return rtrim((string) config('v2_diagnose.atlas_dir'), '/\\') . '/' . $id;
    }

    /**
     * An atlas's version: sha256 over "<relative path>  <sha256>" lines of
     * every file, sorted. The helper computes the same (v2_tools.py atlas_hash)
     * before it shows a plate, so a run is shown only the atlas it was given.
     */
    public static function atlasHash(string $root): string
    {
        $lines = [];
        foreach (File::allFiles($root, true) as $f) {
            $lines[] = str_replace('\\', '/', $f->getRelativePathname()) . '  ' . hash_file('sha256', $f->getPathname());
        }
        sort($lines, SORT_STRING);
        return hash('sha256', implode("\n", $lines) . "\n");
    }

    /** The TCGA patient a run's slide comes from (TCGA-XX-XXXX), from any name the slide is known by, or null. */
    public function slidePatient(V2Diagnosis $run): ?string
    {
        $s = $run->sample;
        foreach ([$s?->file_name, $s?->entity_submitter_id, basename((string) $s?->wsi_remote_path),
                  basename((string) $run->wsi_path)] as $name) {
            if (preg_match('/^(TCGA-[A-Z0-9]{2}-[A-Z0-9]{4})/i', (string) $name, $m)) {
                return strtoupper($m[1]);
            }
        }
        return null;
    }

    /**
     * A run given a skill that shows an atlas gets atlas.json: the atlas id,
     * where it is, its hash and its core plates. The helper reads the plates
     * from there, checks the hash, and copies each plate it shows into the
     * run's atlas/ folder. A slide of a patient the atlas was built from is
     * refused: the reading would be shown its own tumour, labelled.
     */
    public function installAtlas(V2Diagnosis $run): void
    {
        $atlases = array_values(array_filter(array_map(
            fn ($s) => ($id = $this->atlasOf($s)) ? [$s, $id] : null, $this->skillsFor($run))));
        if (! $atlases) {
            return;
        }
        if (count($atlases) > 1) {
            throw new \RuntimeException('A run can be given one reference atlas only');
        }
        [$skill, $id] = $atlases[0];
        $root = $this->atlasRoot($id);
        $index = $this->readJson("{$root}/index.json");
        if (! $index || empty($index['plates'])) {
            throw new \RuntimeException("The reference atlas {$id} is not on this server");
        }
        $patient = $this->slidePatient($run);
        if ($patient && in_array($patient, array_map('strtoupper', (array) ($index['patients'] ?? [])), true)) {
            throw new \RuntimeException("The slide's patient {$patient} is in the reference atlas {$id}: "
                . 'it cannot be read with it');
        }
        file_put_contents($this->runDir($run) . '/atlas.json', json_encode([
            'skill' => $skill, 'atlas' => $id, 'root' => $root, 'sha256' => self::atlasHash($root),
            'core' => array_values((array) ($index['core'] ?? [])),
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
    }

    /**
     * What the type-check readers of a run are told: the reader prompt, with
     * each skill's reader criteria (references/reader-criteria.md) put before
     * its answer format, so the second reading judges by the same criteria as
     * the first. Unchanged for a run without skills.
     */
    public function typeCheckTemplate(V2Diagnosis $run): string
    {
        $tpl = (string) file_get_contents(resource_path('prompts/v2_type_check.md'));
        $extra = '';
        foreach ($this->skillsFor($run) as $name) {
            $file = $this->skillSource($name) . '/references/reader-criteria.md';
            if (is_file($file)) {
                $extra .= trim((string) file_get_contents($file)) . "\n\n";
            }
        }
        if ($extra === '') {
            return $tpl;
        }
        $at = strpos($tpl, "\n## Answer");
        return $at === false ? $tpl . "\n" . $extra : substr($tpl, 0, $at + 1) . $extra . substr($tpl, $at + 1);
    }

    /** Where a run's slide sits during its analysis: beside the runs, never inside a run folder. */
    public function slidePath(V2Diagnosis $run, string $ext): string
    {
        return rtrim((string) config('v2_diagnose.slides_dir'), '/\\') . "/{$run->id}." . strtolower($ext ?: 'svs');
    }

    /** The run's slide copy is only needed while it is analysed (and is re-linked when a parked run resumes). */
    public function dropSlide(V2Diagnosis $run): void
    {
        foreach (glob(rtrim((string) config('v2_diagnose.slides_dir'), '/\\') . "/{$run->id}.*") ?: [] as $f) {
            @unlink($f);
        }
    }

    /**
     * Before an analysis that resumes (after the usage limit), make sure the
     * slide its crops are read from is back beside the run.
     */
    public function ensureSlide(V2Diagnosis $run): void
    {
        $file = $this->runDir($run) . '/tiling.json';
        $tiling = $this->readJson($file);
        if (empty($tiling['stored_px']) || (! empty($tiling['slide_file']) && is_file($tiling['slide_file']))) {
            return;                                     // format 1 cuts crops from its stored tiles
        }
        $key = $this->preparedKey($run);
        $lock = $this->preparedLock($key);
        $lock->block(600);
        try {
            if ($cache = $this->prepared($key)) {
                $meta = $this->readJson("{$cache}/meta.json");
                $slide = $this->slidePath($run, pathinfo((string) $meta['slide'], PATHINFO_EXTENSION));
                File::ensureDirectoryExists(dirname($slide));
                $this->linkOrCopy("{$cache}/{$meta['slide']}", $slide, true);
            } else {
                $wsi = $this->resolveWsi($run);
                if (! $wsi) {
                    throw new \RuntimeException('The slide is not readable on this server any more, so its full-resolution crops cannot be cut.');
                }
                $slide = $this->slidePath($run, pathinfo($wsi, PATHINFO_EXTENSION));
                File::ensureDirectoryExists(dirname($slide));
                $this->placeSlide($wsi, $slide, $run);
            }
        } finally {
            $lock->release();
        }
        $tiling['slide_file'] = $slide;
        file_put_contents($file, json_encode($tiling, JSON_PRETTY_PRINT));
    }

    /**
     * Keep the cache within its size, and the disk above its floor, with
     * room for $reserve more bytes (a slide about to be prepared): the
     * slides used longest ago go first. One that a run is linking at this
     * moment (its lock is held) is skipped.
     */
    public function evictPrepared(int $reserve = 0): void
    {
        $root = rtrim((string) config('v2_diagnose.prepared.dir'), '/\\');
        foreach (glob("{$root}/*.build-*", GLOB_ONLYDIR) ?: [] as $stale) {
            if (@filemtime($stale) < time() - 86400) {
                File::deleteDirectory($stale);          // a build whose worker died
            }
        }
        $entries = [];
        foreach (glob("{$root}/*/meta.json") ?: [] as $m) {
            $meta = $this->readJson($m);
            $entries[] = ['dir' => dirname($m), 'key' => basename(dirname($m)),
                          'bytes' => (int) ($meta['bytes'] ?? 0), 'used' => (int) ($meta['used_at'] ?? 0)];
        }
        usort($entries, fn ($a, $b) => $a['used'] <=> $b['used']);
        $total = array_sum(array_column($entries, 'bytes'));
        $max = (float) config('v2_diagnose.prepared.max_gb') * 1024 ** 3;
        $minFree = (float) config('v2_diagnose.prepared.min_free_gb', 0) * 1024 ** 3;
        $lowDisk = fn () => $minFree > 0 && is_dir($root) && (float) @disk_free_space($root) - $reserve < $minFree;
        foreach ($entries as $e) {
            if ($total + $reserve <= $max && ! $lowDisk()) {
                break;
            }
            $lock = $this->preparedLock($e['key']);
            if ($lock->get()) {
                try {
                    File::deleteDirectory($e['dir']);
                    $total -= $e['bytes'];
                } finally {
                    $lock->release();
                }
            }
        }
    }

    /**
     * A local file is linked (same disk) or copied. A file on the Drive mount
     * is copied straight from Drive with rclone, so the mount's cache does not
     * keep a second copy of it; through the mount only when that fails.
     */
    private function placeSlide(string $from, string $to, ?V2Diagnosis $run): void
    {
        @unlink($to);
        $mount = rtrim((string) config('services.gdrive_mount', '/mnt/gdrive'), '/');
        if (str_starts_with($from, $mount . '/')) {
            if (! $this->rcloneCopy(substr($from, strlen($mount) + 1), (int) @filesize($from), $to, $run)) {
                $this->copyWithProgress($run, $from, $to);
            }
        } else {
            $this->linkOrCopy($from, $to, true);
        }
    }

    /**
     * A local copy of a finished run's slide, for work after the run (its type
     * check): linked from the prepared cache when it is there, else copied
     * straight from Drive as a run's own copy is. Reading crops through the
     * Drive mount instead took 25-30 minutes a slide (2026-12-08). No progress
     * is marked: the run has finished. Returns the path; dropSlide() gives it back.
     */
    public function placeSlideCopy(V2Diagnosis $run): ?string
    {
        if ($cache = $this->prepared($this->preparedKey($run))) {
            $meta = $this->readJson("{$cache}/meta.json");
            if (! empty($meta['slide']) && is_file("{$cache}/{$meta['slide']}")) {
                return "{$cache}/{$meta['slide']}";
            }
        }
        $wsi = $this->resolveWsi($run);
        if (! $wsi) {
            return null;
        }
        $to = $this->slidePath($run, pathinfo($wsi, PATHINFO_EXTENSION));
        if (! is_file($to)) {
            File::ensureDirectoryExists(dirname($to));
            $this->placeSlide($wsi, $to, null);
        }
        return is_file($to) ? $to : null;
    }

    /** Whether slides are copied straight from Drive with rclone (config v2_diagnose.fetch). */
    public function rcloneFetch(): bool
    {
        $c = config('v2_diagnose.fetch');
        return ! empty($c['rclone']) && @is_executable($c['rclone']) && @is_readable((string) ($c['config'] ?? ''));
    }

    /** rclone copyto from the Drive remote, with progress for the run page. False when it did not work. */
    private function rcloneCopy(string $remotePath, int $size, string $to, ?V2Diagnosis $run): bool
    {
        if (! $this->rcloneFetch()) {
            return false;
        }
        $c = config('v2_diagnose.fetch');
        // A private copy of the config: a token refresh during the copy is
        // written there, never into the file the mount itself reads.
        $conf = tempnam(sys_get_temp_dir(), 'v2rc');
        copy($c['config'], $conf);
        @chmod($conf, 0600);
        $mb = fn (int $b) => number_format($b / 1048576);
        $process = new Process([$c['rclone'], 'copyto', $c['remote'] . $remotePath, $to, '--config', $conf,
            '--multi-thread-streams', (string) $c['streams'], '--multi-thread-cutoff', '64M',
            '--drive-acknowledge-abuse', '--retries', '3', '--low-level-retries', '10'], null, null, null, 3 * 3600);
        try {
            $run && $this->mark($run, 'fetching', 'Copying the slide from storage', 0, $size ?: null);
            $process->start();
            while ($process->isRunning()) {
                usleep(2_000_000);
                $process->checkTimeout();
                if ($run) {
                    clearstatcache();
                    $copied = (int) array_sum(array_map('filesize', glob($to . '*') ?: []));
                    $this->mark($run, 'fetching', "Copying the slide from storage — {$mb(min($copied, $size ?: $copied))} of {$mb($size)} MB",
                        min($copied, $size ?: $copied), $size ?: null);
                }
            }
        } catch (\Throwable $e) {
            $process->stop(5);
            Log::warning("[V2Diagnose] rclone copy of {$remotePath} failed: {$e->getMessage()}");
        } finally {
            @unlink($conf);
        }
        if ($process->isSuccessful() && is_file($to) && (! $size || filesize($to) === $size)) {
            return true;
        }
        Log::warning("[V2Diagnose] rclone copy of {$remotePath} did not complete (exit {$process->getExitCode()}): "
            . mb_substr(trim($process->getErrorOutput()), -500) . ' — copying through the mount instead.');
        foreach (glob($to . '*') ?: [] as $f) {
            @unlink($f);
        }
        return false;
    }

    private function linkOrCopy(string $from, string $to, bool $link): void
    {
        @unlink($to);
        if (($link && @link($from, $to)) || @copy($from, $to)) {
            return;
        }
        throw new \RuntimeException('Could not place ' . basename($from) . ' for the run.');
    }

    /** The live diagnosis prompt, relative to resources/prompts. */
    public const LIVE_PROMPT = 'v2_diagnose.md';

    /**
     * The prompt template a run is read with: the live one, or — for a run
     * queued to compare prompts — a variant (options.prompt_file). A variant
     * is the live file by name or an .md file directly in
     * resources/prompts/experiments/, named "experiments/<file>.md"; nothing
     * else is read. Notes about real cases and their answers
     * (docs/v2-diagnose/V2_DIAGNOSE_LESSONS.md) are kept out of
     * resources/prompts altogether, so they can never be sent as a prompt.
     */
    public function promptFile(?V2Diagnosis $run = null): string
    {
        $file = $run?->options['prompt_file'] ?? null;
        if (! $file || $file === self::LIVE_PROMPT) {
            return resource_path('prompts/' . self::LIVE_PROMPT);
        }
        $root = realpath(resource_path('prompts/experiments'));
        $path = preg_match('#^experiments/[A-Za-z0-9][A-Za-z0-9_.-]*\.md$#', (string) $file)
            ? realpath(resource_path('prompts/' . $file)) : false;
        if (! $root || ! $path || dirname($path) !== $root || ! is_file($path)) {
            throw new \RuntimeException("Unknown prompt variant: {$file}");
        }
        return $path;
    }

    /**
     * Which version of the instructions a run was given: the first 10 hex of
     * the template's sha1. Written into each run folder (prompt_version), so
     * accuracy can be counted per version and a rule change is measured on
     * the runs made after it.
     */
    public function promptVersion(?V2Diagnosis $run = null): string
    {
        $version = (string) sha1_file($this->promptFile($run));
        // A run read with skills is read with other instructions: its version
        // names them too, so the report counts it apart.
        if ($run && ($skills = $this->skillsFor($run))) {
            $version = sha1($version . '|' . implode('|', array_map(
                fn ($s) => $s . ':' . self::skillHash($this->skillSource($s))
                    // A skill that shows an atlas is read with that atlas too.
                    . (($id = $this->atlasOf($s)) && is_dir($this->atlasRoot($id))
                        ? ':' . self::atlasHash($this->atlasRoot($id)) : ''), $skills)));
        }
        return substr($version, 0, 10);
    }

    /**
     * Whether a run's age, sex, race and notes may be sent to the model. Never
     * by default: the backend sends no clinical data (portal lift condition 4).
     * Only with config v2_diagnose.clinical_context.send on, and then only for
     * an admin research run on a slide from a public archive (a sample filed
     * under an imported case) — never for a portal run, an upload or a slide
     * given by path.
     */
    public function sendsClinicalContext(V2Diagnosis $run): bool
    {
        if ($run->isGemini() || ! config('v2_diagnose.clinical_context.send', false)) {
            return false;
        }
        if (($run->origin ?? 'admin') !== 'admin' || ! $run->sample_id) {
            return false;
        }
        $s = $run->sample;
        return $s !== null && ! empty($s->case_id);
    }

    public function buildPrompt(V2Diagnosis $run): string
    {
        $tpl = (string) file_get_contents($this->promptFile($run));
        $mpp = (float) ($run->target_mpp ?: config('v2_diagnose.tiling.target_mpp'));
        $px = (int) ($run->patch_size ?: config('v2_diagnose.tiling.patch_size'));
        $unknown = 'not provided';
        // Age, sex, race and notes stay on this site unless sendsClinicalContext() allows them.
        $clinical = $this->sendsClinicalContext($run);

        return strtr($tpl, [
            '{{ORGAN}}'    => $run->organ,
            // Only an admin run reaches here without a stain: a portal run without
            // one is refused first (RunV2Diagnosis::admitPortalRun).
            '{{STAIN}}'    => $run->stain ?: $unknown,
            '{{AGE}}'      => $clinical && $run->age !== null ? "{$run->age} years" : $unknown,
            '{{SEX}}'      => $clinical && $run->sex ? $run->sex : $unknown,
            '{{RACE}}'     => $clinical && $run->race ? $run->race : $unknown,
            '{{NOTES}}'    => $clinical && $run->clinical_notes ? str_replace("\n", ' ', $run->clinical_notes) : 'none',
            '{{TILES}}'    => (string) $run->patches,
            '{{PATCH_PX}}' => (string) $px,
            '{{PATCH_UM}}' => (string) round($px * $mpp),
            '{{MPP}}'      => (string) $mpp,
            '{{SLIDE_W}}'  => (string) $run->slide_width,
            '{{SLIDE_H}}'  => (string) $run->slide_height,
            '{{PY}}'       => $this->pythonBin(),
            '{{SHEETS}}'   => (string) (int) ceil(((int) $run->patches) / 16),
            '{{COVERAGE}}' => ($cov = $this->coverage($run)) !== null ? round($cov * 100, 1) . '%' : 'all',
        ]) . $this->skillsSection($run);
    }

    /** The part of a run's prompt that sends it to its skills (installSkills()); empty without skills. */
    private function skillsSection(V2Diagnosis $run): string
    {
        $skills = $this->skillsFor($run);
        if (! $skills) {
            return '';
        }
        return "\n## Skills\n"
            . implode('', array_map(fn ($s) => "- `.agents/skills/{$s}/SKILL.md`\n", $skills))
            . "These skills were written for this task and are part of these instructions. Read each one completely "
            . "with `cat`, by the path above, before step 1, and follow it. Where a skill and the instructions above "
            . "differ, the skill decides what it covers.\n";
    }

    /**
     * One headless Claude call in the run directory. Returns the CLI's JSON.
     *
     * Tools are allow-listed: reading files in the folder, writing result.json,
     * and running the read-only helpers. Everything else is denied without a
     * prompt, which is what -p does with a tool that is not on the list.
     *
     * The run directory sits inside the application (its .env, the database
     * credentials, every other run's answer), so a bare Read or Write rule
     * would reach all of it. The rules are path-scoped, the helper refuses
     * other folders (V2_SANDBOX), and every tool call is recorded and checked
     * independently of the CLI's own enforcement (tool_calls.jsonl).
     */
    /**
     * The CLI call claude() makes, without the prompt (sent on stdin). $model
     * is the run's own (set when it was queued for a comparison), else the
     * configured one.
     */
    public function claudeCommand(?string $resume = null, ?string $model = null): array
    {
        $cfg = config('v2_diagnose.claude');
        $py = $this->pythonBin();

        // --restricted ignores the worker user's own Claude settings (whose
        // permission mode would otherwise let ordinary shell commands through)
        // and confines the file tools to the run directory; dontAsk then denies
        // every call that is not on the allow-list below.
        $cmd = [
            $cfg['binary'], '-p',
            // stream-json reports each step as it happens, which is what the
            // page's progress is read from; its last line is the same result
            // object that plain json output returns.
            '--output-format', 'stream-json', '--verbose',
            '--model', $model ?: $cfg['model'],
        ];
        if (! empty($cfg['fast_mode'])) {
            // Same model, faster output. Headless runs must opt in per call
            // (without it the result reports fast_mode_disabled_reason
            // "sdk_opt_in_required"); the speed that served the call is
            // recorded in the run's usage.
            array_push($cmd, '--settings', '{"fastMode":true}');
        }
        array_push($cmd,
            '--max-budget-usd', (string) $cfg['max_budget_usd'],
            '--restricted', '--strict-mcp-config',
            '--permission-mode', 'dontAsk',
            '--tools', 'Read,Write,Edit,Glob,Bash',
            '--allowedTools', 'Read(./**)', 'Glob(./**)', 'Write(./result.json)', 'Edit(./result.json)',
            "Bash({$py} tools/v2_tools.py show .:*)",
            "Bash({$py} tools/v2_tools.py contours .:*)",
            "Bash({$py} tools/v2_tools.py zoom .:*)",
            "Bash({$py} tools/v2_tools.py survey .:*)",
            "Bash({$py} tools/v2_tools.py validate .:*)",
            '--disallowedTools', 'WebFetch', 'WebSearch',
        );
        if ($resume) {
            array_push($cmd, '--resume', $resume);
        }
        return $cmd;
    }

    /**
     * Several model processes share one sign-in. When its token is due, the
     * first one renews it and a process starting in the same moment stops at
     * once with "another Claude Code process is refreshing it" (seen on the
     * server 2026-12-25), before it has read anything. Such a call is made
     * again after a pause instead of failing the run.
     */
    public static function loginBusy(string $output): bool
    {
        return (bool) preg_match('/Failed to refresh OAuth token|another Claude Code process is refreshing/i', $output);
    }

    /** Calls made again after a busy sign-in, and the pause before each. */
    private const LOGIN_RETRIES = 2;

    private function loginPause(int $attempt): void
    {
        $seconds = (int) config('v2_diagnose.claude.login_retry_seconds', 20) * $attempt;
        if ($seconds > 0) {
            sleep($seconds);
        }
    }

    public function claude(V2Diagnosis $run, string $prompt, ?string $resume = null, int $attempt = 0): array
    {
        $cfg = config('v2_diagnose.claude');
        $dir = $this->runDir($run);
        $cmd = $this->claudeCommand($resume, $run->claude_model);

        $env =['CLAUDE_CODE_DISABLE_NONESSENTIAL_TRAFFIC' => '1', 'V2_SANDBOX' => '1'];
        if (! empty($cfg['home'])) {
            $env['HOME'] = $cfg['home'];
        }

        $process = new Process($cmd, $dir, $env, $prompt, (float) $cfg['timeout']);
        $started = microtime(true);
        $watch = ['phase' => $resume ? 2 : 0, 'sheets' => [], 'views' => [],
                  'sheets_total' => (int) ceil(((int) $run->patches) / 16)];
        $resultLine = null;
        $buf = '';
        $head = '';   // the start of the stream, where a sign-in failure shows

        // Read the stream as it arrives rather than at the end: the lines that
        // carry the images the model looked at run to megabytes, and only the
        // tool calls and the final result are wanted.
        $process->start();
        while ($process->isRunning()) {
            usleep(300_000);
            $process->checkTimeout();
            $chunk = $process->getIncrementalOutput();
            $head .= strlen($head) < 8000 ? substr($chunk, 0, 8000 - strlen($head)) : '';
            $buf .= $chunk;
            $process->clearOutput();
            $buf = $this->consumeStream($run, $buf, $watch, $resultLine);
        }
        $chunk = $process->getIncrementalOutput();
        $head .= strlen($head) < 8000 ? substr($chunk, 0, 8000 - strlen($head)) : '';
        $this->consumeStream($run, $buf . $chunk . "\n", $watch, $resultLine);

        $stdout = trim((string) $resultLine);
        $stderr = trim($process->getErrorOutput());

        // Kept whatever happens: this is the record of what Claude said.
        $entry = json_encode([
            'at' => now()->toDateTimeString(), 'resume' => $resume, 'exit' => $process->getExitCode(),
            'seconds' => round(microtime(true) - $started), 'stdout' => $stdout,
            'stderr' => mb_substr($stderr, -4000),
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        file_put_contents("{$dir}/claude_calls.jsonl", $entry . "\n", FILE_APPEND);
        $run->update(['raw_output' => trim(($run->raw_output ?? '') . "\n" . $entry)]);

        $json = json_decode($stdout, true);
        if ((! is_array($json) || ! empty($json['is_error'])) && $attempt < self::LOGIN_RETRIES
            && self::loginBusy($head . "\n" . $stdout . "\n" . $stderr)) {
            Log::warning('[V2Diagnose] sign-in busy, calling again', ['run' => $run->id, 'attempt' => $attempt + 1]);
            $this->loginPause($attempt + 1);
            return $this->claude($run, $prompt, $resume, $attempt + 1);
        }
        if (! is_array($json)) {
            throw new \RuntimeException('The analysis engine returned no result (exit '
                . $process->getExitCode() . '): ' . mb_substr($stderr ?: $stdout, 0, 800));
        }
        return $json;
    }

    // ── Codex CLI (Diagnostic 3) ────────────────────────────────────────

    /**
     * The analysis call, by the run's engine: Claude Code for V2 Diagnose,
     * Codex for Diagnostic 3. Both return the same shape (session_id, result,
     * is_error, usage, total_cost_usd, duration_ms, num_turns), so the job
     * treats them alike.
     */
    public function analyse(V2Diagnosis $run, string $prompt, ?string $resume = null): array
    {
        $this->modelPhase($run, 'model_dispatch');
        $ok = false;
        try {
            $out = $this->invokeModel($run, $prompt, $resume);
            $ok = empty($out['is_error']);
            return $out;
        } finally {
            $this->modelPhase($run, null, $ok);
            // Do not manufacture a duration when a reader stopped without a matching end signal.
            $this->imageCalls = [];
        }
    }

    /** Only matching reader signals can time a single image. Never persist the identifier or path. */
    private array $imageCalls = [];

    private function beginImage(V2Diagnosis $run, string $id): void
    {
        if ($run->origin === 'portal' && $id !== '' && !isset($this->imageCalls[$id])) {
            $this->imageCalls[$id] = [PortalStep::start($run, 'image_read'), hrtime(true)];
        }
    }

    private function endImage(string $id, bool $success): void
    {
        if (isset($this->imageCalls[$id])) {
            [$row, $start] = $this->imageCalls[$id];
            PortalStep::finish($row, $start, $success);
            unset($this->imageCalls[$id]);
        }
    }

    private ?string $phase = null;
    private ?int $phaseId = null;
    private int $phaseStart = 0;

    private function modelPhase(V2Diagnosis $run, ?string $phase, bool $ok = true): void
    {
        if ($run->origin !== 'portal' || $phase === $this->phase) {
            return;
        }
        PortalStep::finish($this->phaseId, $this->phaseStart, $ok);
        $this->phase = $phase;
        $this->phaseId = $phase ? PortalStep::start($run, $phase) : null;
        $this->phaseStart = hrtime(true);
    }

    private function invokeModel(V2Diagnosis $run, string $prompt, ?string $resume): array
    {
        if ($run->isGemini()) {
            $watch = ['phase' => $resume ? 2 : 0, 'views' => [], 'sheets' => [],
                      'sheets_total' => (int) ceil(((int) $run->patches) / 16)];
            $onTool = function (string $tool, array $input, string $id, bool $success) use ($run, &$watch): void {
                $this->recordTool($run, $tool, $input, $id);
                if ($success) {
                    $this->noteTool($run, $tool, $input, $watch);
                }
            };
            return app(GeminiCli::class)->read($this->runDir($run), $prompt,
                config('v2_diagnose.gemini.timeout'), $onTool, $resume, $run->claude_model, $run);
        }
        return $run->isCodex() ? $this->codex($run, $prompt, $resume) : $this->claude($run, $prompt, $resume);
    }

    /**
     * Put before the prompt of a Codex run. The prompt is written for Claude
     * Code's tool names (Read, Write, Edit); this says what they are in Codex,
     * and nothing else, so both engines are given the same instructions.
     */
    public const CODEX_PREAMBLE = <<<'TXT'
You are running in the Codex CLI, inside this run's folder. The instructions below name Claude Code tools; in this session they mean:
- "Read" an image (.jpg or .png): open it with the view_image tool, by its path relative to this folder. Never use the shell to look at an image.
- "Read" a text or JSON file: `cat <file>` (or `head`, `tail`, `sed -n '1,200p' <file>`), with a path inside this folder.
- "Write" or "Edit" `result.json`: change it with apply_patch. It is the only file you may create or change.
- The helpers: run them exactly as written below, from this folder, one per command or joined with `&&`.
Use no other tool, no web search and no network.

---

TXT;

    /** The CLI call codex() makes, without the prompt (sent on stdin). */
    public function codexCommand(?string $resume = null, ?string $model = null): array
    {
        $cfg = config('v2_diagnose.codex');
        $model = $model ?: ($cfg['model'] ?? '');

        $cmd = [$cfg['binary'], 'exec'];
        if ($resume) {
            $cmd[] = 'resume';
        }
        array_push($cmd,
            // One JSON event per line: the progress and the audit are read from it.
            '--json', '--skip-git-repo-check',
            // The worker's own config.toml and exec rules are not this run's.
            '--ignore-user-config', '--ignore-rules',
            // Writes only inside the run folder, no network; exec never asks.
            '-c', 'sandbox_mode="workspace-write"',
            '-c', 'sandbox_workspace_write.network_access=false',
            '-c', 'approval_policy="never"',
            '-c', 'web_search="disabled"',
        );
        if (! empty($cfg['reasoning_effort'])) {
            array_push($cmd, '-c', 'model_reasoning_effort="' . $cfg['reasoning_effort'] . '"');
        }
        if ($model !== '' && $model !== 'codex') {
            array_push($cmd, '--model', $model);
        }
        if ($resume) {
            $cmd[] = $resume;
        }
        $cmd[] = '-';   // the prompt, on stdin
        return $cmd;
    }

    /** The environment of a Codex call: where its sign-in is, and the helpers' sandbox. */
    public function codexEnv(): array
    {
        $cfg = config('v2_diagnose.codex');
        $env = ['V2_SANDBOX' => '1', 'NO_COLOR' => '1'];
        if (! empty($cfg['home'])) {
            $env['CODEX_HOME'] = $cfg['home'];
        }
        if (! empty($cfg['user_home'])) {
            $env['HOME'] = $cfg['user_home'];
        }
        return $env;
    }

    /**
     * One headless Codex call in the run directory: the counterpart of
     * claude(). Every command, file change and tool call it makes is recorded
     * and checked by the same rules as a Claude run (tool_calls.jsonl).
     */
    public function codex(V2Diagnosis $run, string $prompt, ?string $resume = null): array
    {
        $cfg = config('v2_diagnose.codex');
        $dir = $this->runDir($run);
        $model = $run->claude_model && $run->claude_model !== 'codex' ? $run->claude_model : null;
        $cmd = $this->codexCommand($resume, $model);
        $input = $resume ? $prompt : self::CODEX_PREAMBLE . $prompt;

        $process = new Process($cmd, $dir, $this->codexEnv(), $input, (float) $cfg['timeout']);
        $started = microtime(true);
        $watch = ['phase' => $resume ? 2 : 0, 'images' => 0, 'views' => [], 'sheets' => [],
                  'sheets_total' => (int) ceil(((int) $run->patches) / 16)];
        $state = ['thread' => null, 'text' => null, 'error' => null, 'items' => 0,
                  'usage' => ['input_tokens' => 0, 'output_tokens' => 0, 'cache_read_input_tokens' => 0,
                              'cache_creation_input_tokens' => 0, 'reasoning_output_tokens' => 0]];
        $buf = '';

        $process->start();
        while ($process->isRunning()) {
            usleep(300_000);
            $process->checkTimeout();
            $buf .= $process->getIncrementalOutput();
            $process->clearOutput();
            $buf = $this->consumeCodexStream($run, $buf, $watch, $state);
        }
        $this->consumeCodexStream($run, $buf . $process->getIncrementalOutput() . "\n", $watch, $state);
        $stderr = trim($process->getErrorOutput());
        $seconds = microtime(true) - $started;

        $failed = $state['error'] !== null || $process->getExitCode() !== 0;
        $json = [
            'type' => 'result', 'engine' => 'codex',
            'subtype' => $failed ? 'error_during_execution' : 'success',
            'is_error' => $failed,
            'session_id' => $state['thread'],
            // The agent's last message, or why it stopped (a usage-limit message
            // is read from here by the job, as with Claude).
            'result' => $failed ? (string) ($state['error'] ?: mb_substr($stderr, -800)) : (string) $state['text'],
            'total_cost_usd' => 0,
            'duration_ms' => (int) round($seconds * 1000),
            'num_turns' => $state['items'],
            'usage' => $state['usage'],
        ];

        $entry = json_encode([
            'at' => now()->toDateTimeString(), 'engine' => 'codex', 'resume' => $resume,
            'exit' => $process->getExitCode(), 'seconds' => round($seconds), 'stdout' => json_encode($json),
            'stderr' => mb_substr($stderr, -4000),
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        file_put_contents("{$dir}/codex_calls.jsonl", $entry . "\n", FILE_APPEND);
        $run->update(['raw_output' => trim(($run->raw_output ?? '') . "\n" . $entry)]);

        if ($state['thread'] === null && $state['error'] === null) {
            throw new \RuntimeException('The Codex analysis engine returned no result (exit '
                . $process->getExitCode() . '): ' . mb_substr($stderr ?: 'no output', 0, 800));
        }
        return $json;
    }

    /**
     * Complete lines of Codex's JSON event stream: each finished item is
     * recorded as the tool call it is, the thread id, the last message and
     * the token counts are kept. Returns the unfinished tail.
     */
    private function consumeCodexStream(V2Diagnosis $run, string $buf, array &$watch, array &$state): string
    {
        while (($nl = strpos($buf, "\n")) !== false) {
            $line = trim(substr($buf, 0, $nl));
            $buf = substr($buf, $nl + 1);
            if ($line === '' || $line[0] !== '{') {
                continue;
            }
            $ev = json_decode($line, true);
            if (! is_array($ev)) {
                continue;
            }
            switch ($ev['type'] ?? null) {
                case 'thread.started':
                    $state['thread'] = $ev['thread_id'] ?? $state['thread'];
                    break;
                case 'turn.completed':
                    $u = (array) ($ev['usage'] ?? []);
                    $state['usage']['input_tokens'] += (int) ($u['input_tokens'] ?? 0);
                    $state['usage']['output_tokens'] += (int) ($u['output_tokens'] ?? 0);
                    $state['usage']['cache_read_input_tokens'] += (int) ($u['cached_input_tokens'] ?? 0);
                    $state['usage']['cache_creation_input_tokens'] += (int) ($u['cache_write_input_tokens'] ?? 0);
                    $state['usage']['reasoning_output_tokens'] += (int) ($u['reasoning_output_tokens'] ?? 0);
                    break;
                case 'turn.failed':
                    $state['error'] = (string) ($ev['error']['message'] ?? 'the turn failed');
                    break;
                case 'error':
                    $state['error'] = (string) ($ev['message'] ?? 'stream error');
                    break;
                case 'item.started':
                    $item = $ev['item'] ?? [];
                    if (($item['tool'] ?? '') === 'view_image') {
                        $this->beginImage($run, (string) ($item['id'] ?? ''));
                    }
                    break;
                case 'item.completed':
                    $this->endImage((string) ($ev['item']['id'] ?? ''), ($ev['item']['status'] ?? '') !== 'failed');
                    $state['items']++;
                    foreach (self::codexToolCalls((array) ($ev['item'] ?? [])) as [$tool, $in, $id]) {
                        $this->recordTool($run, $tool, $in, $id);
                        $this->noteCodexTool($run, $tool, $in, $watch);
                    }
                    if (($ev['item']['type'] ?? null) === 'agent_message') {
                        $state['text'] = (string) ($ev['item']['text'] ?? '');
                    }
                    break;
            }
        }
        return $buf;
    }

    /**
     * One finished Codex item as the tool calls the audit knows: a shell
     * command is Bash, each file it changed is a Write, an image it opened is
     * ViewImage, a code cell is CodeCell, and anything else (MCP, web search,
     * sub-agents) keeps its own name, which no rule allows. Messages and
     * reasoning are not tool calls.
     *
     * @return list<array{0:string,1:array,2:string}>
     */
    public static function codexToolCalls(array $item): array
    {
        $id = (string) ($item['id'] ?? '');
        switch ($item['type'] ?? null) {
            case 'command_execution':
                return [['Bash', ['command' => self::unwrapShell((string) ($item['command'] ?? ''))], $id]];
            case 'file_change':
                return array_map(fn ($c) => ['Write', ['file_path' => (string) ($c['path'] ?? '')], $id],
                    (array) ($item['changes'] ?? [])) ?: [['Write', ['file_path' => ''], $id]];
            case 'tool_call':
                $tool = (string) ($item['tool'] ?? '');
                // Code mode (gpt-6.3-astra, run #259): "exec" is a JavaScript cell
                // that acts only by calling the other tools. Each call it makes
                // arrives as its own item, inside the cell's start and end, and is
                // recorded and checked by the rule for that call.
                if ($tool === 'exec') {
                    return [['CodeCell', [], $id]];
                }
                return [[$tool === 'view_image' ? 'ViewImage' : "codex:{$tool}", [], $id]];
            case 'mcp_tool_call':
                return [['mcp:' . ($item['server'] ?? '') . '/' . ($item['tool'] ?? ''), [], $id]];
            case 'web_search':
                return [['WebSearch', [], $id]];
            case 'collab_tool_call':
                return [['codex:' . ($item['tool'] ?? 'collab'), [], $id]];
            default:
                return [];
        }
    }

    /**
     * The command a Codex shell call ran, without the shell around it:
     * `/bin/bash -lc 'python3 tools/v2_tools.py show . P007'` is the helper call.
     */
    public static function unwrapShell(string $cmd): string
    {
        $cmd = trim($cmd);
        if (! preg_match('#^(?:/usr)?(?:/bin/)?(?:ba|z)?sh\s+-l?c\s+(.+)$#s', $cmd, $m)) {
            return $cmd;
        }
        $inner = trim($m[1]);
        if (strlen($inner) >= 2 && $inner[0] === "'" && str_ends_with($inner, "'")) {
            return str_replace("'\\''", "'", substr($inner, 1, -1));
        }
        if (strlen($inner) >= 2 && $inner[0] === '"' && str_ends_with($inner, '"')) {
            return stripcslashes(substr($inner, 1, -1));
        }
        return $inner;
    }

    /**
     * What one Codex tool call says about how far the reading has got. Codex
     * does not report which image it opened, so the survey is counted in
     * images: the contact sheets first, then the tiles and crops.
     */
    private function noteCodexTool(V2Diagnosis $run, string $tool, array $in, array &$watch): void
    {
        $n = $watch['sheets_total'];
        $cmd = (string) ($in['command'] ?? '');
        if ($tool === 'ViewImage') {
            $watch['images']++;
            $k = $watch['images'];
            if ($watch['phase'] === 0 && $k <= $n + 1) {
                $watch['sheets'][$k] = true;
                $this->mark($run, 'survey', 'Contact sheets: ' . min($k, $n) . " of {$n} read", min($k, $n), $n);
            } elseif ($watch['phase'] <= 1) {
                $watch['phase'] = 1;
                $views = max(1, $k - $n - 1);
                $this->mark($run, 'detail', "Examining tiles at full resolution — {$views} "
                    . ($views === 1 ? 'image' : 'images') . ' opened so far', $views);
            }
        } elseif ($tool === 'Bash' && preg_match('#v2_tools\.py (?:show|contours|zoom|survey|atlas) \S+#', $cmd)) {
            if ($watch['phase'] === 0 && $watch['images'] >= $n) {
                $watch['phase'] = 1;
            }
        } else {
            $this->noteTool($run, $tool, $in, $watch);
        }
    }

    /**
     * Complete lines of the stream: tool calls move the progress on, the
     * result line is kept. Returns the unfinished tail.
     */
    private function consumeStream(V2Diagnosis $run, string $buf, array &$watch, ?string &$resultLine): string
    {
        while (($nl = strpos($buf, "\n")) !== false) {
            $line = trim(substr($buf, 0, $nl));
            $buf = substr($buf, $nl + 1);
            // Tool results, with the images in them, are never needed.
            if ($line === '') {
                continue;
            }
            if (str_starts_with($line, '{"type":"user"')) {
                if ($this->imageCalls) {
                    foreach (json_decode($line, true)['message']['content'] ?? [] as $result) {
                        if (($result['type'] ?? '') === 'tool_result') {
                            $this->endImage((string) ($result['tool_use_id'] ?? ''), empty($result['is_error']));
                        }
                    }
                }
                // Tool results carry the images and are otherwise skipped; a
                // permission denial is noted, so the audit knows the call
                // had no effect.
                if (str_contains($line, 'has been denied') || str_contains($line, 'No such tool available')) {
                    $this->recordDenials($run, (array) json_decode($line, true));
                }
                continue;
            }
            $ev = json_decode($line, true);
            if (! is_array($ev)) {
                continue;
            }
            if (($ev['type'] ?? null) === 'result') {
                $resultLine = $line;
            } elseif (($ev['type'] ?? null) === 'assistant') {
                foreach ($ev['message']['content'] ?? [] as $c) {
                    if (($c['type'] ?? null) === 'tool_use') {
                        if (($c['name'] ?? '') === 'Read' && preg_match('/[.](jpg|jpeg|png)$/i', (string) ($c['input']['file_path'] ?? ''))) {
                            $this->beginImage($run, (string) ($c['id'] ?? ''));
                        }
                        $this->recordTool($run, (string) ($c['name'] ?? ''), (array) ($c['input'] ?? []), (string) ($c['id'] ?? ''));
                        $this->noteTool($run, (string) ($c['name'] ?? ''), (array) ($c['input'] ?? []), $watch);
                    }
                }
            }
        }
        return $buf;
    }

    /**
     * What one tool call says about how far the reading has got. The model
     * surveys the contact sheets, then opens tiles at full size, then writes
     * and validates its report; the phase only ever moves forward.
     */
    private function noteTool(V2Diagnosis $run, string $tool, array $in, array &$watch): void
    {
        $path = str_replace('\\', '/', (string) ($in['file_path'] ?? ''));
        $cmd = (string) ($in['command'] ?? '');
        $n = $watch['sheets_total'];

        if ($tool === 'Read' && preg_match('#sheets/sheet_(\d+)#', $path, $m)) {
            $watch['sheets'][(int) $m[1]] = true;
            if ($watch['phase'] === 0) {
                $k = count($watch['sheets']);
                $this->mark($run, 'survey', "Contact sheet {$k} of {$n} read", $k, $n);
            }
        } elseif ($tool === 'Read' && preg_match('#(overview|manifest)\.#', $path)) {
            if ($watch['phase'] === 0) {
                $this->mark($run, 'survey', 'Reading the slide overview and tile map', count($watch['sheets']), $n);
            }
        } elseif (($tool === 'Read' && preg_match('#view/(P\d+)\.jpg#', $path, $m))
            || ($tool === 'Bash' && preg_match('#v2_tools\.py (?:show|contours|zoom) \S+ (P\d+)#', $cmd, $m))) {
            if ($watch['phase'] > 1) {
                return;
            }
            $watch['phase'] = 1;
            $watch['views'][$m[1]] = true;
            $k = count($watch['views']);
            $what = $tool === 'Read' ? "Examining tile {$m[1]} at full resolution" : "Measuring nuclear density on tile {$m[1]}";
            $this->mark($run, 'detail', "{$what} — {$k} " . ($k === 1 ? 'tile' : 'tiles') . ' opened so far', $k);
        } elseif (in_array($tool, ['Write', 'Edit'], true) && str_ends_with($path, 'result.json')
            && ($watch['phase'] >= 1 || count($watch['sheets']) >= $n)) {
            // The tiles are recorded batch by batch while the sheets are read;
            // only a write after the reading is the report itself.
            $watch['phase'] = 2;
            $this->mark($run, 'report', 'Writing the diagnosis report', null, null, 0.35);
        } elseif ($tool === 'Bash' && str_contains($cmd, 'v2_tools.py validate')) {
            $watch['phase'] = 2;
            $this->mark($run, 'report', 'Checking the report against the required format', null, null, 0.7);
        }
    }

    /**
     * Every tool call the model makes, appended to tool_calls.jsonl with the
     * rule it broke, if any. Attempts count, not only what got through: the
     * CLI denies a call after the stream has already shown it, and a run
     * whose model went looking outside its folder is not a blind reading.
     */
    private function recordTool(V2Diagnosis $run, string $tool, array $in, string $id = ''): void
    {
        if ($this->phase !== null) {
            $path = (string) ($in['file_path'] ?? $in['path'] ?? '');
            if ($tool === 'ViewImage' || ($tool === 'Read' && preg_match('/[.](?:jpg|png|jpeg)$/i', $path))) {
                $this->modelPhase($run, 'image_review');
            } elseif (in_array($tool, ['Write', 'Edit'], true)) {
                $this->modelPhase($run, 'model_report');
            } elseif ($this->phase === 'image_review') {
                $this->modelPhase($run, 'model_tools');
            }
        }
        $dir = $this->runDir($run);
        $violation = $this->toolViolation($dir, $tool, $in);
        $entry = json_encode([
            'at' => time(), 'id' => $id, 'tool' => $tool,
            'input' => array_intersect_key($in, array_flip(['file_path', 'path', 'pattern', 'command'])),
            'violation' => $violation,
            'outside' => $violation !== null && $this->reachesOutside($dir, $tool, $in),
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        @file_put_contents("{$dir}/tool_calls.jsonl", $entry . "\n", FILE_APPEND);
    }

    /** The tool calls the CLI refused, from one tool-result line of the stream. */
    private function recordDenials(V2Diagnosis $run, array $ev): void
    {
        foreach ($ev['message']['content'] ?? [] as $c) {
            $text = is_string($c['content'] ?? null) ? $c['content'] : json_encode($c['content'] ?? '');
            if (($c['type'] ?? null) === 'tool_result' && ! empty($c['is_error']) && ! empty($c['tool_use_id'])
                && (str_contains((string) $text, 'has been denied') || str_contains((string) $text, 'No such tool available'))) {
                @file_put_contents($this->runDir($run) . '/tool_calls.jsonl',
                    json_encode(['at' => time(), 'denied' => $c['tool_use_id']]) . "\n", FILE_APPEND);
            }
        }
    }

    /**
     * Whether a call names anything outside the run folder: another path, a
     * parent directory, the home directory, a variable, or a tool that
     * reaches off the machine. Such an attempt voids a run even when the CLI
     * refused it; a refused call that stays inside the folder had no effect.
     */
    public function reachesOutside(string $dir, string $tool, array $in): bool
    {
        switch ($tool) {
            case 'Read':
            case 'Glob':
                return $this->toolViolation($dir, $tool, $in) !== null;
            case 'Grep':
            case 'LS':
                // Not allowed, but a search of the run folder reaches nothing outside it (run #70).
                return $this->toolViolation($dir, 'Glob', ['path' => $in['path'] ?? '.', 'pattern' => $in['glob'] ?? '']) !== null;
            case 'Write':
            case 'Edit':
                return $this->toolViolation($dir, 'Read', $in) !== null;
            case 'ViewImage':
                // Codex's image viewer: its stream does not name the file, and the
                // prompt confines it to the folder (Diagnostic 3).
                return false;
            case 'CodeCell':
                // A Codex code cell reaches only as far as the calls it makes,
                // and each of those is judged on its own line.
                return false;
            case 'Bash':
                $c = (string) ($in['command'] ?? '');
                // ~ only as the home directory and $ only as a variable: "~0.95"
                // in a note (runs #21, #48) is text, not a path.
                if (preg_match('#\.\./|/\.\.|(?:^|[\s\'"=(,])~(?:/|[\s\'"]|$)|\$[A-Za-z_{(]|`#', $c)) {
                    return true;
                }
                preg_match_all('#(?:^|[\s\'"=(,])(/[^\s\'")<>;|&,]+)#', $c, $m);
                foreach ($m[1] as $path) {
                    // /dev/null discards output; runs #48 and #50 were voided for it alone.
                    if ($path !== $this->pythonBin() && $path !== '/dev/null'
                        && $this->toolViolation($dir, 'Read', ['file_path' => $path]) !== null) {
                        return true;
                    }
                }
                return false;
            default:
                return true;
        }
    }

    /** Why one tool call is outside what a run may do, or null when it is allowed. */
    public function toolViolation(string $dir, string $tool, array $in): ?string
    {
        $roots = array_unique(array_filter([self::normalisePath($dir), ($r = realpath($dir)) ? self::normalisePath($r) : null]));
        $resolve = function (string $p) use ($dir): string {
            $p = str_replace('\\', '/', $p);
            $absolute = str_starts_with($p, '/') || preg_match('#^[A-Za-z]:/#', $p);
            return self::normalisePath($absolute ? $p : "{$dir}/{$p}");
        };
        $inside = function (string $p) use ($resolve, $roots): bool {
            $p = $resolve($p);
            foreach ($roots as $root) {
                if ($p === $root || str_starts_with($p, $root . '/')) {
                    return true;
                }
            }
            return false;
        };

        switch ($tool) {
            case 'Read':
                $p = (string) ($in['file_path'] ?? '');
                return $p !== '' && $inside($p) ? null : "read outside the run folder: {$p}";
            case 'Glob':
                $base = (string) ($in['path'] ?? '.');
                $pattern = str_replace('\\', '/', (string) ($in['pattern'] ?? ''));
                if (! $inside($base) || str_contains($pattern, '..') || str_starts_with($pattern, '/')
                    || preg_match('#^[A-Za-z]:/#', $pattern) || str_starts_with($pattern, '~')) {
                    return "glob outside the run folder: {$base} {$pattern}";
                }
                return null;
            case 'Write':
            case 'Edit':
                $p = (string) ($in['file_path'] ?? '');
                return $p !== '' && $resolve($p) === $resolve('result.json') ? null : "wrote a file other than result.json: {$p}";
            case 'ViewImage':
                return null;
            case 'CodeCell':
                // Allowed as a container only: its commands, file changes and
                // image views are checked as the Bash, Write and ViewImage they are.
                return null;
            case 'Bash':
                $c = trim((string) ($in['command'] ?? ''));
                $py = preg_quote($this->pythonBin(), '#');
                $helper = "#^{$py} tools/v2_tools\.py (show|contours|zoom|survey|atlas|validate) \.(?: [A-Za-z0-9_.\- ]*)?(?: 2>&1)?$#";
                // One helper, or several chained with && (run #29 zoomed three tiles in one call).
                $calls = preg_split('/\s*&&\s*/', $c);
                if (count(array_filter($calls, fn ($x) => preg_match($helper, $x))) === count($calls)) {
                    return null;
                }
                // The CLI lets plain read-only commands on the folder through
                // (runs #5-#24 used `cat manifest.json && ls sheets view`);
                // they are fine as long as no argument leaves the folder.
                $segs = preg_split('/\s*(?:&&|\|)\s*/', $c);
                foreach ($segs as $seg) {
                    // Codex reads text files with sed -n 'a,bp', nl and rg (Diagnostic 3):
                    // read-only, and held to the same folder.
                    $readOnly = preg_match('#^(cat|ls|head|tail|wc|nl|pwd)(?: [A-Za-z0-9_.\-*/ ]*)?$#', $seg)
                        || preg_match("#^sed -n '?[0-9]+(?:,[0-9]+)?p'? [A-Za-z0-9_.\-/]+$#", $seg)
                        || preg_match("#^(?:rg|grep)(?: -[A-Za-z]+)* (?:\"[^\"`$]*\"|'[^']*'|[A-Za-z0-9_.\-]+)(?: [A-Za-z0-9_.\-*/]+)*$#", $seg);
                    if (! $readOnly || preg_match('#(\.\.|~)#', $seg)) {
                        return "ran a command other than the helpers: {$c}";
                    }
                    // A full path is fine when it is the run folder itself
                    // (runs #106, #109: `ls /var/www/.../v2_diagnose/106`).
                    preg_match_all('#(?:^|\s)(/\S+)#', $seg, $abs);
                    foreach ($abs[1] as $path) {
                        if (! $inside($path)) {
                            return "ran a command other than the helpers: {$c}";
                        }
                    }
                }
                return null;
            default:
                return "used a tool that is not allowed: {$tool}";
        }
    }

    /** A path with . and .. resolved lexically, / separators, no trailing slash. */
    private static function normalisePath(string $path): string
    {
        $parts = [];
        foreach (explode('/', str_replace('\\', '/', $path)) as $seg) {
            if ($seg === '' || $seg === '.') {
                continue;
            }
            if ($seg === '..') {
                array_pop($parts);
                continue;
            }
            $parts[] = $seg;
        }
        return '/' . implode('/', $parts);
    }

    /**
     * What makes a finished analysis untrustworthy: a helper script that no
     * longer matches the copy made for the run, or any recorded tool call
     * outside the run's limits. Empty when the run is clean. Checked before
     * finalize, which executes the run's copy of the helper.
     *
     * @return string[]
     */
    public function integrityViolations(V2Diagnosis $run): array
    {
        $dir = $this->runDir($run);
        $out = [];
        $want = trim((string) @file_get_contents("{$dir}/tools.sha256"));
        $tools = "{$dir}/tools/v2_tools.py";
        if ($want === '' || ! is_file($tools) || ! hash_equals($want, (string) hash_file('sha256', $tools))) {
            $out[] = 'the helper script tools/v2_tools.py changed during the analysis';
        }
        // The skills the run was given are instructions: a changed copy is not the reading they were made for.
        foreach ($this->readJson("{$dir}/skills.sha256") as $name => $hash) {
            $path = "{$dir}/.agents/skills/{$name}";
            if (! is_dir($path) || ! hash_equals((string) $hash, self::skillHash($path))) {
                $out[] = "the skill {$name} changed during the analysis";
            }
        }
        // The atlas a run was given: still where the application keeps it, unchanged.
        if (is_file("{$dir}/atlas.json")) {
            $a = $this->readJson("{$dir}/atlas.json");
            $id = (string) ($a['atlas'] ?? '');
            $root = $id !== '' ? $this->atlasRoot($id) : '';
            if ($root === '' || ($a['root'] ?? null) !== $root || ! is_dir($root)
                || ! hash_equals((string) ($a['sha256'] ?? ''), self::atlasHash($root))) {
                $out[] = "the reference atlas {$id} changed during the analysis";
            }
        }
        $calls = array_map(fn ($l) => (array) json_decode($l, true),
            @file("{$dir}/tool_calls.jsonl", FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: []);
        $denied = array_flip(array_filter(array_column($calls, 'denied')));
        foreach ($calls as $e) {
            // A refused call that stayed inside the folder changed nothing;
            // anything that reached outside counts, refused or not.
            if (! empty($e['violation']) && (! empty($e['outside']) || ! isset($denied[$e['id'] ?? '']))) {
                $out[] = $e['violation'];
            }
        }
        return array_values(array_unique($out));
    }

    /**
     * Words and codes that name a diagnosis. Case details that contain any of
     * them are refused whatever slide they come with: the model must read
     * the tissue blind to the answer. Whole words only (case ignored), so
     * "lymphoma" never matches "lymph" and "BRCA1" never matches "BRCA".
     */
    public const DIAGNOSIS_TERMS = [
        // Breast types and lesions, and their codes.
        'ductal', 'lobular', 'duct carcinoma', 'lobular carcinoma', 'carcinoma in situ', 'in situ',
        'IDC', 'ILC', 'DCIS', 'LCIS', 'IDC-NST', 'NST', 'ADH', 'ALH', 'FEA', 'UDH', 'FCC', 'MPC', 'MBC',
        'mucinous', 'tubular carcinoma', 'micropapillary', 'metaplastic', 'medullary', 'cribriform',
        'phyllodes', 'fibroadenoma', 'papilloma', 'papillary', 'adenosis', 'hyperplasia', 'atypia', 'atypical',
        'fibrocystic', 'nottingham', 'E-cadherin',
        // Malignancy in general.
        'carcinoma', 'carcinomas', 'adenocarcinoma', 'adenocarcinomas', 'cancer', 'cancers', 'malignant',
        'malignancy', 'neoplasm', 'neoplasia', 'neoplastic', 'metastasis', 'metastases', 'metastatic',
        'invasive', 'infiltrating', 'sarcoma', 'sarcomatoid', 'lymphoma', 'melanoma', 'mesothelioma',
        'adenoma', 'tumour', 'tumor', 'tumours', 'tumors',
        // Brain, lung, prostate and other organs' codes and types.
        'glioma', 'glioblastoma', 'astrocytoma', 'oligodendroglioma', 'oligoastrocytoma', 'meningioma',
        'xanthoastrocytoma', 'GBM', 'LGG', 'PXA', 'squamous', 'adenosquamous', 'small cell', 'non-small cell',
        'LUAD', 'LUSC', 'SCLC', 'NSCLC', 'ADSQ', 'PRAD', 'gleason', 'acinar', 'histiocytosis', 'PLCH', 'LCH',
        'COAD', 'HCC', 'RCC', 'ccRCC', 'PDAC', 'BRCA', 'NONDX',
        // Archives the answer could be looked up in.
        'TCGA', 'BRACS', 'CPTAC', 'CAMELYON', 'BACH', 'GDC',
    ];

    /** Words that are never taken from a recorded diagnosis on their own: they name nothing. */
    private const NEUTRAL_WORDS = ['nos', 'not', 'otherwise', 'specified', 'other', 'type', 'with', 'and', 'the',
        'cell', 'cells', 'site', 'sites', 'tissue', 'primary', 'origin', 'unknown', 'reported', 'from', 'left',
        'right', 'upper', 'lower', 'grade', 'stage', 'normal', 'benign', 'none', 'case', 'slide'];

    /**
     * Terms in the case details the model is given that would tell it the
     * answer or which archive the slide came from: the slide's own
     * identifiers and file name, its recorded diagnosis (category, subtype
     * and the case's GDC primary diagnosis, as a phrase and word by word),
     * every disease and category name the archive knows, diagnosis words and
     * codes (DIAGNOSIS_TERMS), and archive names. The model must read the
     * tissue blind to all of them. Organ and stain names never count, so the
     * organ alone is never refused.
     *
     * What is checked is what the model is given: organ and stain always;
     * race and notes only when they are sent (sendsClinicalContext()), since
     * otherwise they never leave this site.
     *
     * @return string[]
     */
    public function blindingLeaks(V2Diagnosis $run): array
    {
        $sent = [$run->organ, $run->stain];
        if ($this->sendsClinicalContext($run)) {
            array_push($sent, $run->race, $run->clinical_notes);
        }
        $text = implode("\n", array_filter($sent));
        if (trim($text) === '') {
            return [];
        }
        $terms = self::DIAGNOSIS_TERMS;
        if ($s = $run->sample) {
            $s->loadMissing('category:id,label_en', 'diseaseSubtype:id,name');
            array_push($terms, $s->entity_submitter_id, pathinfo((string) $s->file_name, PATHINFO_FILENAME),
                $s->category?->label_en, $s->diseaseSubtype?->name);
            $primary = $this->primaryDiagnosis($s);
            if ($primary !== null) {
                // "Infiltrating duct carcinoma, NOS": the phrase without its NOS, and each word that names something.
                $phrase = trim((string) preg_replace('/[\s,;]*\bNOS\b\.?/i', '', $primary), " \t,;.");
                $terms[] = $phrase;
                foreach (preg_split('/[^\p{L}\p{N}-]+/u', $phrase) ?: [] as $w) {
                    if (mb_strlen($w) >= 3 && ! in_array(mb_strtolower($w), self::NEUTRAL_WORDS, true)) {
                        $terms[] = $w;
                    }
                }
            }
        }
        // Every disease and category name the archive files slides under.
        array_push($terms, ...$this->archiveDiagnosisNames());

        $neutral = $this->neutralNames();
        $found = [];
        foreach (array_unique(array_filter(array_map(fn ($t) => trim((string) $t), $terms), fn ($t) => mb_strlen($t) >= 2)) as $t) {
            if (in_array(mb_strtolower($t), $neutral, true)) {
                continue;
            }
            if (preg_match('/(?<![\p{L}\p{N}])' . preg_quote($t, '/') . '(?![\p{L}\p{N}])/iu', $text)) {
                $found[] = $t;
            }
        }
        if (preg_match('/TCGA-[A-Z0-9]{2}-[A-Z0-9]{4}/i', $text, $m)) {
            $found[] = $m[0];
        }
        return array_values(array_unique($found));
    }

    /** The GDC primary diagnosis recorded for the slide's case, or null. */
    private function primaryDiagnosis(Sample $s): ?string
    {
        try {
            $dx = trim((string) $s->patientCase?->clinicalInfo?->primary_diagnosis);
        } catch (\Throwable) {
            return null;            // no clinical record on this database
        }
        return $dx === '' || in_array(strtolower($dx), ['not reported', 'unknown', "'--", '--'], true) ? null : $dx;
    }

    /** Disease subtype names and category labels the archive knows, longest first. */
    private function archiveDiagnosisNames(): array
    {
        $names = [];
        foreach ([['disease_subtypes', 'name'], ['categories', 'label_en']] as [$table, $col]) {
            try {
                array_push($names, ...\Illuminate\Support\Facades\DB::table($table)->whereNotNull($col)->pluck($col)->all());
            } catch (\Throwable) {
                // a database without the taxonomy tables has none to add
            }
        }
        // Labels that are words of everyday clinical text ("normal", "other") are not names of a diagnosis.
        $names = array_filter($names, fn ($n) => ! in_array(mb_strtolower(trim((string) $n)), self::NEUTRAL_WORDS, true));
        usort($names, fn ($a, $b) => mb_strlen((string) $b) <=> mb_strlen((string) $a));
        return array_values(array_unique($names));
    }

    /**
     * Organ and stain names this site and the contract know, lower case: a
     * term equal to one of them is not a diagnosis (an archive category
     * called after its organ, say), so a real organ or stain is never
     * refused. The run's own organ and stain text is not among them: typed
     * as "IDC", it is still refused.
     */
    private function neutralNames(): array
    {
        $names = [];
        foreach ([['organs', 'name'], ['stains', 'name']] as [$table, $col]) {
            try {
                array_push($names, ...\Illuminate\Support\Facades\DB::table($table)->pluck($col)->all());
            } catch (\Throwable) {
            }
        }
        foreach ((array) config('model_c_contract.organs') as $key => $o) {
            array_push($names, (string) $key, (string) ($o['display_name'] ?? ''), (string) ($o['engine_organ'] ?? ''),
                ...(array) ($o['catalog_codes'] ?? []));
        }
        foreach ((array) config('model_c_contract.stains') as $canonical => $spellings) {
            array_push($names, (string) $canonical, ...(array) $spellings);
        }
        return array_values(array_unique(array_filter(array_map(fn ($n) => mb_strtolower(trim((string) $n)), $names))));
    }

    /** The slide copied off the Drive mount in pieces, reporting as it goes. */
    private function copyWithProgress(?V2Diagnosis $run, string $from, string $to): void
    {
        $size = (int) @filesize($from);
        $mb = fn (int $b) => number_format($b / 1048576);
        $in = @fopen($from, 'rb');
        $out = $in ? @fopen($to, 'wb') : false;
        if (! $in || ! $out) {
            throw new \RuntimeException('Could not copy the slide from Drive for tiling.');
        }
        $run && $this->mark($run, 'fetching', 'Copying the slide from storage', 0, $size ?: null);
        $copied = 0;
        $last = microtime(true);
        try {
            while (! feof($in)) {
                $chunk = fread($in, 8 << 20);
                if ($chunk === false || ($chunk !== '' && fwrite($out, $chunk) !== strlen($chunk))) {
                    throw new \RuntimeException('Could not copy the slide from Drive for tiling.');
                }
                $copied += strlen($chunk);
                if ($run && microtime(true) - $last >= 2) {
                    $last = microtime(true);
                    $this->mark($run, 'fetching', "Copying the slide from storage — {$mb($copied)} of {$mb($size)} MB",
                        $copied, $size ?: null);
                }
            }
        } finally {
            fclose($in);
            fclose($out);
        }
    }

    /**
     * Record where a run is, for the page: the step, how far through it, and
     * when each step began. One small file beside the run's other records;
     * tiling and preparation write their own counts to progress_py.json.
     */
    public function mark(V2Diagnosis $run, string $step, ?string $detail = null,
                         ?int $done = null, ?int $total = null, ?float $frac = null): void
    {
        $dir = $this->runDir($run);
        File::ensureDirectoryExists($dir);
        $file = "{$dir}/progress.json";
        $started = $this->readJson($file)['started'] ?? [];
        $started[$step] ??= time();
        $p = ['step' => $step, 'detail' => $detail, 'done' => $done, 'total' => $total,
              'frac' => $frac, 'updated' => time(), 'started' => $started];
        @file_put_contents("{$file}.tmp", json_encode($p, JSON_UNESCAPED_UNICODE));
        @rename("{$file}.tmp", $file);
    }

    /**
     * For a run on a slide prepared before it began: how long fetching,
     * tiling and preparing took when the slide was prepared. Null when the
     * run prepared the slide itself, or no record says otherwise. Runs from
     * before prepared.json existed fall back to the cache entry, while its
     * build is older than the run.
     */
    private function preparedEarlier(V2Diagnosis $run): ?array
    {
        $meta = $this->readJson($this->runDir($run) . '/prepared.json')
            ?: $this->readJson($this->preparedDir($this->preparedKey($run)) . '/meta.json');
        $began = $run->started_at?->timestamp;
        if (! $began || ! isset($meta['built_at']) || (int) $meta['built_at'] >= $began) {
            return null;
        }
        $s = (array) ($meta['seconds'] ?? []);
        return ['fetching' => $s['fetch'] ?? null, 'tiling' => $s['tile'] ?? null, 'preparing' => $s['prepare'] ?? null];
    }

    private function readJson(string $file): array
    {
        return is_file($file) ? (json_decode((string) @file_get_contents($file), true) ?: []) : [];
    }

    /**
     * The steps of a run as the page shows them, in order: label, its share
     * of the whole in percent (from, to), a short name for the workflow bar,
     * and what happens in it.
     */
    public const STEPS = [
        'queued'     => ['Waiting in the analysis queue', 0, 2, 'Queue',
                         'The run waits for a free analysis worker.'],
        'fetching'   => ['Fetching the slide from storage', 2, 8, 'Fetch slide',
                         'The slide file is copied from storage to the analysis server.'],
        'tiling'     => ['Cutting the whole slide into tiles', 8, 25, 'Tile slide',
                         'The tissue is found and every part of it that holds tissue is cut into tiles at one fixed magnification.'],
        'preparing'  => ['Preparing the tiles for the AI model', 25, 35, 'Prepare',
                         'Contact sheets, an overview, a coverage map and a nuclear-density measure are built from the tiles.'],
        'survey'     => ['AI model surveying the whole slide', 35, 62, 'Survey',
                         'The AI model reads every tile on the contact sheets and scores each one.'],
        'detail'     => ['AI model examining key tiles at full resolution', 62, 82, 'Examine',
                         'Tiles that matter for the diagnosis are opened at full resolution and measured.'],
        'report'     => ['Receiving the diagnosis from the AI analysis model', 82, 90, 'Report',
                         'The AI model writes its diagnosis, regions and tile scores, and checks them against the required format.'],
        'finalising' => ['Checking the result and mapping it onto the slide', 90, 99, 'Map result',
                         'The answer is validated, converted to slide coordinates, and the tumour mask and heatmap are drawn.'],
    ];

    /** The steps for the page's workflow bar: key, label, short name, explanation. */
    public static function stepMeta(): array
    {
        return array_map(fn ($k) => ['key' => $k, 'label' => self::STEPS[$k][0],
            'short' => self::STEPS[$k][3], 'hint' => self::STEPS[$k][4]], array_keys(self::STEPS));
    }

    /** The step a run status stands for, refined by the step last marked. */
    private function stepOf(string $status, ?string $marked): ?string
    {
        return match ($status) {
            'queued'        => 'queued',
            'waiting_slide' => 'fetching',
            // Parked on the usage limit: the slide is already tiled and
            // prepared, and the analysis is what it waits to start.
            'waiting_quota' => 'survey',
            'tiling'        => in_array($marked, ['fetching', 'tiling'], true) ? $marked : 'tiling',
            'preparing'     => 'preparing',
            'analysing'     => in_array($marked, ['survey', 'detail', 'report'], true) ? $marked : 'survey',
            'finalising'    => 'finalising',
            default         => null,
        };
    }

    /**
     * A run's progress for the page: the overall percentage, the step being
     * worked on and what exactly is happening in it, and every step with its
     * state and how long it took.
     */
    public function progress(V2Diagnosis $run): array
    {
        $dir = $this->runDir($run);
        $p = $this->readJson("{$dir}/progress.json");
        $marked = $p['step'] ?? null;
        $status = $run->status;

        // When each step began: from the progress file where it has it,
        // otherwise from the stage log (runs begun before the file existed).
        // A run re-run in place keeps its old log, so only this attempt's
        // part counts: from the last time it was queued.
        $started = array_map('intval', $p['started'] ?? []);
        $events = $run->events ?? [];
        $from = 0;
        foreach ($events as $i => $e) {
            if (($e['status'] ?? null) === 'queued') {
                $from = $i;
            }
        }
        $lastRunning = null;
        foreach (array_slice($events, $from) as $e) {
            if ($k = $this->stepOf((string) ($e['status'] ?? ''), null)) {
                $started[$k] ??= strtotime((string) $e['at']) ?: null;
                $lastRunning = (string) $e['status'];
            }
        }
        $started['queued'] ??= $run->created_at?->timestamp;
        $waiting = in_array($status, ['waiting_slide', 'waiting_quota'], true);
        $earlier = $this->preparedEarlier($run);

        $current = match ($status) {
            'completed' => 'finalising',
            'failed'    => isset(self::STEPS[$marked]) ? $marked : $this->stepOf((string) $lastRunning, null),
            default     => $this->stepOf((string) $status, $marked),
        } ?? 'queued';

        $detail = $done = $total = $frac = null;
        if ($marked === $current) {
            [$detail, $done, $total, $frac] = [$p['detail'] ?? null, $p['done'] ?? null, $p['total'] ?? null, $p['frac'] ?? null];
        }
        if (in_array($current, ['tiling', 'preparing'], true)) {
            $py = $this->readJson("{$dir}/progress_py.json");
            if (($py['phase'] ?? null) === ($current === 'tiling' ? 'tile' : 'prepare')) {
                [$detail, $done, $total, $frac] = [$py['detail'] ?? $detail, $py['done'] ?? null, $py['total'] ?? null, null];
            }
        }
        if ($frac === null && $total) {
            $frac = min(1, $done / $total);
        } elseif ($frac === null && $current === 'detail' && $done) {
            $frac = min(0.95, $done / 45);       // a large slide opens about 30-60 tiles
        }
        if ($waiting) {
            // What it waits for, and until when; no count from before it stopped.
            [$detail, $done, $total, $frac] = [$run->stage_message ?: $detail, null, null, null];
        }

        [, $lo, $hi] = self::STEPS[$current];
        $percent = $status === 'completed' ? 100 : (int) floor($lo + ($hi - $lo) * max(0, min(1, (float) $frac)));

        $keys = array_keys(self::STEPS);
        $at = array_search($current, $keys, true);
        $steps = [];
        foreach ($keys as $i => $k) {
            $state = match (true) {
                $status === 'completed' || $i < $at => 'done',
                $i === $at => $status === 'failed' ? 'failed' : ($waiting ? 'waiting' : 'active'),
                default => 'pending',
            };
            // A finished step lasted until the next step that has a start time.
            $until = null;
            foreach (array_slice($keys, $i + 1) as $next) {
                if (isset($started[$next])) {
                    $until = $started[$next];
                    break;
                }
            }
            $until ??= $status === 'completed' ? $run->finished_at?->timestamp : null;
            $reused = $earlier !== null && array_key_exists($k, $earlier) && $state === 'done';
            $steps[] = [
                'key' => $k, 'label' => self::STEPS[$k][0], 'state' => $state,
                'seconds' => $state === 'done' && isset($started[$k]) && $until ? max(0, $until - $started[$k]) : null,
                // Done before this run, when the slide was prepared in advance,
                // and how long it took then.
                'reused' => $reused,
                'earlier' => $reused && $earlier[$k] !== null ? (int) round($earlier[$k]) : null,
            ];
        }

        return [
            'status'  => $status,
            'waiting' => $waiting,
            'percent' => $percent,
            'step'    => $current,
            'index'   => $at,
            'count'   => count($keys),
            'label'   => self::STEPS[$current][0],
            'detail'  => V2Diagnosis::publicMessage($detail),
            'done'    => $done,
            'total'   => $total,
            'frac'    => $frac,
            'since'   => $started[$current] ?? null,
            // From when a worker took it up; before that, from when it was queued.
            'began'   => $run->started_at?->timestamp ?? $started['queued'],
            'finished' => in_array($status, ['completed', 'failed'], true) ? $run->finished_at?->timestamp : null,
            'now'     => time(),
            'steps'   => $steps,
        ];
    }

    /**
     * The part of progress() the results list needs for one running row:
     * where it is, and each step's state — without the per-step durations.
     */
    public function brief(V2Diagnosis $run): array
    {
        $p = $this->progress($run);
        return Arr::only($p, ['status', 'waiting', 'percent', 'step', 'index', 'count', 'detail', 'frac', 'since', 'now'])
            + ['states' => array_column($p['steps'], 'state')];
    }

    public function finalize(V2Diagnosis $run): array
    {
        $dir = $this->runDir($run);
        $args = ["{$dir}/tools/v2_tools.py", 'finalize', $dir];
        $sam = config('v2_diagnose.sam');
        if (! empty($sam['checkpoint'])) {
            array_push($args, '--sam-ckpt', $sam['checkpoint'],
                '--sam-model', $sam['model'], '--sam-device', $sam['device']);
        }
        // finalize exits 1 with {"ok":false,"errors":[...]} on a bad result;
        // that is an answer, not a crash, so it is returned rather than thrown.
        return $this->python($args, 3600, allowFailure: true);
    }

    /**
     * Build the viewer files (view.json, heat.json) and the display check from
     * final.json — for runs finished before those files existed. Uses the
     * copy of the tools in the scripts folder, so an old run gets the current
     * export rather than the version it was analysed with.
     */
    public function export(V2Diagnosis $run): array
    {
        return $this->python([base_path('scripts/v2_tools.py'), 'export', $this->runDir($run)], 600);
    }

    /**
     * The files the run page draws from — view.json, heat.json, view_meta.json
     * and the gzip copies it serves — built from final.json. A run builds them
     * as it finishes; until 2026-12-07 every run left them to the first view of
     * its page, which then waited seconds on a large final.json (run #174: 5 s,
     * 155 runs still unbuilt). Older runs: `php artisan v2:viewer-files`.
     * view_meta.json is written last, so its date stands for all three.
     * Returns true when the files were (re)built.
     */
    /** The answers whose type the second reading checks: the breast carcinomas where ductal and lobular are confused. */
    public const TYPE_CHECKED = ['IDC', 'ILC', 'MIXED'];

    public function needsTypeCheck(?string $code): bool
    {
        return (bool) config('v2_diagnose.type_check.enabled', true)
            && in_array(strtoupper((string) $code), self::TYPE_CHECKED, true);
    }

    /** Confirmed only when the two readings give the same type. */
    public static function typeStatus(string $first, string $second): string
    {
        $second = strtoupper($second);
        return match (true) {
            $second === 'UNDETERMINED' => 'undetermined',
            $second === strtoupper($first) => 'confirmed',
            default => 'disputed',
        };
    }

    /**
     * The verdict of independent readers on the first reading's type, fixed
     * before it was measured (2026-12-07): confirmed when at least two give
     * the first reading's type and none gives another (UNDETERMINED is no vote
     * either way); disputed when at least two give the same other type;
     * undetermined otherwise. Returns [status, the type given most (the first
     * reading's on a tie), agreeing readers, voting readers].
     */
    public static function typeVotes(string $first, array $types): array
    {
        $first = strtoupper($first);
        $types = array_values(array_map('strtoupper', $types));
        $agree = count(array_filter($types, fn ($t) => $t === $first));
        $other = array_count_values(array_filter($types, fn ($t) => $t !== $first && $t !== 'UNDETERMINED'));
        $status = match (true) {
            $agree >= 2 && ! $other => 'confirmed',
            $other && max($other) >= 2 => 'disputed',
            default => 'undetermined',
        };
        $counts = array_count_values($types);
        arsort($counts);
        $top = (string) array_key_first($counts);
        return [$status, $agree >= ($counts[$top] ?? 0) ? $first : $top, $agree, count($types)];
    }

    /**
     * Independent readings of the tumour type. Fresh sessions — no resume, no
     * project memory — each in its own folder with only its own places of the
     * invasive tumour (cut by the tool across the tumour the first reading drew,
     * away from what it called in situ or normal), each place at 20x for the
     * architecture and at 40x for the cells, and none told the first answer or
     * another reader's. They run at once. Their tools are Read on their own
     * folder only; every call is recorded, and a read outside it voids the check.
     * Confirmation is their agreement (typeVotes), not a confidence they report:
     * one reader on twelve 40x crops hedged on right answers and its own figure
     * of confidence did not tell right from wrong (2026-12-07).
     * $slide: the slide to cut from when the run's own copy is gone.
     * Returns the record kept as the run's type_check.
     */
    public function typeCheck(V2Diagnosis $run, string $firstCode, ?string $slide = null): array
    {
        $cfg = config('v2_diagnose.type_check');
        $dir = $this->runDir($run);
        $started = microtime(true);
        $cut = $this->cutCrops('typecrops', $dir, $cfg, $slide);
        $tpl = $this->typeCheckTemplate($run);
        [$raw, $model, $cost] = $this->readCrops($cut, $tpl, "{$dir}/typecheck", $run->engine ?? 'claude', $cfg, $run->claude_model);
        $readers = array_map(fn ($r) => ['reader' => $r['name'], 'places' => $r['n']]
            + self::readerAnswer($r['result'], $r['outside'], $r['exit']), $raw);
        return self::typeCheckRecord($firstCode, $readers, $model, $tpl, $started, $cost);
    }

    /**
     * The crops of a check, cut by the tool ($command: typecrops or
     * benigncrops) into the run folder, the places dealt out between the
     * check's readers. $slide: the slide to cut from when the run's own copy
     * is gone. Returns the tool's answer: the readers' folders and sites, and
     * the crops' size and resolutions.
     */
    public function cutCrops(string $command, string $dir, array $cfg, ?string $slide = null): array
    {
        $args = [base_path('scripts/v2_tools.py'), $command, $dir, (string) $cfg['places'],
                 '--readers', (string) $cfg['readers']];
        if ($slide) {
            array_push($args, '--slide', $slide);
        }
        return $this->python($args, 1800);
    }

    /**
     * Independent readers of crops a tool cut (typecrops, benigncrops): each a
     * fresh session in its own folder under $root with only its own places,
     * none told the first answer or another reader's, all at once. Every call
     * a reader makes is recorded in its folder; a read outside it (Claude) or
     * any tool, command or file change at all (Codex, whose images come with
     * the prompt and whose sandbox is read-only) marks it as outside.
     * $cfg: the check's timeout and, for Claude, its budget.
     * Returns [[name, n, result, outside, exit] for each reader, model, cost].
     */
    private function readCrops(array $cut, string $tpl, string $root, string $engine, array $cfg, ?string $selectedModel): array
    {
        $fill = fn (int $n) => strtr($tpl, ['{{N}}' => (string) $n, '{{LAST}}' => sprintf('%02d', $n), '{{PX}}' => (string) $cut['px'],
            '{{CTX_MPP}}' => (string) $cut['ctx_mpp'], '{{CTX_UM}}' => (string) round($cut['px'] * $cut['ctx_mpp']),
            '{{HI_MPP}}' => (string) $cut['hi_mpp'], '{{HI_UM}}' => (string) round($cut['px'] * $cut['hi_mpp'])]);

        if ($engine === 'gemini') {
            $out = [];
            foreach ($cut['readers'] as $r) {
                $n = count($r['sites']);
                $result = app(GeminiCli::class)->read("{$root}/{$r['folder']}", $fill($n), $cfg['timeout'], model: $selectedModel);
                $out[] = ['name' => $r['folder'], 'n' => $n, 'result' => $result, 'outside' => false, 'exit' => 0];
            }
            return [$out, $selectedModel ?: config('v2_diagnose.gemini.model'), 0.0];
        }
        if ($engine === 'codex') {
            $cc = config('v2_diagnose.codex');
            $model = (string) ($cc['model'] ?: 'codex');
            $procs = [];
            foreach ($cut['readers'] as $r) {
                $folder = "{$root}/{$r['folder']}";
                $n = count($r['sites']);
                $prompt = "The images named below are attached to this message, in the order of their names; "
                    . "read them there. Use no tool, command or file.\n\n" . $fill($n);
                $cmd = $this->codexCommand(null, $cc['model'] ?: null);
                // Nothing to write: the answer is the reply.
                $cmd = array_map(fn ($a) => $a === 'sandbox_mode="workspace-write"' ? 'sandbox_mode="read-only"' : $a, $cmd);
                $images = glob("{$folder}/site_*.jpg") ?: [];
                sort($images);
                $stdin = array_pop($cmd);   // "-"
                foreach ($images as $img) {
                    array_push($cmd, '-i', $img);
                }
                // After a repeatable -i, "--" ends the options before the stdin marker.
                array_push($cmd, '--', $stdin);
                $process = new Process($cmd, $folder, $this->codexEnv(), $prompt, (float) $cfg['timeout']);
                $process->start();
                $procs[$r['folder']] = [$process, $folder, $n];
            }
            $out = [];
            foreach ($procs as $name => [$process, $folder, $n]) {
                $process->wait();
                [$calls, $result, $outside] = self::readCodexTypeCheckStream((string) $process->getOutput());
                file_put_contents("{$folder}/tool_calls.jsonl", implode('', array_map(
                    fn ($c) => json_encode($c, JSON_UNESCAPED_SLASHES) . "\n", $calls)));
                file_put_contents("{$folder}/codex_call.json", json_encode([
                    'at' => now()->toDateTimeString(), 'exit' => $process->getExitCode(), 'model' => $model,
                    'result' => $result, 'stderr' => mb_substr(trim($process->getErrorOutput()), -4000),
                ], JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT));
                $out[] = ['name' => $name, 'n' => $n, 'result' => $result, 'outside' => $outside, 'exit' => $process->getExitCode()];
            }
            return [$out, $model, 0.0];
        }

        // Always the configured model: the check is the platform's, whatever model a comparison run used.
        $cc = config('v2_diagnose.claude');
        $model = $cc['model'];
        $cmd = [$cc['binary'], '-p', '--output-format', 'stream-json', '--verbose', '--model', $model];
        if (! empty($cc['fast_mode'])) {
            array_push($cmd, '--settings', '{"fastMode":true}');
        }
        array_push($cmd, '--max-budget-usd', (string) $cfg['max_budget_usd'], '--restricted', '--strict-mcp-config',
            '--permission-mode', 'dontAsk', '--tools', 'Read', '--allowedTools', 'Read(./**)',
            '--disallowedTools', 'WebFetch', 'WebSearch');
        $env = ['CLAUDE_CODE_DISABLE_NONESSENTIAL_TRAFFIC' => '1', 'V2_SANDBOX' => '1'];
        if (! empty($cc['home'])) {
            $env['HOME'] = $cc['home'];
        }

        $procs = [];
        foreach ($cut['readers'] as $r) {
            $folder = "{$root}/{$r['folder']}";
            $n = count($r['sites']);
            $process = new Process($cmd, $folder, $env, $fill($n), (float) $cfg['timeout']);
            $process->start();
            $procs[$r['folder']] = [$process, $folder, $n];
        }

        $out = [];
        $cost = 0.0;
        foreach ($procs as $name => [$process, $folder, $n]) {
            $process->wait();
            // Readers start together, so one may find the sign-in being renewed by another.
            for ($try = 1; $try <= self::LOGIN_RETRIES
                && self::loginBusy($process->getOutput() . "\n" . $process->getErrorOutput()); $try++) {
                $this->loginPause($try);
                $process = $process->restart();
                $process->wait();
            }
            [$calls, $result, $outside] = self::readTypeCheckStream((string) $process->getOutput(), $folder);
            file_put_contents("{$folder}/tool_calls.jsonl", implode('', array_map(
                fn ($c) => json_encode($c, JSON_UNESCAPED_SLASHES) . "\n", $calls)));
            file_put_contents("{$folder}/claude_call.json", json_encode([
                'at' => now()->toDateTimeString(), 'exit' => $process->getExitCode(), 'model' => $model,
                'result' => $result, 'stderr' => mb_substr(trim($process->getErrorOutput()), -4000),
            ], JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT));
            $cost += (float) ($result['total_cost_usd'] ?? 0);
            $out[] = ['name' => $name, 'n' => $n, 'result' => $result, 'outside' => $outside, 'exit' => $process->getExitCode()];
        }
        return [$out, $model, $cost];
    }

    /** What a type check's readers amount to: the record kept as the run's type_check. */
    private static function typeCheckRecord(string $firstCode, array $readers, string $model, string $tpl,
                                            float $started, float $cost): array
    {
        $places = array_sum(array_column($readers, 'places'));
        $record = ['first' => strtoupper($firstCode), 'rule' => 'votes', 'readers' => $readers, 'places' => $places,
                   'crops' => 2 * $places, 'model' => $model, 'prompt_version' => substr(sha1($tpl), 0, 10),
                   'at' => now()->toDateTimeString(), 'seconds' => (int) round(microtime(true) - $started),
                   'cost_usd' => round($cost, 4)];
        if (array_filter($readers, fn ($r) => $r['status'] === 'void')) {
            return $record + ['status' => 'void', 'reason' => 'a reader reached outside its folder; the check is not used'];
        }
        $types = array_column(array_filter($readers, fn ($r) => $r['status'] === 'ok'), 'type');
        if (count($types) < 2) {
            return $record + ['status' => 'not_run', 'reason' => 'fewer than two readers answered: '
                . implode(' | ', array_column($readers, 'reason'))];
        }
        [$status, $second, $agree, $voting] = self::typeVotes($firstCode, $types);
        return $record + ['status' => $status, 'second' => $second, 'votes' => array_count_values($types),
                          'agree' => $agree, 'voting' => $voting,
                          // The share of readers that agreed — a count, not a figure a model gave.
                          'confidence' => round($agree / $voting, 2),
                          'reason' => mb_substr(implode(' · ', array_map(fn ($r) => ($r['type'] ?? $r['status']) . ': '
                              . ($r['reason'] ?? ''), $readers)), 0, 900)];
    }


    /**
     * A Codex type-check reader's stream: its tool calls (every one counts as
     * outside: the images came with the prompt), and its answer in the shape
     * readerAnswer() reads. Returns [calls, result or null, outside].
     */
    public static function readCodexTypeCheckStream(string $output): array
    {
        $calls = [];
        $text = null;
        $error = null;
        $started = false;
        foreach (preg_split('/\r?\n/', $output) as $line) {
            $e = json_decode($line, true);
            if (! is_array($e)) {
                continue;
            }
            $type = $e['type'] ?? null;
            if ($type === 'thread.started') {
                $started = true;
            } elseif ($type === 'turn.failed') {
                $error = (string) ($e['error']['message'] ?? 'the turn failed');
            } elseif ($type === 'error') {
                $error = (string) ($e['message'] ?? 'stream error');
            } elseif ($type === 'item.completed') {
                $item = (array) ($e['item'] ?? []);
                if (($item['type'] ?? null) === 'agent_message') {
                    $text = (string) ($item['text'] ?? '');
                }
                foreach (self::codexToolCalls($item) as [$tool, $in]) {
                    $calls[] = ['tool' => $tool, 'input' => $in, 'inside' => false];
                }
            }
        }
        $result = ! $started && $error === null ? null
            : ['result' => $error ?? (string) $text, 'is_error' => $error !== null, 'total_cost_usd' => 0];
        return [$calls, $result, $calls !== []];
    }

    /** One reader's answer from its result line. */
    private static function readerAnswer(?array $result, bool $outside, ?int $exit): array
    {
        if ($outside) {
            return ['status' => 'void', 'reason' => 'read outside its folder'];
        }
        if (! $result || ! empty($result['is_error'])) {
            return ['status' => 'not_run', 'reason' => mb_substr((string) ($result['result'] ?? 'no result') . " (exit {$exit})", 0, 200)];
        }
        $answer = preg_match('/\{.*\}/s', (string) ($result['result'] ?? ''), $m) ? json_decode($m[0], true) : null;
        $type = strtoupper((string) ($answer['type'] ?? ''));
        if (! in_array($type, ['IDC', 'ILC', 'MIXED', 'UNDETERMINED'], true)) {
            return ['status' => 'not_run', 'reason' => 'no usable type: ' . mb_substr((string) ($result['result'] ?? ''), 0, 160)];
        }
        return ['status' => 'ok', 'type' => $type,
                'confidence' => is_numeric($answer['confidence'] ?? null) ? (float) $answer['confidence'] : null,
                'lumen_sites' => array_values((array) ($answer['lumen_sites'] ?? [])),
                'lobular_sites' => array_values((array) ($answer['lobular_sites'] ?? [])),
                'tumour_sites' => is_numeric($answer['tumour_sites'] ?? null) ? (int) $answer['tumour_sites'] : null,
                'reason' => mb_substr((string) ($answer['reason'] ?? ''), 0, 300),
                'cost_usd' => round((float) ($result['total_cost_usd'] ?? 0), 4)];
    }

    /**
     * The type check's stream: every tool call (and whether it stayed inside
     * the folder), and the result line. Any call that is not a Read of a file
     * inside the folder counts as outside, which voids the check.
     * Returns [calls, result line or null, outside].
     */
    public static function readTypeCheckStream(string $output, string $folder): array
    {
        $calls = [];
        $result = null;
        $root = realpath($folder);
        $outside = false;
        foreach (preg_split('/\r?\n/', $output) as $line) {
            $e = json_decode($line, true);
            if (! is_array($e)) {
                continue;
            }
            if (($e['type'] ?? null) === 'result') {
                $result = $e;
            }
            foreach ((array) ($e['message']['content'] ?? []) as $c) {
                if (($c['type'] ?? null) !== 'tool_use') {
                    continue;
                }
                $path = (string) ($c['input']['file_path'] ?? $c['input']['path'] ?? '');
                if ($path !== '' && ! preg_match('#^(/|[A-Za-z]:[\\\\/])#', $path)) {
                    $path = "{$folder}/{$path}";
                }
                // A path that climbs ("..") is outside whether or not its target exists:
                // realpath() of a missing file fails and would leave the climb unresolved.
                $climbs = (bool) preg_match('#(^|[\\\\/])\.\.([\\\\/]|$)#', $path);
                $real = $path !== '' ? (realpath($path) ?: $path) : '';
                $inside = ($c['name'] ?? '') === 'Read' && $root && ! $climbs
                    && str_starts_with(str_replace('\\', '/', $real), str_replace('\\', '/', $root) . '/');
                $outside = $outside || ! $inside;
                $calls[] = ['tool' => $c['name'] ?? null, 'input' => $c['input'] ?? null, 'inside' => $inside];
            }
        }
        return [$calls, $result, $outside];
    }

    /**
     * What a type check amounts to. Agreement is a confirmation only when the
     * second reading was at least type_check.min_confidence sure; below it the
     * type is not confirmed ("low_confidence"). Worked out when read, so the
     * threshold can change without checking a run again.
     */
    public static function typeOutcome(?array $tc): ?string
    {
        $status = $tc['status'] ?? null;
        // A check by several readers is judged by their votes (typeVotes); the
        // threshold is for the single-reader checks made before it.
        if ($status === 'confirmed' && ! isset($tc['votes'])
            && (float) ($tc['confidence'] ?? 0) < (float) config('v2_diagnose.type_check.min_confidence', 0.70)) {
            return 'low_confidence';
        }
        return $status;
    }

    /** "IDC 2 · ILC 1" for a vote record, the single reader's type otherwise. */
    public static function typeVotesText(?array $tc): string
    {
        if (empty($tc['votes'])) {
            return (string) ($tc['second'] ?? '?');
        }
        $v = $tc['votes'];
        arsort($v);
        return implode(' · ', array_map(fn ($t, $n) => "{$t} {$n}", array_keys($v), $v));
    }

    /** The line a run whose type was not confirmed carries among its warnings. */
    public static function typeWarning(array $tc): ?string
    {
        $tc += ['crops' => '?', 'first' => '?', 'second' => '?'];
        if (isset($tc['votes'])) {
            return in_array($tc['status'] ?? null, ['disputed', 'undetermined'], true)
                ? 'Type not confirmed: ' . count($tc['readers'] ?? []) . ' independent readings of '
                  . ($tc['places'] ?? '?') . ' places of the invasive tumour (20x and 40x) gave ' . self::typeVotesText($tc)
                  . "; the first reading gave {$tc['first']}. E-cadherin is needed to settle ductal versus lobular."
                : null;
        }
        return match (self::typeOutcome($tc)) {
            'low_confidence' => "Type not confirmed: a second, independent reading of {$tc['crops']} 40x crops also gave "
                . "{$tc['second']}, but only at {$tc['confidence']}. E-cadherin is needed to settle ductal versus lobular.",
            'disputed' => "Type not confirmed: a second, independent reading of {$tc['crops']} 40x crops of the invasive "
                . "tumour gave {$tc['second']}" . (isset($tc['confidence']) ? " ({$tc['confidence']})" : '')
                . ", not {$tc['first']}. E-cadherin is needed to settle ductal versus lobular.",
            'undetermined' => "Type not confirmed: a second, independent reading of {$tc['crops']} 40x crops could not "
                . "decide between ductal and lobular. E-cadherin is needed.",
            default => null,
        };
    }

    /**
     * The answers that say the slide is benign: what the benign check reads
     * again. Atypia, NONDX and SUSP already leave the case open; phyllodes is
     * a question of stroma, not of the epithelium the check looks at.
     */
    public const BENIGN_CHECKED = ['BENIGN', 'NORMAL', 'FA', 'SA', 'PAP', 'UDH', 'FCC', 'ADENOSIS', 'PASH', 'FIBROCYSTIC'];

    /** A benign answer on a run of an organ and engine the check is switched on for (config benign_check). */
    public function needsBenignCheck(V2Diagnosis $run, ?string $code): bool
    {
        $cfg = (array) config('v2_diagnose.benign_check', []);
        return (bool) ($cfg['enabled'] ?? false)
            && in_array($run->engine ?? 'claude', (array) ($cfg['engines'] ?? []), true)
            && in_array(strtolower((string) $run->organ), array_map('strtolower', (array) ($cfg['organs'] ?? [])), true)
            && in_array(strtoupper((string) $code), self::BENIGN_CHECKED, true);
    }

    /**
     * Independent readings of whether the most cellular places of the slide
     * are shown to be benign, after a benign first answer. The places are the
     * tool's (benigncrops: the densest large nuclei, spread over the whole
     * slide), each at 20x and 40x, dealt out to readers that are not told the
     * first answer; the first reading itself is never changed. Written after
     * the breast-benign-guard skill (2026-12-18): told inside the reading, the
     * guard turned an invasive carcinoma into SUSP; here nothing reaches the
     * reading, and only a benign answer is ever checked.
     * $slide: the slide to cut from when the run's own copy is gone.
     * $engine: whose readers (codex, claude); the run's own engine by default.
     * Returns the record kept as the run's benign_check.
     */
    public function benignCheck(V2Diagnosis $run, string $firstCode, ?string $slide = null, ?string $engine = null): array
    {
        $cfg = (array) config('v2_diagnose.benign_check');
        $dir = $this->runDir($run);
        $started = microtime(true);
        $cut = $this->cutCrops('benigncrops', $dir, $cfg, $slide);
        $tpl = (string) file_get_contents(resource_path('prompts/v2_benign_check.md'));
        $engine ??= $run->engine ?? 'claude';
        [$raw, $model, $cost] = $this->readCrops($cut, $tpl, "{$dir}/benigncheck", $engine, $cfg, $run->claude_model);
        $readers = array_map(fn ($r) => ['reader' => $r['name'], 'places' => $r['n']]
            + self::benignReaderAnswer($r['result'], $r['outside'], $r['exit']), $raw);
        return self::benignCheckRecord($firstCode, $readers, $model, $tpl, $started, $cost) + ['engine' => $engine];
    }

    /**
     * The benign check's rule, fixed before it was measured (2026-12-18), the
     * same shape as typeVotes: confirmed when at least two readers find the
     * places benign (BENIGN, or NO_LESION: no epithelium among them) and none
     * finds otherwise; disputed when at least two find NOT_SHOWN or CARCINOMA;
     * undetermined otherwise. Only "confirmed" lets the benign answer stand.
     */
    public static function benignVotes(array $verdicts): string
    {
        $v = array_map('strtoupper', $verdicts);
        $benign = count(array_filter($v, fn ($x) => in_array($x, ['BENIGN', 'NO_LESION'], true)));
        $against = count(array_filter($v, fn ($x) => in_array($x, ['NOT_SHOWN', 'CARCINOMA'], true)));
        return match (true) {
            $benign >= 2 && $against === 0 => 'confirmed',
            $against >= 2 => 'disputed',
            default => 'undetermined',
        };
    }

    /** What a benign check's readers amount to: the record kept as the run's benign_check. */
    private static function benignCheckRecord(string $firstCode, array $readers, string $model, string $tpl,
                                              float $started, float $cost): array
    {
        $places = array_sum(array_column($readers, 'places'));
        $record = ['first' => strtoupper($firstCode), 'rule' => 'votes', 'readers' => $readers, 'places' => $places,
                   'crops' => 2 * $places, 'model' => $model, 'prompt_version' => substr(sha1($tpl), 0, 10),
                   'at' => now()->toDateTimeString(), 'seconds' => (int) round(microtime(true) - $started),
                   'cost_usd' => round($cost, 4)];
        if (array_filter($readers, fn ($r) => $r['status'] === 'void')) {
            return $record + ['status' => 'void', 'reason' => 'a reader reached outside its folder; the check is not used'];
        }
        $verdicts = array_column(array_filter($readers, fn ($r) => $r['status'] === 'ok'), 'verdict');
        if (count($verdicts) < 2) {
            return $record + ['status' => 'not_run', 'reason' => 'fewer than two readers answered: '
                . implode(' | ', array_column($readers, 'reason'))];
        }
        return $record + ['status' => self::benignVotes($verdicts), 'votes' => array_count_values($verdicts),
                          'reason' => mb_substr(implode(' · ', array_map(fn ($r) => ($r['verdict'] ?? $r['status']) . ': '
                              . ($r['reason'] ?? ''), $readers)), 0, 900)];
    }

    /** One benign-check reader's answer from its result line. */
    private static function benignReaderAnswer(?array $result, bool $outside, ?int $exit): array
    {
        if ($outside) {
            return ['status' => 'void', 'reason' => 'read outside its folder'];
        }
        if (! $result || ! empty($result['is_error'])) {
            return ['status' => 'not_run', 'reason' => mb_substr((string) ($result['result'] ?? 'no result') . " (exit {$exit})", 0, 200)];
        }
        $answer = preg_match('/\{.*\}/s', (string) ($result['result'] ?? ''), $m) ? json_decode($m[0], true) : null;
        $verdict = strtoupper((string) ($answer['verdict'] ?? ''));
        if (! in_array($verdict, ['BENIGN', 'NOT_SHOWN', 'CARCINOMA', 'NO_LESION'], true)) {
            return ['status' => 'not_run', 'reason' => 'no usable verdict: ' . mb_substr((string) ($result['result'] ?? ''), 0, 160)];
        }
        $sites = fn ($k) => array_values(array_filter(array_map('strval', (array) ($answer[$k] ?? []))));
        return ['status' => 'ok', 'verdict' => $verdict,
                'benign_sites' => $sites('benign_sites'), 'unshown_sites' => $sites('unshown_sites'),
                'carcinoma_sites' => $sites('carcinoma_sites'),
                'reason' => mb_substr((string) ($answer['reason'] ?? ''), 0, 300),
                'cost_usd' => round((float) ($result['total_cost_usd'] ?? 0), 4)];
    }

    /** What a benign check amounts to: confirmed, disputed, undetermined, not_run, void, or null without one. */
    public static function benignOutcome(?array $bc): ?string
    {
        return $bc['status'] ?? null;
    }

    /** Whether a benign check leaves the benign answer unconfirmed. */
    public static function benignOpen(?array $bc): bool
    {
        return in_array(self::benignOutcome($bc), ['disputed', 'undetermined'], true);
    }

    /** "BENIGN 2 · NOT_SHOWN 1" for a benign check's votes. */
    public static function benignVotesText(?array $bc): string
    {
        $v = (array) ($bc['votes'] ?? []);
        arsort($v);
        return implode(' · ', array_map(fn ($t, $n) => "{$t} {$n}", array_keys($v), $v));
    }

    /** The line a run whose benign answer was not confirmed carries among its warnings. */
    public static function benignWarning(array $bc): ?string
    {
        return self::benignOpen($bc)
            ? 'Benign not confirmed: ' . count($bc['readers'] ?? []) . ' independent readings of ' . ($bc['places'] ?? '?')
              . ' of the most cellular places (20x and 40x) gave ' . self::benignVotesText($bc) . '; the first reading gave '
              . ($bc['first'] ?? '?') . '. A myoepithelial stain (p63, SMMHC or calponin) with CK5/6 is needed before it is called benign.'
            : null;
    }

    /** The line every run with a stain note carries among its warnings. */
    public const STAIN_NOTE_WARNING = 'Papillary lesion: a myoepithelial stain (p63 or SMMHC) with CK5/6 is needed before it is '
        . 'called benign, to rule out papillary carcinoma and carcinoma within a papilloma. Added by rule to every papillary '
        . 'answer of this organ, not by the reading.';

    /**
     * The stain note a papillary answer carries, by a fixed rule and no
     * reading (config stain_note): a papillary lesion is called benign only
     * after a myoepithelial stain, as practice asks. Written after two invasive
     * carcinomas were called papilloma (runs #262, #281) and the benign check
     * left open most right benign answers (2026-12-19). Null when the rule
     * does not apply. Returns the record kept as the run's stain_note.
     */
    public function stainNote(V2Diagnosis $run, ?string $code): ?array
    {
        $cfg = (array) config('v2_diagnose.stain_note', []);
        $code = strtoupper((string) $code);
        if (! ($cfg['enabled'] ?? false)
            || ! in_array(strtolower((string) $run->organ), array_map('strtolower', (array) ($cfg['organs'] ?? [])), true)
            || ! in_array($code, array_map('strtoupper', (array) ($cfg['codes'] ?? [])), true)) {
            return null;
        }
        return ['rule' => 'papillary_myoepithelial_stain', 'code' => $code,
                'stains' => 'p63 or SMMHC, with CK5/6', 'at' => now()->toDateTimeString()];
    }

    public function ensureViewerFiles(V2Diagnosis $run): bool
    {
        $dir = $this->runDir($run);
        if (! is_file("{$dir}/final.json")) {
            return false;
        }
        $built = false;
        if (! (is_file("{$dir}/view.json") && is_file("{$dir}/heat.json") && is_file("{$dir}/view_meta.json")
               && filemtime("{$dir}/view_meta.json") >= filemtime("{$dir}/final.json"))) {
            $r = $this->export($run);
            $checks = array_map(fn ($p) => "Display check: {$p}", $r['problems'] ?? []);
            $run->update(['warnings' => array_values(array_unique(array_merge(
                array_filter($run->warnings ?? [], fn ($w) => ! str_starts_with($w, 'Display check:')), $checks)))]);
            $built = true;
        }
        // The page fetches these two gzipped; compressing 3 MB on that request cost it too.
        foreach (['view.json', 'heat.json'] as $name) {
            $file = "{$dir}/{$name}";
            if (is_file($file) && (! is_file("{$file}.gz") || filemtime("{$file}.gz") < filemtime($file))) {
                file_put_contents("{$file}.gz", gzencode((string) file_get_contents($file), 6));
                $built = true;
            }
        }
        return $built;
    }

    /** Drop the stored tiles and the slide copy; keep what Claude saw and what was drawn. */
    public function cleanup(V2Diagnosis $run): void
    {
        $this->dropSlide($run);
        if (config('v2_diagnose.keep_full_patches')) {
            return;
        }
        foreach (glob($this->runDir($run) . '/patches/patch_*') ?: [] as $f) {
            @unlink($f);
        }
    }

    /** Share of the slide's tissue the tiles cover, as measured at tiling. */
    public function coverage(V2Diagnosis $run): ?float
    {
        $t = json_decode((string) @file_get_contents($this->runDir($run) . '/tiling.json'), true);
        return isset($t['coverage']) ? (float) $t['coverage'] : null;
    }

    public function pythonBin(): string
    {
        return (string) config('v2_diagnose.python', 'python3');
    }

    /** Run a Python script and return its last JSON line. */
    private function python(array $args, int $timeout, bool $allowFailure = false, array $env = []): array
    {
        $process = new Process([$this->pythonBin(), ...$args], base_path(),
            ['PYTHONUNBUFFERED' => '1', 'PYTHONIOENCODING' => 'UTF-8'] + $env, null, $timeout);
        $process->run();

        $parsed = null;
        $lines = preg_split('/\r?\n/', trim($process->getOutput())) ?: [];
        for ($i = count($lines) - 1; $i >= 0 && $parsed === null; $i--) {
            $try = json_decode(trim($lines[$i]), true);
            $parsed = is_array($try) ? $try : null;
        }

        if ($parsed !== null && ($process->isSuccessful() || $allowFailure) && ! isset($parsed['error'])) {
            return $parsed;
        }

        $reason = $parsed['error'] ?? mb_substr(trim($process->getErrorOutput()) ?: 'no output', -1500);
        Log::error('[V2Diagnose] python failed', ['args' => $args, 'exit' => $process->getExitCode(),
            'stderr' => mb_substr($process->getErrorOutput(), -4000)]);
        throw new \RuntimeException(basename($args[0]) . ' failed: ' . $reason);
    }
}
