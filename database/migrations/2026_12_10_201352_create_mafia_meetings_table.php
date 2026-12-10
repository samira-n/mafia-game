<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('mafia_meetings', function (Blueprint $table) {
            $table->id();

            $table->foreignId('game_id')
                ->constrained()
                ->cascadeOnDelete();

            $table->unsignedInteger('round');

            $table->string('status', 20)->default('open');

            $table->timestamp('started_at');
            $table->timestamp('deadline_at');
            $table->timestamp('finished_at')->nullable();

            $table->timestamps();

            $table->unique(['game_id', 'round']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('mafia_meetings');
    }
};
