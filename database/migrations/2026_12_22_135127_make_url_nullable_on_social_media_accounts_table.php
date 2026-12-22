<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Accounts connected through Meta can arrive without a profile link: Postiz does not report the address of a Facebook Page.
     */
    public function up(): void
    {
        Schema::table('social_media_accounts', function (Blueprint $table) {
            $table->string('url')->nullable()->change();
        });
    }

    /**
     * Reverse the migrations. Accounts without a profile link get a placeholder, because the column must be filled again.
     */
    public function down(): void
    {
        DB::table('social_media_accounts')
            ->whereNull('url')
            ->pluck('id')
            ->each(fn (string $id) => DB::table('social_media_accounts')->where('id', $id)->update(['url' => 'https://profile-link.invalid/'.$id]));

        Schema::table('social_media_accounts', function (Blueprint $table) {
            $table->string('url')->nullable(false)->change();
        });
    }
};
