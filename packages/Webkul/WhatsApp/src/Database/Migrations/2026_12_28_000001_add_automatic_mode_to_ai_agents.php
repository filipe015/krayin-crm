<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ai_agents', function (Blueprint $table) {
            // Only conversations opened after this are answered.
            $table->timestamp('activated_at')->nullable();
            // Filled in: the agent answers these phones and nobody else.
            $table->text('only_numbers')->nullable();
            $table->unsignedSmallInteger('max_replies')->default(10);
        });

        Schema::table('whatsapp_conversations', function (Blueprint $table) {
            $table->timestamp('ai_paused_at')->nullable();
            // team | manual | human | limit | media | error
            $table->string('ai_paused_reason', 10)->nullable();
            $table->unsignedSmallInteger('ai_replies')->default(0);
            // Set on resume: what came up to here was the team's to answer.
            $table->unsignedBigInteger('ai_after_message_id')->nullable();
        });

        Schema::table('ai_agent_runs', function (Blueprint $table) {
            $table->unsignedBigInteger('conversation_id')->nullable()->index();
            // One decision per incoming message, even if the job runs twice.
            $table->unsignedBigInteger('message_id')->nullable()->unique();
        });
    }

    public function down(): void
    {
        Schema::table('ai_agents', fn (Blueprint $table) => $table->dropColumn(['activated_at', 'only_numbers', 'max_replies']));
        Schema::table('whatsapp_conversations', fn (Blueprint $table) => $table->dropColumn(['ai_paused_at', 'ai_paused_reason', 'ai_replies', 'ai_after_message_id']));
        Schema::table('ai_agent_runs', function (Blueprint $table) {
            $table->dropUnique(['message_id']);
            $table->dropIndex(['conversation_id']);
            $table->dropColumn(['conversation_id', 'message_id']);
        });
    }
};
