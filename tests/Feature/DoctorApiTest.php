<?php

namespace Tests\Feature;

use App\Models\Room;
use App\Models\RoomPlayer;
use App\Models\Game;
use App\Models\GamePlayer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;
use App\Services\MafiaMeetingService;

class DoctorApiTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Создаёт игру с доктором и мирными жителями.
     */
    private function createDoctorGame(string $code = 'DOC123'): array
    {
        $room = Room::create([
            'code' => $code,
            'host_nickname' => 'Tester',
            'host_token_hash' => hash('sha256', "host-token-{$code}"),
            'mode' => 'automatic',
            'status' => 'playing',
        ]);

        $game = Game::create([
            'room_id' => $room->id,
            'status' => 'active',
            'phase' => 'night',
            'night_step' => 'doctor',
            'round' => 1,
            'started_at' => now(),
            'phase_started_at' => now(),
        ]);

        $players = [];
        $tokens = [];

        $roles = [
            1 => ['role' => 'doctor', 'team' => 'town'],
            2 => ['role' => 'citizen', 'team' => 'town'],
            3 => ['role' => 'citizen', 'team' => 'town'],
            4 => ['role' => 'mafia', 'team' => 'mafia'],
        ];

        foreach ($roles as $i => $roleData) {
            $token = "player-token-{$code}-{$i}";

            $roomPlayer = RoomPlayer::create([
                'room_id' => $room->id,
                'nickname' => "Player{$i}",
                'token_hash' => hash('sha256', $token),
                'is_ready' => true,
                'is_connected' => true,
                'last_seen_at' => now(),
            ]);

            $gamePlayer = GamePlayer::create([
                'game_id' => $game->id,
                'room_player_id' => $roomPlayer->id,
                'role' => $roleData['role'],
                'team' => $roleData['team'],
                'is_alive' => true,
            ]);

            $players[] = $gamePlayer;
            $tokens[] = $token;
        }

        // Создаём совещание мафии.
        $meeting = app(MafiaMeetingService::class)
            ->startMeeting($game);

        // В тесте считаем, что мафия уже завершила совещание.
        $meeting->update([
            'status' => 'completed',
            'finished_at' => now(),
        ]);

        return [$room, $game, $players, $tokens];
    }

    /**
     * Доктор может выбрать игрока для лечения.
     */
    public function test_doctor_can_save_player(): void
    {
        [$room, $game, $players, $tokens] =
            $this->createDoctorGame();

        $response = $this->postJson(
            "/api/rooms/{$room->code}/doctor/save",
            [
                'target_id' => $players[1]->id,
            ],
            [
                'Authorization' => "Bearer {$tokens[0]}",
            ]
        );

        $response->assertCreated()
            ->assertJson([
                'message' => 'Вы выбрали игрока для лечения',
                'action' => [
                    'target_id' => $players[1]->id,
                    'round' => 1,
                ],
            ]);

        $this->assertDatabaseHas('game_actions', [
            'game_id' => $game->id,
            'actor_id' => $players[0]->id,
            'target_id' => $players[1]->id,
            'action_type' => 'doctor_save',
            'round' => 1,
        ]);
    }

    /**
     * Мирный житель не может использовать действие доктора.
     */
    public function test_citizen_cannot_save_player(): void
    {
        [$room, $game, $players, $tokens] =
            $this->createDoctorGame();

        $response = $this->postJson(
            "/api/rooms/{$room->code}/doctor/save",
            [
                'target_id' => $players[2]->id,
            ],
            [
                'Authorization' => "Bearer {$tokens[1]}",
            ]
        );

        $response->assertUnprocessable();

        $this->assertDatabaseCount('game_actions', 0);
    }

    /**
     * Доктор не может выбирать цель повторно в течение одной ночи.
     */
    public function test_doctor_cannot_save_twice_in_one_night(): void
    {
        [$room, $game, $players, $tokens] =
            $this->createDoctorGame();

        $url = "/api/rooms/{$room->code}/doctor/save";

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

        $this->assertDatabaseCount('game_actions', 1);
    }

    /**
     * Доктор может получить состояние своего действия.
     */
    public function test_doctor_can_view_action_state(): void
    {
        [$room, $game, $players, $tokens] =
            $this->createDoctorGame();

        $this->postJson(
            "/api/rooms/{$room->code}/doctor/save",
            [
                'target_id' => $players[1]->id,
            ],
            [
                'Authorization' => "Bearer {$tokens[0]}",
            ]
        )->assertCreated();

        $response = $this->getJson(
            "/api/rooms/{$room->code}/doctor/state",
            [
                'Authorization' => "Bearer {$tokens[0]}",
            ]
        );

        $response->assertOk()
            ->assertJsonPath('game.phase', 'voting')
            ->assertJsonPath('game.round', 1)
            ->assertJsonPath('has_acted', true)
            ->assertJsonPath('action.target_id', $players[1]->id)
            ->assertJsonPath('action.target_nickname', 'Player2');
    }

    /**
     * Мирный житель не может получить состояние действия доктора.
     */
    public function test_citizen_cannot_view_doctor_state(): void
    {
        [$room, $game, $players, $tokens] =
            $this->createDoctorGame();

        $response = $this->getJson(
            "/api/rooms/{$room->code}/doctor/state",
            [
                'Authorization' => "Bearer {$tokens[1]}",
            ]
        );

        $response->assertForbidden();
    }

    /**
     * Для использования API доктора необходим токен игрока.
     */
    public function test_doctor_api_requires_player_token(): void
    {
        [$room] = $this->createDoctorGame();

        $response = $this->postJson(
            "/api/rooms/{$room->code}/doctor/save",
            [
                'target_id' => 2,
            ]
        );

        $response->assertUnauthorized();
    }
}
