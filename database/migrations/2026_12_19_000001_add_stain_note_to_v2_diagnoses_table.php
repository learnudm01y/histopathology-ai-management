<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The note a papillary answer carries by a fixed rule, no reading
 * (V2DiagnoseRunner::stainNote): a myoepithelial stain is needed before it
 * is called benign. Kept on the run from the day it was given.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('v2_diagnoses', function (Blueprint $table) {
            $table->json('stain_note')->nullable()->after('benign_check');
        });
    }

    public function down(): void
    {
        Schema::table('v2_diagnoses', function (Blueprint $table) {
            $table->dropColumn('stain_note');
        });
    }
};
