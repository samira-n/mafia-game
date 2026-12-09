<?php

namespace Tests\Feature;

use App\Models\Room;
use App\Services\GameService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;
use Illuminate\Validation\ValidationException;

class GameServiceTest extends TestCase
{
    use RefreshDatabase;

    // Создаёт тестовую комнату с указанным количеством игроков.
    private function createTestRoom(int $playersCount): Room
    {
        $room = Room::create([
            'code' => strtoupper(substr(bin2hex(random_bytes(3)), 0, 6)),
            'host_nickname' => 'Tester',
            'host_token_hash' => hash('sha256', random_bytes(32)),
            'mode' => 'automatic',
            'status' => 'waiting',
            'settings' => [
                'max_players' => 10,
            ],
        ]);

        // Добавляем игроков в комнату
        for ($i = 1; $i <= $playersCount; $i++) {
            $room->players()->create([
                'nickname' => "Player{$i}",
                'token_hash' => hash('sha256', random_bytes(32)),
                'is_ready' => true,
                'is_connected' => true,
            ]);
        }

        return $room;
    }
    
    // Проверяем запуск с недостаточным количеством игроков.
    public function test_game_cannot_start_with_less_than_five_players(): void
    {
        $room = $this->createTestRoom(4);

        $service = new GameService();

        $errors = $service->getStartErrors($room);

        $this->assertContains(
            'Для запуска необходимо минимум 5 игроков',
            $errors
        );
    }
    
    //Проверяем, что все игроки должны быть готовы.
    public function test_game_cannot_start_if_some_players_are_not_ready(): void
    {
        $room = $this->createTestRoom(5);

        $room->players()->first()->update([
            'is_ready' => false,
        ]);

        $service = new GameService();

        $errors = $service->getStartErrors($room);

        $this->assertContains(
            'Не все игроки готовы',
            $errors
        );
    }

    //Проверяем, что все игроки должны быть подключены.
    public function test_game_cannot_start_if_some_players_are_disconnected(): void
    {
        $room = $this->createTestRoom(5);

        $room->players()->first()->update([
            'is_connected' => false,
        ]);

        $service = new GameService();

        $errors = $service->getStartErrors($room);

        $this->assertContains(
            'Не все игроки подключены',
            $errors
        );
    }

    // Проверяем успешное прохождение всех условий запуска.
    public function test_game_can_start_when_all_conditions_are_met(): void
    {
        $room = $this->createTestRoom(5);

        $service = new GameService();

        $errors = $service->getStartErrors($room);

        $this->assertSame([], $errors);
    }


    public function test_role_distribution_has_correct_number_of_roles(): void
    {
        $service = new GameService();

        $roles = $service->getRoles(10);

        $this->assertCount(10, $roles);

        $this->assertEquals(
            2,
            collect($roles)->where('role', 'mafia')->count()
        );

        $this->assertEquals(
            1,
            collect($roles)->where('role', 'don')->count()
        );

        $this->assertEquals(
            1,
            collect($roles)->where('role', 'doctor')->count()
        );

        $this->assertEquals(
            1,
            collect($roles)->where('role', 'commissioner')->count()
        );
    }

    public function test_role_distribution_rejects_unsupported_player_count(): void
    {
        $service = new GameService();

        $this->expectException(\InvalidArgumentException::class);

        $service->getRoles(4);
    }

// Проверяем успешный запуск игры.
    public function test_start_game_creates_game_and_assigns_roles(): void
    {
        // Создаём комнату с пятью готовыми игроками
        $room = $this->createTestRoom(5);

        $service = new GameService();

        // Запускаем игру
        $game = $service->startGame($room);

        // Проверяем создание игровой сессии
        $this->assertDatabaseCount('games', 1);

        // Проверяем создание пяти игровых участников
        $this->assertDatabaseCount('game_players', 5);

        // Проверяем параметры игры
        $this->assertSame('active', $game->status);
        $this->assertSame('night', $game->phase);
        $this->assertSame(1, $game->round);

        // Проверяем распределение ролей
        $this->assertSame(
            1,
            $game->players->where('role', 'mafia')->count()
        );

        $this->assertSame(
            1,
            $game->players->where('role', 'doctor')->count()
        );

        $this->assertSame(
            1,
            $game->players->where('role', 'commissioner')->count()
        );

        $this->assertSame(
            2,
            $game->players->where('role', 'citizen')->count()
        );

        // Проверяем изменение статуса комнаты
        $this->assertSame('playing', $room->fresh()->status);
    }   

    //Проверяем, что нельзя запустить игру с неготовыми игроками.
    public function test_start_game_rejects_not_ready_players(): void
    {
        $room = $this->createTestRoom(5);

        // Один игрок не готов
        $room->players()->first()->update([
            'is_ready' => false,
        ]);

        $service = new GameService();

        try {
            $service->startGame($room);

            $this->fail('Ожидалась ошибка при запуске игры');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey(
                'game',
                $exception->errors()
            );
        }

        // Игра не должна была создаться
        $this->assertDatabaseCount('games', 0);

        // Комната должна остаться в ожидании
        $this->assertSame('waiting', $room->fresh()->status);
    }

    //Проверяем, что при недостатке игроков игра не запускается.
    public function test_start_game_rejects_less_than_five_players(): void
    {   
        $room = $this->createTestRoom(4);

        $service = new GameService();

        try {
            $service->startGame($room);

            $this->fail('Ожидалась ошибка при запуске игры');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey(
                'game',
                $exception->errors()
            );
        }

        $this->assertDatabaseCount('games', 0);

        $this->assertDatabaseCount('game_players', 0);

        $this->assertSame('waiting', $room->fresh()->status);
    }


}
