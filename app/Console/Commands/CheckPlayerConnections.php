<?php

namespace App\Console\Commands;

use App\Models\RoomPlayer;
use Illuminate\Console\Command;

class CheckPlayerConnections extends Command
{
    protected $signature = 'players:check-connections';

    protected $description = 'Проверка активности игроков';

    public function handle(): int
    {
        // Время, раньше которого игрок считается отключённым
        $timeout = now()->subSeconds(30);

        // Находим игроков, которые давно не отправляли heartbeat
        $players = RoomPlayer::where('is_connected', true)
            ->whereNotNull('last_seen_at')
            ->where('last_seen_at', '<=', $timeout)
            ->get();

        foreach ($players as $player) {
            $player->is_connected = false;
            $player->disconnected_at = now();
            $player->save();

            $this->info(
                "Игрок {$player->nickname} отключён"
            );
        }

        $this->info(
            "Обнаружено отключений: {$players->count()}"
        );

        return self::SUCCESS;
    }
}