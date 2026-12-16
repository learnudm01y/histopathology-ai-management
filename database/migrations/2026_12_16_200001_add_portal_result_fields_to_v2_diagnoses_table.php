<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What the demo portal's result reports about a run (docs/portal/MODEL_C_CONTRACT.md):
 * its four timings, and the engine, code and prompt versions it was read with,
 * recorded when its analysis starts so a later deployment does not rewrite them.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('v2_diagnoses', function (Blueprint $table) {
            $table->timestamp('received_at')->nullable()->after('finished_at')
                ->comment('when the request for the run was accepted');
            $table->timestamp('processing_started_at')->nullable()->after('received_at')
                ->comment('when a worker first took this attempt up');
            $table->timestamp('processing_finished_at')->nullable()->after('processing_started_at')
                ->comment('when the analysis ended, answered or failed');
            $table->timestamp('result_available_at')->nullable()->after('processing_finished_at')
                ->comment('when the result (or the failure) could be fetched');
            $table->string('engine_version', 64)->nullable()->after('result_available_at');
            $table->string('system_version', 64)->nullable()->after('engine_version');
            $table->string('prompt_version', 32)->nullable()->after('system_version');
        });
    }

    public function down(): void
    {
        Schema::table('v2_diagnoses', function (Blueprint $table) {
            $table->dropColumn(['received_at', 'processing_started_at', 'processing_finished_at',
                                'result_available_at', 'engine_version', 'system_version', 'prompt_version']);
        });
    }
};
