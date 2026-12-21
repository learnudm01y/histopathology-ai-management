<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The independent readings of a benign answer (V2DiagnoseRunner::benignCheck):
 * whether the most cellular places of the slide were shown to be benign, by
 * how many readers, on what.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('v2_diagnoses', function (Blueprint $table) {
            $table->json('benign_check')->nullable()->after('type_check');
        });
    }

    public function down(): void
    {
        Schema::table('v2_diagnoses', function (Blueprint $table) {
            $table->dropColumn('benign_check');
        });
    }
};
