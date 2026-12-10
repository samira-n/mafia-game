<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('mafia_proposals', function (Blueprint $table) {
            $table->id();

            $table->foreignId('meeting_id')
                ->constrained('mafia_meetings')
                ->cascadeOnDelete();

            $table->foreignId('proposer_id')
                ->constrained('game_players')
                ->cascadeOnDelete();

            $table->foreignId('target_id')
                ->constrained('game_players')
                ->cascadeOnDelete();

            $table->string('status', 20)->default('pending');

            $table->timestamps();

            $table->index(['meeting_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('mafia_proposals');
    }
};
