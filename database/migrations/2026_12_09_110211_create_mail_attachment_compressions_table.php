<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('mail_attachment_compressions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('mail_business_account_id')
                ->constrained('mail_business_accounts')
                ->cascadeOnDelete();
            $table->unsignedBigInteger('uid');
            $table->string('status', 20);
            $table->unsignedBigInteger('new_uid')->nullable();
            $table->unsignedBigInteger('original_size')->nullable();
            $table->unsignedBigInteger('compressed_size')->nullable();
            $table->unsignedTinyInteger('attempts')->default(0);
            $table->text('note')->nullable();
            $table->timestamps();

            $table->unique(['mail_business_account_id', 'uid'], 'mail_attachment_compressions_account_uid_unique');
            $table->index(['mail_business_account_id', 'new_uid'], 'mail_attachment_compressions_account_new_uid_index');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('mail_attachment_compressions');
    }
};
