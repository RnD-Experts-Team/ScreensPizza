<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The moment of a manager's latest usage push to a store, on the clock their rows are stored in
 * (ScreenUsageController::store()): the manager's counterpart of stations.last_witness_at.
 * Per store, because the manager's page sends one batch per store, each of which can fail on its
 * own. One row per manager and store, overwritten; no history. The live counter (GET /usage/mine
 * `settled`) counts only up to it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('screen_usage_pushes', function (Blueprint $table) {
            $table->unsignedBigInteger('user_id');
            $table->unsignedBigInteger('store_id');
            $table->timestamp('pushed_at');

            $table->primary(['user_id', 'store_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('screen_usage_pushes');
    }
};
