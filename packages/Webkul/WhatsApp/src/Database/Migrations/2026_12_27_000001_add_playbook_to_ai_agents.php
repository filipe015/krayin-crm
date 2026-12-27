<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ai_agents', function (Blueprint $table) {
            // nenhum | consultivo | spin | bant | proprio
            $table->string('playbook', 12)->default('nenhum')->after('never_do');
            // The steps of the number's own playbook: [{title, text}].
            $table->json('playbook_steps')->nullable()->after('playbook');
        });
    }

    public function down(): void
    {
        Schema::table('ai_agents', function (Blueprint $table) {
            $table->dropColumn(['playbook', 'playbook_steps']);
        });
    }
};
