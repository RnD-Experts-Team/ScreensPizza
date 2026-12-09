<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The StationKiosk kit on each station PC, from its heartbeat (POST /kiosk/heartbeat, every 60 s):
 * one row per station, overwritten each time, no history. Its own table, not columns on
 * `stations`: the heartbeat writes every minute, and the public station list reads `stations`.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('station_kits', function (Blueprint $table) {
            $table->unsignedBigInteger('station_id')->primary();
            $table->string('kit_version', 32)->nullable();
            $table->timestamp('last_heartbeat_at')->nullable();
            $table->json('facts')->nullable();
            $table->string('updater_state', 16)->nullable();
            $table->string('updater_note', 500)->nullable();
            $table->timestamps();

            $table->foreign('station_id')->references('id')->on('stations')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('station_kits');
    }
};
