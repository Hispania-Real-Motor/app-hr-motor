<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('company_chat_messages', 'reply_to_message_id')) {
            return;
        }

        Schema::table('company_chat_messages', function (Blueprint $table): void {
            $table->foreignId('reply_to_message_id')
                ->nullable()
                ->after('sender_id')
                ->constrained('company_chat_messages')
                ->nullOnDelete();
            $table->index(['company_chat_conversation_id', 'reply_to_message_id'], 'ccm_conversation_reply_idx');
        });
    }

    public function down(): void
    {
        if (! Schema::hasColumn('company_chat_messages', 'reply_to_message_id')) {
            return;
        }

        Schema::table('company_chat_messages', function (Blueprint $table): void {
            $table->dropForeign(['reply_to_message_id']);
            $table->dropIndex('ccm_conversation_reply_idx');
            $table->dropColumn('reply_to_message_id');
        });
    }
};
