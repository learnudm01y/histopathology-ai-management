<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('portal_step_timings', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('diagnosis_id')->index();
            $table->string('step', 48);
            $table->dateTime('started_at',6);
            $table->dateTime('finished_at',6)->nullable();
            $table->unsignedBigInteger('duration_ms')->nullable();
            $table->string('state',16);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('portal_step_timings');
    }
};
