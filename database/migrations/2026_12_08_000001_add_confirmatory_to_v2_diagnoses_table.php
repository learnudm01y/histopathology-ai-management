<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The confirmatory test that settled a run the AI left open (a type it could
 * not confirm, a suspicion it could not call): which test, its result, the
 * final diagnosis it gives, and who entered it when.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('v2_diagnoses', function (Blueprint $table) {
            $table->json('confirmatory')->nullable()->after('type_check');
        });
    }

    public function down(): void
    {
        Schema::table('v2_diagnoses', function (Blueprint $table) {
            $table->dropColumn('confirmatory');
        });
    }
};
