<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Suspected playback: a manager's mic "talked" for a long stretch with almost no gaps, as a
 * song or a recording does and a person speaking does not. A flag for review, with a short
 * clip of the mic; it changes no counted time. The id is made by the manager's page (as
 * screen_usage_segments), so a re-send updates the same flag.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('screen_playback_flags', function (Blueprint $table) {
            $table->char('id', 26)->primary();
            $table->foreignId('store_id')->constrained('stores')->cascadeOnDelete();
            $table->unsignedBigInteger('station_id')->nullable();
            $table->unsignedBigInteger('user_id');
            $table->string('user_name')->nullable();
            $table->dateTime('started_at');
            $table->dateTime('ended_at');
            // Share of the stretch that was quiet, in thousandths (speech: 150 and more; music: near 0).
            $table->unsignedSmallInteger('quiet_permille');
            $table->string('clip_path')->nullable();
            $table->string('clip_mime', 64)->nullable();
            $table->dateTime('clip_at')->nullable();
            $table->timestamps();

            $table->index(['store_id', 'started_at']);
            $table->index(['user_id', 'started_at']);
            $table->index('clip_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('screen_playback_flags');
    }
};
