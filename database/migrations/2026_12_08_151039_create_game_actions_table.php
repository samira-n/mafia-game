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
        Schema::create('game_actions', function (Blueprint $table) {
            $table->id();

            $table->foreignId('game_id')
                ->constrained()
                ->cascadeOnDelete();

            $table->foreignId('actor_id')
                ->constrained('game_players')
                ->cascadeOnDelete();

            $table->foreignId('target_id')
                ->nullable()
                ->constrained('game_players')
                ->nullOnDelete();

            $table->string('action_type', 30);

            $table->unsignedInteger('round');

            $table->timestamp('created_at')->useCurrent();

            $table->timestamp('resolved_at')->nullable();

            $table->index(['game_id', 'round', 'action_type']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('game_actions');
    }
};
