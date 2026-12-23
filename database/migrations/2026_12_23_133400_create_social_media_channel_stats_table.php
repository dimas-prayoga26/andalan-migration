<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * One row per connected account per day, because Meta does not keep a history of following and post totals.
     */
    public function up(): void
    {
        Schema::create('social_media_channel_stats', function (Blueprint $table) {
            $table->id();
            $table->foreignUuid('channel_id')->constrained('social_media_channels')->cascadeOnDelete();
            $table->date('recorded_on');
            $table->unsignedBigInteger('followers')->nullable();
            $table->unsignedBigInteger('following')->nullable();
            $table->unsignedBigInteger('posts')->nullable();
            $table->timestamps();

            $table->unique(['channel_id', 'recorded_on']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('social_media_channel_stats');
    }
};
