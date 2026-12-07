<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Two-way verification: the daily aggregate gains the time taken off present and talking
 * because no station confirmed the manager was connected to it: present_unconfirmed and
 * talking_unconfirmed, in seconds. Existing rows get 0.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('screen_usage_daily', function (Blueprint $table) {
            $table->unsignedInteger('present_unconfirmed')->default(0)->after('talking_unheard');
            $table->unsignedInteger('talking_unconfirmed')->default(0)->after('present_unconfirmed');
        });
    }

    public function down(): void
    {
        Schema::table('screen_usage_daily', function (Blueprint $table) {
            $table->dropColumn(['present_unconfirmed', 'talking_unconfirmed']);
        });
    }
};
