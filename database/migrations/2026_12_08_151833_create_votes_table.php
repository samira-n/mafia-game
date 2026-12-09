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
        Schema::create('votes', function (Blueprint $table) {
            $table->id();

            $table->foreignId('game_id')
                ->constrained()
                ->cascadeOnDelete();

            $table->foreignId('voter_id')
                ->constrained('game_players')
                ->cascadeOnDelete();

            $table->foreignId('target_id')
                ->nullable()
                ->constrained('game_players')
                ->nullOnDelete();

            $table->unsignedInteger('round');

            $table->timestamps();

            // Запрет одному игроку создать несколько записей голосования в одном раунде одной партии
            $table->unique(['game_id', 'voter_id', 'round']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('votes');
    }
};
