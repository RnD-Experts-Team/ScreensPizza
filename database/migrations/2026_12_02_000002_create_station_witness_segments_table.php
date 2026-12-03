<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What the station itself saw, reported by the station page: connected (online), its page
 * really on screen (display shown|hidden), its speaker really audible in the room (audio
 * heard|silent), its camera (ok|covered). One row per continuous state; the id is made by
 * the browser so a re-send of a still-open segment extends ended_at. A manager's present
 * and talking time is checked against these rows.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('station_witness_segments', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignId('store_id')->constrained('stores')->cascadeOnDelete();
            $table->foreignId('station_id')->constrained('stations')->cascadeOnDelete();
            $table->string('kind', 16);
            $table->string('state', 16)->nullable();
            $table->timestamp('started_at');
            $table->timestamp('ended_at');
            $table->timestamps();

            $table->index(['station_id', 'started_at']);
            $table->index(['store_id', 'started_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('station_witness_segments');
    }
};
