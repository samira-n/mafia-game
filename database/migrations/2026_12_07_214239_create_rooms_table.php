<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void {
        Schema::create('rooms', function (Blueprint $table) {
            $table->id();

            // уникальный идентификатор комнаты
            $table->string('code', 6)->unique();

            $table->string('host_nickname');

            $table->string('host_token_hash', 64)->unique();

            // automatic	Автоматическая игра
            // moderator	Игра с ведущим
            $table->string('mode', 20)->default('automatic');
        
            $table->string('status', 20)->default('waiting');

            // Поле для настроек комнаты
            $table->jsonb('settings')->nullable();

            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('rooms');
    }
};
