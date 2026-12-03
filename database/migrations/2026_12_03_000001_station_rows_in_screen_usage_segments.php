<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What a station witnessed is kept in screen_usage_segments (surface `station`, kinds st_*,
 * with the user_id of the manager connected to it), not in a table of its own: that table,
 * if an earlier deploy made it, is dropped. Existing usage rows are untouched.
 *
 * The daily aggregate gains the time taken off present and talking because the station
 * reported it was not delivered: present_blocked and talking_unheard, in seconds.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::dropIfExists('station_witness_segments');

        Schema::table('screen_usage_daily', function (Blueprint $table) {
            $table->unsignedInteger('present_blocked')->default(0)->after('kicks');
            $table->unsignedInteger('talking_unheard')->default(0)->after('present_blocked');
        });
    }

    public function down(): void
    {
        Schema::table('screen_usage_daily', function (Blueprint $table) {
            $table->dropColumn(['present_blocked', 'talking_unheard']);
        });
    }
};
