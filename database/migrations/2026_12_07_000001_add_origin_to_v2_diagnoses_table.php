<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Where a V2 Diagnose run came from: this site's own pages ('admin') or the
 * demo portal ('portal'), and the portal's own reference for it (unique, so
 * a repeated request finds the run it already started).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('v2_diagnoses', function (Blueprint $table) {
            $table->string('origin', 20)->default('admin')->after('user_id');
            $table->string('external_ref', 64)->nullable()->after('origin');
            $table->index(['origin', 'created_at'], 'ix_v2_diagnoses_origin_created');
            $table->unique('external_ref', 'uq_v2_diagnoses_external_ref');
        });
    }

    public function down(): void
    {
        Schema::table('v2_diagnoses', function (Blueprint $table) {
            $table->dropUnique('uq_v2_diagnoses_external_ref');
            $table->dropIndex('ix_v2_diagnoses_origin_created');
            $table->dropColumn(['origin', 'external_ref']);
        });
    }
};
