<?php

namespace Tests\Feature;

use App\Models\Room;
use App\Models\Game;
use App\Models\RoomPlayer;
use App\Models\GamePlayer;
use App\Services\GameService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CheckWinnerTest extends TestCase
{
    use RefreshDatabase;

    private function createGameWithTeams(
        int $mafiaCount,
        int $townCount
    ): Game {
        $room = Room::create([
            'code' => 'ABC123',
            'host_nickname' => 'Samira',
            'host_token_hash' => hash('sha256', 'host-token'),
            'mode' => 'automatic',
            'status' => 'playing',
        ]);

        $game = Game::create([
            'room_id' => $room->id,
            'status' => 'active',
            'phase' => 'night',
            'round' => 1,
            'started_at' => now(),
        ]);

        $playerNumber = 1;

        foreach ([
            'mafia' => $mafiaCount,
            'town' => $townCount,
        ] as $team => $count) {

            for ($i = 0; $i < $count; $i++) {
                $roomPlayer = RoomPlayer::create([
                    'room_id' => $room->id,
                    'nickname' => "Player{$playerNumber}",
                    'token_hash' => hash(
                        'sha256',
                        "player-token-{$playerNumber}"
                    ),
                    'is_ready' => true,
                    'is_connected' => true,
                    'last_seen_at' => now(),
                ]);

                GamePlayer::create([
                    'game_id' => $game->id,
                    'room_player_id' => $roomPlayer->id,
                    'role' => $team === 'mafia' ? 'mafia' : 'citizen',
                    'team' => $team,
                    'is_alive' => true,
                ]);

                $playerNumber++;
            }
        }

        return $game;
    }

    public function test_town_wins_when_no_mafia_players_are_alive(): void
    {
        $game = $this->createGameWithTeams(0, 4);

        $service = app(GameService::class);

        $this->assertSame('town', $service->checkWinner($game));
    }

    public function test_mafia_wins_when_its_count_equals_town_count(): void
    {
        $game = $this->createGameWithTeams(2, 2);

        $service = app(GameService::class);

        $this->assertSame('mafia', $service->checkWinner($game));
    }

    public function test_game_continues_when_town_outnumbers_mafia(): void
    {
        $game = $this->createGameWithTeams(2, 4);

        $service = app(GameService::class);

        $this->assertNull($service->checkWinner($game));
    }

    public function test_eliminated_mafia_player_does_not_count(): void
    {
        // Создаём игру с одним мафиози и двумя мирными
        $game = $this->createGameWithTeams(1, 2);

        // Находим мафиози
        $mafiaPlayer = $game->players()
            ->where('team', 'mafia')
            ->first();

        // Выбывший мафиози больше не учитывается
        $mafiaPlayer->is_alive = false;
        $mafiaPlayer->save();

        $service = app(GameService::class);

        // Мирные побеждают, поскольку живой мафии не осталось
        $this->assertSame('town', $service->checkWinner($game));
    }
}
