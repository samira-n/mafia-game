<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('mafia_proposal_responses', function (Blueprint $table) {
            $table->id();

            $table->foreignId('proposal_id')
                ->constrained('mafia_proposals')
                ->cascadeOnDelete();

            $table->foreignId('game_player_id')
                ->constrained('game_players')
                ->cascadeOnDelete();

            $table->string('response', 20);

            $table->timestamp('responded_at')->useCurrent();

            $table->unique(['proposal_id', 'game_player_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('mafia_proposal_responses');
    }
};
