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
        Schema::create('game_players', function (Blueprint $table) {
            $table->id();

            // Если игровая партия удаляется, её участники тоже удаляются
            $table->foreignId('game_id')
                ->constrained()
                ->cascadeOnDelete();

            // Если игрок ещё участвует в какой-либо партии, его нельзя удалить из room_players
            $table->foreignId('room_player_id')
                ->constrained()
                ->restrictOnDelete();

            $table->string('role', 30);

            $table->string('team', 20);

            $table->boolean('is_alive')->default(true);

            $table->timestamp('eliminated_at')->nullable();

            $table->timestamps();

            $table->unique(['game_id', 'room_player_id']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('game_players');
    }
};
