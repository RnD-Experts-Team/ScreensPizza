<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The screens (station ids) chosen for a broadcast. Null = every station of each store
 * (the Drive Thru only with include_drive_thru), as before.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('media_broadcasts', function (Blueprint $table) {
            $table->json('stations')->nullable()->after('stores');
        });
    }

    public function down(): void
    {
        Schema::table('media_broadcasts', function (Blueprint $table) {
            $table->dropColumn('stations');
        });
    }
};
