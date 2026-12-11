<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The moment of the station page's latest witness push, on the clock its rows are stored in
 * (StationLinkController::witness()). `last_seen_at` is not enough: joining moves it too, and a
 * join delivers no rows. The live counter (GET /usage/mine `settled`) counts only up to it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('stations', function (Blueprint $table) {
            $table->timestamp('last_witness_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('stations', function (Blueprint $table) {
            $table->dropColumn('last_witness_at');
        });
    }
};
