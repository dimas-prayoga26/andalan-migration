<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Facebook Pages and Instagram accounts the CMS posts to directly, with their encrypted access token.
     */
    public function up(): void
    {
        Schema::create('social_media_channels', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('platform', 30);
            $table->string('external_id', 64);
            $table->string('page_id', 64);
            $table->string('name');
            $table->string('username')->nullable();
            $table->text('picture')->nullable();
            $table->text('access_token');
            $table->boolean('needs_reconnect')->default(false);
            $table->timestamps();

            $table->unique(['platform', 'external_id']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('social_media_channels');
    }
};
