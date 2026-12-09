<?php

namespace Tests\Feature;

use App\Models\Room;
use App\Models\RoomPlayer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class StartGameApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_start_game_requires_host_token(): void
    {
        $room = Room::create([
            'code' => 'ABC123',
            'host_nickname' => 'Samira',
            'host_token_hash' => hash('sha256', 'secret-host-token'),
            'mode' => 'automatic',
            'status' => 'waiting',
        ]);

        $response = $this->postJson(
            "/api/rooms/{$room->code}/start"
        );

        $response->assertUnauthorized()
            ->assertJson([
                'message' => 'Токен ведущего не передан',
            ]);
    }

    public function test_start_game_rejects_player_token(): void
    {
        $room = Room::create([
            'code' => 'ABC123',
            'host_nickname' => 'Samira',
            'host_token_hash' => hash('sha256', 'secret-host-token'),
            'mode' => 'automatic',
            'status' => 'waiting',
        ]);

        RoomPlayer::create([
            'room_id' => $room->id,
            'nickname' => 'Player1',
            'token_hash' => hash('sha256', 'secret-player-token'),
            'is_ready' => true,
            'is_connected' => true,
        ]);

        $response = $this->postJson(
            "/api/rooms/{$room->code}/start",
            [],
            [
                'Authorization' => 'Bearer secret-player-token',
            ]
        );

        $response->assertUnauthorized()
            ->assertJson([
                'message' => 'Недействительный токен ведущего',
            ]);
    }

    public function test_host_can_start_game_when_all_players_are_ready(): void
    {
        $hostToken = 'secret-host-token';

        $room = Room::create([
            'code' => 'ABC123',
            'host_nickname' => 'Samira',
            'host_token_hash' => hash('sha256', $hostToken),
            'mode' => 'automatic',
            'status' => 'waiting',
        ]);

        // Создаём пять готовых и подключённых игроков
        for ($i = 1; $i <= 5; $i++) {
            RoomPlayer::create([
                'room_id' => $room->id,
                'nickname' => "Player{$i}",
                'token_hash' => hash('sha256', "player-token-{$i}"),
                'is_ready' => true,
                'is_connected' => true,
            ]);
        }

        // Ведущий отправляет запрос на запуск игры
        $response = $this->postJson(
            "/api/rooms/{$room->code}/start",
            [],
            [
                'Authorization' => "Bearer {$hostToken}",
            ]
        );

        $response->assertCreated()
            ->assertJson([
                'message' => 'Игра успешно началась',
                'game' => [
                    'status' => 'active',
                    'phase' => 'night',
                    'round' => 1,
                    'players_count' => 5,
                ],
            ]);

        // Проверяем, что игра действительно появилась в БД
        $this->assertDatabaseHas('games', [
            'room_id' => $room->id,
            'status' => 'active',
            'phase' => 'night',
            'round' => 1,
        ]);

        // Проверяем, что комната перешла в статус playing
        $this->assertDatabaseHas('rooms', [
            'id' => $room->id,
            'status' => 'playing',
        ]);

        // Проверяем, что всем пяти игрокам назначены роли
        $this->assertDatabaseCount('game_players', 5);
    }

    public function test_host_cannot_start_game_if_some_players_are_not_ready(): void
    {
        $hostToken = 'secret-host-token';

        $room = Room::create([
            'code' => 'ABC123',
            'host_nickname' => 'Samira',
            'host_token_hash' => hash('sha256', $hostToken),
            'mode' => 'automatic',
            'status' => 'waiting',
        ]);

        // Создаём пять игроков.
        // Последний игрок ещё не готов.
        for ($i = 1; $i <= 5; $i++) {
            RoomPlayer::create([
                'room_id' => $room->id,
                'nickname' => "Player{$i}",
                'token_hash' => hash('sha256', "player-token-{$i}"),
                'is_ready' => $i !== 5,
                'is_connected' => true,
            ]);
        }

        $response = $this->postJson(
            "/api/rooms/{$room->code}/start",
            [],
            [
                'Authorization' => "Bearer {$hostToken}",
            ]
        );

        $response->assertUnprocessable();

        // Игра не должна быть создана.
        $this->assertDatabaseCount('games', 0);

        // Комната должна остаться в ожидании.
        $this->assertDatabaseHas('rooms', [
            'id' => $room->id,
            'status' => 'waiting',
        ]);
    }

    public function test_game_info_does_not_reveal_player_roles(): void
    {
        $hostToken = 'secret-host-token';

        $room = Room::create([
            'code' => 'ABC123',
            'host_nickname' => 'Samira',
            'host_token_hash' => hash('sha256', $hostToken),
            'mode' => 'automatic',
            'status' => 'waiting',
        ]);

        $players = [];

        for ($i = 1; $i <= 5; $i++) {
            $players[] = RoomPlayer::create([
                'room_id' => $room->id,
                'nickname' => "Player{$i}",
                'token_hash' => hash('sha256', "player-token-{$i}"),
                'is_ready' => true,
                'is_connected' => true,
            ]);
        }

        // Запускаем игру через сервис
        $gameService = app(\App\Services\GameService::class);
        $game = $gameService->startGame($room);

        // Запрашиваем общую информацию от имени первого игрока
        $response = $this->getJson(
            "/api/rooms/{$room->code}/game",
            [
                'Authorization' => 'Bearer player-token-1',
            ]
        );

        $response->assertOk()
            ->assertJsonStructure([
                'game' => [
                    'id',
                    'status',
                    'phase',
                    'round',
                    'players_count',
                    'players' => [
                        '*' => [
                            'id',
                            'nickname',
                            'is_alive',
                        ],
                    ],
                ],
            ]);

        // Проверяем, что роли и команды не попали в JSON
        $response->assertJsonMissingPath('game.players.0.role');
        $response->assertJsonMissingPath('game.players.0.team');
    }

    public function test_player_can_only_receive_own_role(): void
    {
        $room = Room::create([
            'code' => 'ABC123',
            'host_nickname' => 'Samira',
            'host_token_hash' => hash('sha256', 'secret-host-token'),
            'mode' => 'automatic',
            'status' => 'waiting',
        ]);

        $players = [];

        for ($i = 1; $i <= 5; $i++) {
            $players[] = RoomPlayer::create([
                'room_id' => $room->id,
                'nickname' => "Player{$i}",
                'token_hash' => hash('sha256', "player-token-{$i}"),
                'is_ready' => true,
                'is_connected' => true,
            ]);
        }

        $game = app(\App\Services\GameService::class)->startGame($room);

        // Получаем игровую запись первого игрока
        $firstGamePlayer = $game->players()
            ->where('room_player_id', $players[0]->id)
            ->first();

        $response = $this->getJson(
            "/api/rooms/{$room->code}/game/me",
            [
                'Authorization' => 'Bearer player-token-1',
            ]
        );

        $response->assertOk()
            ->assertJson([
                'player' => [
                    'role' => $firstGamePlayer->role,
                    'team' => $firstGamePlayer->team,
                    'is_alive' => true,
                ],
            ]);

        // Проверяем, что в ответе нет информации о других игроках
        $response->assertJsonMissingPath('players');
    }

    public function test_moderator_can_receive_all_player_roles(): void
    {
        $hostToken = 'secret-host-token';

        $room = Room::create([
            'code' => 'ABC123',
            'host_nickname' => 'Samira',
            'host_token_hash' => hash('sha256', $hostToken),
            'mode' => 'moderator',
            'status' => 'waiting',
        ]);

        $players = [];

        for ($i = 1; $i <= 5; $i++) {
            $players[] = RoomPlayer::create([
                'room_id' => $room->id,
                'nickname' => "Player{$i}",
                'token_hash' => hash('sha256', "player-token-{$i}"),
                'is_ready' => true,
                'is_connected' => true,
            ]);
        }

        $game = app(\App\Services\GameService::class)->startGame($room);

        $response = $this->getJson(
            "/api/rooms/{$room->code}/host/game",
            [
                'Authorization' => "Bearer {$hostToken}",
            ]
        );

        $response->assertOk()
            ->assertJsonStructure([
                'game' => [
                    'id',
                    'status',
                    'phase',
                    'round',
                    'players_count',
                    'players' => [
                        '*' => [
                            'id',
                            'nickname',
                            'role',
                            'team',
                            'is_alive',
                        ],
                    ],
                ],
            ]);

        // Проверяем, что ведущий видит настоящие роли из БД
        foreach ($game->players as $gamePlayer) {
            $response->assertJsonFragment([
                'role' => $gamePlayer->role,
                'team' => $gamePlayer->team,
            ]);
        }
    }

    public function test_automatic_host_cannot_receive_all_player_roles(): void
    {
        $hostToken = 'secret-host-token';

        $room = Room::create([
            'code' => 'ABC123',
            'host_nickname' => 'Samira',
            'host_token_hash' => hash('sha256', $hostToken),
            'mode' => 'automatic',
            'status' => 'waiting',
        ]);

        for ($i = 1; $i <= 5; $i++) {
            RoomPlayer::create([
                'room_id' => $room->id,
                'nickname' => "Player{$i}",
                'token_hash' => hash('sha256', "player-token-{$i}"),
                'is_ready' => true,
                'is_connected' => true,
            ]);
        }

        app(\App\Services\GameService::class)->startGame($room);

        $response = $this->getJson(
            "/api/rooms/{$room->code}/host/game",
            [
                'Authorization' => "Bearer {$hostToken}",
            ]
        );

        $response->assertForbidden()
            ->assertJson([
                'message' => 'Полная информация об игре доступна только ведущему в режиме moderator',
            ]);
    }

    public function test_player_cannot_access_host_game_info(): void
    {
        $room = Room::create([
            'code' => 'ABC123',
            'host_nickname' => 'Samira',
            'host_token_hash' => hash('sha256', 'secret-host-token'),
            'mode' => 'moderator',
            'status' => 'waiting',
        ]);

        RoomPlayer::create([
            'room_id' => $room->id,
            'nickname' => 'Player1',
            'token_hash' => hash('sha256', 'secret-player-token'),
            'is_ready' => true,
            'is_connected' => true,
        ]);

        $response = $this->getJson(
            "/api/rooms/{$room->code}/host/game",
            [
                'Authorization' => 'Bearer secret-player-token',
            ]
        );

        $response->assertUnauthorized();
    }
}