<?php

namespace Tests\Feature;

use App\Models\Room;
use App\Models\RoomPlayer;
use App\Models\Game;
use App\Models\GamePlayer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;
use App\Services\MafiaMeetingService;

class CommissionerApiTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Создаёт игру с комиссаром, мафией, Доном и мирными.
     */
    private function createCommissionerGame(): array
    {
        $room = Room::create([
            'code' => 'COM123',
            'host_nickname' => 'Tester',
            'host_token_hash' => hash('sha256', 'host-token'),
            'mode' => 'automatic',
            'status' => 'playing',
        ]);

        $game = Game::create([
            'room_id' => $room->id,
            'status' => 'active',
            'phase' => 'night',
            'night_step' => 'mafia',
            'round' => 1,
            'started_at' => now(),
            'phase_started_at' => now(),
        ]);

        $roles = [
            ['commissioner', 'town'],
            ['mafia', 'mafia'],
            ['don', 'mafia'],
            ['doctor', 'town'],
            ['citizen', 'town'],
        ];

        $players = [];
        $tokens = [];

        foreach ($roles as $index => [$role, $team]) {
            $number = $index + 1;
            $token = "player-token-{$number}";

            $roomPlayer = RoomPlayer::create([
                'room_id' => $room->id,
                'nickname' => "Player{$number}",
                'token_hash' => hash('sha256', $token),
                'is_ready' => true,
                'is_connected' => true,
                'last_seen_at' => now(),
            ]);

            $players[] = GamePlayer::create([
                'game_id' => $game->id,
                'room_player_id' => $roomPlayer->id,
                'role' => $role,
                'team' => $team,
                'is_alive' => true,
            ]);

            $tokens[] = $token;
        }

        // 1. Создаём совещание мафии.
        $meeting = app(MafiaMeetingService::class)
            ->startMeeting($game);

        // Считаем, что мафия завершила совещание.
        $meeting->update([
            'status' => 'completed',
            'finished_at' => now(),
        ]);

        // 2. Переходим к ходу доктора.
        $game->update([
            'night_step' => 'doctor',
        ]);

        // Доктор уже выполнил лечение.
        $game->actions()->create([
            'actor_id' => $players[3]->id,
            'target_id' => $players[4]->id,
            'action_type' => 'doctor_save',
            'round' => 1,
        ]);

        // 3. Теперь начинается ход комиссара.
        $game->update([
            'night_step' => 'commissioner',
        ]);

        return [$room, $game, $players, $tokens];
    }

    /**
     * Комиссар может проверить игрока.
     */
    public function test_commissioner_can_check_player(): void
    {
        [$room, $game, $players, $tokens] =
            $this->createCommissionerGame();

        $response = $this->postJson(
            "/api/rooms/{$room->code}/commissioner/check",
            ['target_id' => $players[1]->id],
            ['Authorization' => "Bearer {$tokens[0]}"]
        );

        $response->assertCreated()
            ->assertJsonPath('message', 'Проверка игрока выполнена')
            ->assertJsonPath('action.target_id', $players[1]->id);

        $this->assertDatabaseHas('game_actions', [
            'game_id' => $game->id,
            'actor_id' => $players[0]->id,
            'target_id' => $players[1]->id,
            'action_type' => 'commissioner_check',
            'round' => 1,
        ]);
    }

    /**
     * Комиссар определяет мафию как мафию.
     */
    public function test_commissioner_sees_mafia_as_mafia(): void
    {
        [$room, $game, $players, $tokens] =
            $this->createCommissionerGame();

        $this->postJson(
            "/api/rooms/{$room->code}/commissioner/check",
            ['target_id' => $players[1]->id],
            ['Authorization' => "Bearer {$tokens[0]}"]
        )->assertCreated();

        $response = $this->getJson(
            "/api/rooms/{$room->code}/commissioner/state",
            ['Authorization' => "Bearer {$tokens[0]}"]
        );

        $response->assertOk()
            ->assertJsonPath('has_checked', true)
            ->assertJsonPath('result.result', 'mafia')
            ->assertJsonMissingPath('result.role');
    }

    /**
     * Комиссар видит Дона как мафию, но не узнаёт его роль.
     */
    public function test_commissioner_sees_don_as_mafia_without_revealing_role(): void
    {
        [$room, $game, $players, $tokens] =
            $this->createCommissionerGame();

        $this->postJson(
            "/api/rooms/{$room->code}/commissioner/check",
            ['target_id' => $players[2]->id],
            ['Authorization' => "Bearer {$tokens[0]}"]
        )->assertCreated();

        $response = $this->getJson(
            "/api/rooms/{$room->code}/commissioner/state",
            ['Authorization' => "Bearer {$tokens[0]}"]
        );

        $response->assertOk()
            ->assertJsonPath('result.result', 'mafia')
            ->assertJsonPath('result.target_id', $players[2]->id)
            ->assertJsonMissingPath('result.role');

        $this->assertStringNotContainsString(
            '"don"',
            $response->getContent()
        );
    }

    /**
     * Комиссар определяет мирного жителя как мирного.
     */
    public function test_commissioner_sees_citizen_as_town(): void
    {
        [$room, $game, $players, $tokens] =
            $this->createCommissionerGame();

        $this->postJson(
            "/api/rooms/{$room->code}/commissioner/check",
            ['target_id' => $players[4]->id],
            ['Authorization' => "Bearer {$tokens[0]}"]
        )->assertCreated();

        $response = $this->getJson(
            "/api/rooms/{$room->code}/commissioner/state",
            ['Authorization' => "Bearer {$tokens[0]}"]
        );

        $response->assertOk()
            ->assertJsonPath('result.result', 'town');
    }

    /**
     * Комиссар не может проверять двух игроков за одну ночь.
     */
    public function test_commissioner_cannot_check_twice_in_one_night(): void
    {
        [$room, $game, $players, $tokens] =
            $this->createCommissionerGame();

        $url = "/api/rooms/{$room->code}/commissioner/check";

        $headers = [
            'Authorization' => "Bearer {$tokens[0]}",
        ];

        $this->postJson(
            $url,
            ['target_id' => $players[1]->id],
            $headers
        )->assertCreated();

        $this->postJson(
            $url,
            ['target_id' => $players[2]->id],
            $headers
        )->assertUnprocessable();

        $this->assertDatabaseCount('game_actions', 2);
    }

    /**
     * Мирный житель не может использовать действие комиссара.
     */
    public function test_citizen_cannot_check_player(): void
    {
        [$room, $game, $players, $tokens] =
            $this->createCommissionerGame();

        $response = $this->postJson(
            "/api/rooms/{$room->code}/commissioner/check",
            ['target_id' => $players[1]->id],
            ['Authorization' => "Bearer {$tokens[4]}"]
        );

        $response->assertUnprocessable();

        $this->assertDatabaseCount('game_actions', 1);
    }

    /**
     * API комиссара требует токен игрока.
     */
    public function test_commissioner_api_requires_player_token(): void
    {
        [$room] = $this->createCommissionerGame();

        $response = $this->postJson(
            "/api/rooms/{$room->code}/commissioner/check",
            ['target_id' => 2]
        );

        $response->assertUnauthorized();
    }
}
