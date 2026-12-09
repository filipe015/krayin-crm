<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Agente de IA: one per WhatsApp number.
        Schema::create('ai_agents', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('whatsapp_session_id')->unique();
            $table->string('name', 60)->nullable();
            // desligado | sombra | sugestao | automatico (only "desligado" is accepted for now).
            $table->string('mode', 12)->default('desligado');
            // openai | openrouter
            $table->string('provider', 20)->default('openai');
            // Encrypted by the model; never sent to the browser.
            $table->text('api_key')->nullable();
            $table->string('model', 100)->nullable();
            // acolhedor | direto | formal
            $table->string('tone', 12)->default('acolhedor');
            $table->text('sells')->nullable();
            $table->text('goal')->nullable();
            $table->text('never_do')->nullable();
            $table->boolean('disclose_ai')->default(true);
            $table->timestamps();

            $table->foreign('whatsapp_session_id')->references('id')->on('whatsapp_sessions')->onDelete('cascade');
        });

        // What the agent knows: sent whole in the prompt while active.
        Schema::create('ai_agent_sources', function (Blueprint $table) {
            $table->id();
            $table->foreignId('ai_agent_id')->constrained('ai_agents')->cascadeOnDelete();
            // texto | faq | tabela
            $table->string('type', 10);
            $table->string('title', 150);
            $table->text('content');
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        // Each decision of the agent. For now only the ones of the "Testar" tab.
        Schema::create('ai_agent_runs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('ai_agent_id')->constrained('ai_agents')->cascadeOnDelete();
            $table->text('question');
            $table->text('answer')->nullable();
            // responder | humano | silencio
            $table->string('action', 10)->nullable();
            $table->string('reason', 500)->nullable();
            $table->json('sources_used')->nullable();
            $table->unsignedInteger('input_tokens')->nullable();
            $table->unsignedInteger('output_tokens')->nullable();
            $table->string('error', 500)->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ai_agent_runs');
        Schema::dropIfExists('ai_agent_sources');
        Schema::dropIfExists('ai_agents');
    }
};
