<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('company_chat_message_reactions')) {
            return;
        }

        Schema::create('company_chat_message_reactions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('company_chat_message_id')->constrained('company_chat_messages')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('emoji', 32);
            $table->timestamps();

            $table->unique(['company_chat_message_id', 'user_id'], 'ccmr_reaction_message_user_unique');
            $table->index(['company_chat_message_id', 'emoji'], 'ccmr_reaction_message_emoji_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('company_chat_message_reactions');
    }
};
