<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Drafted, scheduled and published posts the CMS sends to Meta itself, one row per channel.
     */
    public function up(): void
    {
        Schema::create('social_media_posts', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('channel_id')->constrained('social_media_channels', 'id')->cascadeOnDelete();
            $table->string('state', 20);
            $table->text('content');
            $table->json('media');
            $table->dateTime('publish_at')->index();
            $table->dateTime('retry_at')->nullable();
            $table->dateTime('locked_until')->nullable();
            $table->dateTime('publishing_at')->nullable();
            $table->unsignedTinyInteger('attempts')->default(0);
            $table->string('container_id', 64)->nullable();
            $table->dateTime('container_created_at')->nullable();
            $table->string('platform_post_id', 128)->nullable();
            $table->text('permalink')->nullable();
            $table->text('error')->nullable();
            $table->timestamps();

            $table->index(['state', 'publish_at']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('social_media_posts');
    }
};
