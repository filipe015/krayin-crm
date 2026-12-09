<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // A sequence of approved templates (1 to 3) sent to an audience of leads by an official number.
        Schema::create('whatsapp_campaigns', function (Blueprint $table) {
            $table->id();
            $table->string('name', 120);
            $table->unsignedBigInteger('session_id')->nullable();
            $table->string('status', 20)->default('draft');
            $table->json('filters')->nullable();
            $table->boolean('exclude_active')->default(true);
            $table->json('steps')->nullable();
            $table->unsignedInteger('daily_cap')->default(40);
            $table->string('window_start', 5)->default('09:00');
            $table->string('window_end', 5)->default('18:00');
            $table->string('optout_text', 60)->default('Não quero receber');
            // Counts of the last audience build (matched, excluded per reason).
            $table->json('audience')->nullable();
            $table->string('pause_reason', 300)->nullable();
            $table->unsignedInteger('created_by')->nullable();
            $table->timestamp('started_at')->nullable();
            // The automatic pause only looks at the sends after the last resume.
            $table->timestamp('resumed_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();

            $table->index('status');
        });

        // One person (phone) of a campaign and where it is in the sequence. "step" = steps already sent.
        Schema::create('whatsapp_campaign_recipients', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('campaign_id');
            $table->string('phone', 20);
            $table->unsignedInteger('person_id')->nullable();
            $table->unsignedInteger('lead_id')->nullable();
            // Stage of the lead when the audience was built: a card moved later means someone is working it.
            $table->unsignedInteger('stage_id')->nullable();
            $table->unsignedBigInteger('conversation_id')->nullable();
            $table->unsignedTinyInteger('step')->default(0);
            $table->string('status', 20)->default('pending');
            $table->timestamp('next_send_at')->nullable();
            $table->timestamp('replied_at')->nullable();
            $table->string('error', 300)->nullable();
            $table->timestamps();

            $table->unique(['campaign_id', 'phone']);
            $table->index(['campaign_id', 'status']);
            $table->index(['phone', 'status']);

            $table->foreign('campaign_id')->references('id')->on('whatsapp_campaigns')->onDelete('cascade');
        });

        // One row per step sent to a recipient: the unique key is what makes a second send of the same step impossible.
        Schema::create('whatsapp_campaign_sends', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('recipient_id');
            $table->unsignedTinyInteger('step');
            $table->unsignedBigInteger('message_id')->nullable();
            $table->timestamps();

            $table->unique(['recipient_id', 'step']);
            $table->index('message_id');
            // The daily cap counts the sends of the last 24 hours.
            $table->index('created_at');

            $table->foreign('recipient_id')->references('id')->on('whatsapp_campaign_recipients')->onDelete('cascade');
        });

        // People who asked not to receive campaigns or automatic follow-ups. Permanent.
        Schema::create('whatsapp_optouts', function (Blueprint $table) {
            $table->id();
            $table->string('phone', 20)->unique();
            $table->string('source', 20)->default('manual');
            $table->unsignedBigInteger('campaign_id')->nullable();
            $table->unsignedInteger('created_by')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('whatsapp_optouts');
        Schema::dropIfExists('whatsapp_campaign_sends');
        Schema::dropIfExists('whatsapp_campaign_recipients');
        Schema::dropIfExists('whatsapp_campaigns');
    }
};
