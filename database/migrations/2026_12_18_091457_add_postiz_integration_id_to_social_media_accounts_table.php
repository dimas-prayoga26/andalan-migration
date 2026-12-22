<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Links a CMS social media account to the Postiz channel that posts for it.
     */
    public function up(): void
    {
        Schema::table('social_media_accounts', function (Blueprint $table) {
            $table->string('postiz_integration_id', 100)->nullable()->unique()->after('url');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('social_media_accounts', function (Blueprint $table) {
            $table->dropUnique(['postiz_integration_id']);
            $table->dropColumn('postiz_integration_id');
        });
    }
};
