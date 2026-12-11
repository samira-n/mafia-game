<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('mafia_proposals', function (Blueprint $table) {
            // Убираем старый внешний ключ.
            $table->dropForeign(['target_id']);

            // Цель становится необязательной.
            $table->unsignedBigInteger('target_id')
                ->nullable()
                ->change();

            // Добавляем тип предложения.
            $table->string('proposal_type', 20)
                ->default('kill')
                ->after('target_id');

            // Возвращаем внешний ключ.
            $table->foreign('target_id')
                ->references('id')
                ->on('game_players')
                ->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('mafia_proposals', function (Blueprint $table) {
            $table->dropForeign(['target_id']);
            $table->dropColumn('proposal_type');

            $table->unsignedBigInteger('target_id')
                ->nullable(false)
                ->change();

            $table->foreign('target_id')
                ->references('id')
                ->on('game_players')
                ->cascadeOnDelete();
        });
    }
};
