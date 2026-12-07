<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The second, independent reading of a breast carcinoma's type (ductal,
 * lobular or mixed) from 40x crops of its invasive tumour: whether it
 * confirmed the first reading, what it gave, and on what.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('v2_diagnoses', function (Blueprint $table) {
            $table->json('type_check')->nullable()->after('warnings');
        });
    }

    public function down(): void
    {
        Schema::table('v2_diagnoses', function (Blueprint $table) {
            $table->dropColumn('type_check');
        });
    }
};
