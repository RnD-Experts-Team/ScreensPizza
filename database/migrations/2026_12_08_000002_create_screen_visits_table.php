<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Timed visits to a store's stations by holders of the drive-thru permission: who, which
 * rooms they were given, until when (extensions move expires_at), and when the sweep cut
 * them off (ended_at). The LiveKit identity is unique per visit.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('screen_visits', function (Blueprint $table) {
            $table->id();
            $table->foreignId('store_id')->constrained('stores')->cascadeOnDelete();
            $table->unsignedBigInteger('user_id');
            $table->json('rooms');
            $table->dateTime('started_at');
            $table->dateTime('expires_at');
            $table->unsignedInteger('extensions')->default(0);
            $table->dateTime('ended_at')->nullable();
            $table->timestamps();

            $table->index(['user_id', 'store_id', 'ended_at']);
            $table->index(['ended_at', 'expires_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('screen_visits');
    }
};
