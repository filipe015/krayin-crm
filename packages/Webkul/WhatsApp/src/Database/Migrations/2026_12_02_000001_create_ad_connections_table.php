<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Ad accounts the CRM reads from Meta by itself (Anúncios → Conta de anúncios).
        Schema::create('ad_connections', function (Blueprint $table) {
            $table->id();
            $table->string('account_id', 40)->unique();
            $table->string('name')->nullable();
            // Encrypted by the model; never sent to the browser.
            $table->text('access_token');
            // How the funnel of an ad set is named: objective | custom_conversion.
            $table->string('funnel_rule', 20)->default('objective');
            $table->boolean('is_active')->default(true);
            // idle | running | ok | error
            $table->string('status', 10)->default('idle');
            // Days asked for in the screen, picked up by the scheduler.
            $table->unsignedSmallInteger('requested_days')->nullable();
            $table->timestamp('last_attempt_at')->nullable();
            $table->timestamp('last_synced_at')->nullable();
            $table->unsignedInteger('last_rows')->nullable();
            $table->string('last_error', 500)->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ad_connections');
    }
};
