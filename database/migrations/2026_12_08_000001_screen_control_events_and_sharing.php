<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Monitoring of the station controls:
 *  - screen_control_events: every remote change a manager made to a station (who, which
 *    station, what, when), sent by the manager's browser with its usage segments;
 *  - screen_usage_daily gains present_controls_off (present time while every station the
 *    manager was watching had its camera or mic switched off by a manager: not counted as
 *    present) and sharing (time sharing a screen, audio or a link to a station), in seconds.
 *    Existing rows get 0.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('screen_control_events', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignId('store_id')->constrained('stores')->cascadeOnDelete();
            $table->foreignId('station_id')->nullable()->constrained('stations')->nullOnDelete();
            $table->unsignedBigInteger('user_id');
            $table->string('user_name')->nullable();
            $table->string('action', 32);
            $table->string('value', 120)->nullable();
            $table->dateTime('happened_at');
            $table->dateTime('created_at')->nullable();

            $table->index(['store_id', 'happened_at']);
            $table->index(['user_id', 'happened_at']);
            $table->index(['station_id', 'happened_at']);
        });

        Schema::table('screen_usage_daily', function (Blueprint $table) {
            $table->unsignedInteger('present_controls_off')->default(0)->after('talking_unconfirmed');
            $table->unsignedInteger('sharing')->default(0)->after('present_controls_off');
        });
    }

    public function down(): void
    {
        Schema::table('screen_usage_daily', function (Blueprint $table) {
            $table->dropColumn(['present_controls_off', 'sharing']);
        });
        Schema::dropIfExists('screen_control_events');
    }
};
