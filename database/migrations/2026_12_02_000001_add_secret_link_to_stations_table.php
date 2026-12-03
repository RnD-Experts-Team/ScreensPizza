<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A station opens from a secret link (only its SHA-256 is kept) that binds to the first
 * device that opens it. A second device is refused and counted, so a phone opening the
 * station link shows up in the report instead of replacing the station.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('stations', function (Blueprint $table) {
            $table->string('link_hash', 64)->nullable()->unique();
            $table->timestamp('link_created_at')->nullable();
            $table->string('device_hash', 64)->nullable();
            $table->timestamp('device_bound_at')->nullable();
            $table->json('device_info')->nullable();
            $table->timestamp('last_seen_at')->nullable();
            $table->unsignedInteger('rejected_joins')->default(0);
            $table->timestamp('last_rejected_at')->nullable();
            $table->json('last_rejected_info')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('stations', function (Blueprint $table) {
            $table->dropUnique(['link_hash']);
            $table->dropColumn([
                'link_hash', 'link_created_at', 'device_hash', 'device_bound_at', 'device_info',
                'last_seen_at', 'rejected_joins', 'last_rejected_at', 'last_rejected_info',
            ]);
        });
    }
};
