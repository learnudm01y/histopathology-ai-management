<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Per-run settings of an experiment: the prompt variant a comparison run is
 * read with (a file under resources/prompts), and whether its type check runs.
 * Empty for every ordinary run.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('v2_diagnoses', function (Blueprint $table) {
            $table->json('options')->nullable()->after('confirmatory');
        });
    }

    public function down(): void
    {
        Schema::table('v2_diagnoses', function (Blueprint $table) {
            $table->dropColumn('options');
        });
    }
};
