<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * One image or video uploaded ONCE and sent to many stores (holders of `screens media`).
 * The upload is assembled into a master file, then copied once per store, and every station
 * of that store gets a station_media row pointing at the store's copy (broadcast_id links
 * them back, so the all-stores library can act on "the same upload" everywhere).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('media_broadcasts', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id')->nullable();
            $table->string('user_name')->nullable();
            $table->string('type', 16);
            $table->string('file_name')->nullable();
            $table->string('mime_type', 100)->nullable();
            $table->unsignedBigInteger('size_bytes')->nullable();
            $table->unsignedInteger('duration_seconds')->nullable();
            $table->unsignedInteger('width')->nullable();
            $table->unsignedInteger('height')->nullable();
            $table->boolean('is_primary')->default(false);
            $table->boolean('include_drive_thru')->default(false);
            // The assembled upload, deleted once every store has its copy.
            $table->string('master_path')->nullable();
            // Store numbers asked for, and those finished (copied, or failed with a reason).
            $table->json('stores');
            $table->json('stores_done')->nullable();
            $table->json('failures')->nullable();
            $table->string('status', 16)->default('pending'); // pending | copying | done | failed
            $table->unsignedInteger('stations_count')->default(0);
            $table->dateTime('finished_at')->nullable();
            $table->timestamps();

            $table->index(['status', 'updated_at']);
        });

        Schema::table('station_media', function (Blueprint $table) {
            $table->foreignId('broadcast_id')->nullable()->after('station_id')
                ->constrained('media_broadcasts')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('station_media', function (Blueprint $table) {
            $table->dropConstrainedForeignId('broadcast_id');
        });
        Schema::dropIfExists('media_broadcasts');
    }
};
