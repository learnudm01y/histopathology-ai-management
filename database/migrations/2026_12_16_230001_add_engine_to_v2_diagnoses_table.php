<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Which agent CLI reads a run's slide: "claude" (V2 Diagnose, every run made
 * before this column) or "codex" (Diagnostic 3). Everything else about a run
 * — tiling, prompt, validation, finalize, viewer — is the same for both.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('v2_diagnoses', function (Blueprint $table) {
            $table->string('engine', 16)->default('claude')->after('origin')->index();
        });
    }

    public function down(): void
    {
        Schema::table('v2_diagnoses', function (Blueprint $table) {
            $table->dropIndex(['engine']);
            $table->dropColumn('engine');
        });
    }
};
