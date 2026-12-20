<?php

namespace App\Services;

use App\Models\Room;
use App\Models\Game;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class GameService
{
    //Минимальное количество игроков для запуска
    private const MIN_PLAYERS = 5;


    private const ROLE_DISTRIBUTION = [
        5  => ['mafia' => 1, 'don' => 0, 'doctor' => 1, 'commissioner' => 1, 'citizen' => 2],
        6  => ['mafia' => 1, 'don' => 0, 'doctor' => 1, 'commissioner' => 1, 'citizen' => 3],
        7  => ['mafia' => 1, 'don' => 0, 'doctor' => 1, 'commissioner' => 1, 'citizen' => 4],
        8  => ['mafia' => 2, 'don' => 0, 'doctor' => 1, 'commissioner' => 1, 'citizen' => 4],
        9  => ['mafia' => 2, 'don' => 0, 'doctor' => 1, 'commissioner' => 1, 'citizen' => 5],
        10 => ['mafia' => 2, 'don' => 1, 'doctor' => 1, 'commissioner' => 1, 'citizen' => 5],
        11 => ['mafia' => 2, 'don' => 1, 'doctor' => 1, 'commissioner' => 1, 'citizen' => 6],
        12 => ['mafia' => 3, 'don' => 1, 'doctor' => 1, 'commissioner' => 1, 'citizen' => 6],
        13 => ['mafia' => 3, 'don' => 1, 'doctor' => 1, 'commissioner' => 1, 'citizen' => 7],
        14 => ['mafia' => 3, 'don' => 1, 'doctor' => 1, 'commissioner' => 1, 'citizen' => 8],
        15 => ['mafia' => 4, 'don' => 1, 'doctor' => 1, 'commissioner' => 1, 'citizen' => 8],
        16 => ['mafia' => 4, 'don' => 1, 'doctor' => 1, 'commissioner' => 1, 'citizen' => 9],
        17 => ['mafia' => 4, 'don' => 1, 'doctor' => 1, 'commissioner' => 1, 'citizen' => 10],
        18 => ['mafia' => 5, 'don' => 1, 'doctor' => 1, 'commissioner' => 1, 'citizen' => 10],
        19 => ['mafia' => 5, 'don' => 1, 'doctor' => 1, 'commissioner' => 1, 'citizen' => 11],
        20 => ['mafia' => 5, 'don' => 1, 'doctor' => 1, 'commissioner' => 1, 'citizen' => 12],
    ];


    /**
     * Проверяет, можно ли запустить игру.
     *
     * Возвращает массив ошибок.
     * Если массив пустой — запуск разрешён.
     */
    public function getStartErrors(Room $room): array
    {
        $errors = [];

        //Проверяем статус комнаты
        if ($room->status !== 'waiting') {
            return ['Комната не ожидает начала игры'];
        }

        //Получаем игроков комнаты
        $playersQuery = $room->players();

        if ($room->mode === 'moderator') {
            $playersQuery->where('is_host', false);
        }

        $players = $playersQuery->get([
            'id',
            'nickname',
            'is_ready',
            'is_connected',
        ]);

        //Получаем количество игроков
        $playersCount = $players->count();

        //Получаем максимальное количество игроков из настроек
        $maxPlayers = (int) ($room->settings['max_players'] ?? 10);

        //Проверяем минимальное количество игроков
        if ($playersCount < self::MIN_PLAYERS) {
            $errors[] = 'Для запуска необходимо минимум 5 игроков';
        }

        //Проверяем максимальное количество игроков
        if ($playersCount > $maxPlayers) {
            $errors[] = 'Превышено максимальное количество игроков';
        }

        //Проверяем готовность всех игроков
        if ($players->contains(fn ($player) => !$player->is_ready)) {
            $errors[] = 'Не все игроки готовы';
        }

        //Проверяем подключение всех игроков
        if ($players->contains(fn ($player) => !$player->is_connected)) {
            $errors[] = 'Не все игроки подключены';
        }

        return $errors;
    }



    // Формирует список ролей для указанного количества игроков.
    public function getRoles(int $playersCount): array
    {
        // Получаем конфигурацию ролей
        $distribution = self::ROLE_DISTRIBUTION[$playersCount] ?? null;

        // Проверяем, существует ли конфигурация
        if ($distribution === null) {
            throw new \InvalidArgumentException(
                'Для такого количества игроков нет конфигурации ролей'
            );
        }

        $roles = [];

        // Определяем команды для каждой роли
        $teams = [
            'mafia' => 'mafia',
            'don' => 'mafia',
            'doctor' => 'town',
            'commissioner' => 'town',
            'citizen' => 'town',
        ];

        // Формируем список ролей
        foreach ($distribution as $role => $count) {
            for ($i = 0; $i < $count; $i++) {
                $roles[] = [
                    'role' => $role,
                    'team' => $teams[$role],
                ];
            }
        }

        shuffle($roles);

        return $roles;
    }

    // Запускает игру и распределяет роли между игроками.
    public function startGame(Room $room): Game
    {
        return DB::transaction(function () use ($room) {

            // Блокируем строку комнаты на время запуска
            $lockedRoom = Room::query()
                ->whereKey($room->id)
                ->lockForUpdate()
                ->firstOrFail();

            // Проверяем все условия запуска
            $errors = $this->getStartErrors($lockedRoom);

            if (!empty($errors)) {
                throw ValidationException::withMessages([
                    'game' => $errors,
                ]);
            }

            // Получаем игроков комнаты
            $playersQuery = $lockedRoom->players();

            if ($lockedRoom->mode === 'moderator') {
                $playersQuery->where('is_host', false);
            }

            $players = $playersQuery
                ->orderBy('id')
                ->get();

            // Формируем случайное распределение ролей
            $roles = $this->getRoles($players->count());

             // Создаём игровую сессию
            $game = $lockedRoom->games()->create([
                'status' => 'active',
                'phase' => 'night',
                'night_step' => 'mafia',
                'round' => 1,
                'started_at' => now(),
                'phase_started_at' => now(),
            ]);

            // Назначаем каждому игроку его роль
            foreach ($players as $index => $player) {

                $role = $roles[$index];

                $game->players()->create([
                    'room_player_id' => $player->id,
                    'role' => $role['role'],
                    'team' => $role['team'],
                    'is_alive' => true,
                ]);
            }

            // Создаём совещание мафии для первой ночи
            app(MafiaMeetingService::class)->startMeeting($game);

            // Переводим комнату в статус игры
            $lockedRoom->status = 'playing';
            $lockedRoom->save();

            // Возвращаем игру вместе с её участниками
            return $game->load('players');
        });
    }

    public function checkWinner(Game $game): ?string
    {
        // Получаем количество живых игроков мафии
        $aliveMafiaCount = $game->players()
            ->where('is_alive', true)
            ->where('team', 'mafia')
            ->count();

        // Получаем количество живых мирных жителей
        $aliveTownCount = $game->players()
            ->where('is_alive', true)
            ->where('team', 'town')
            ->count();

        // Если мафии больше не осталось — победили мирные
        if ($aliveMafiaCount === 0) {
            return 'town';
        }

        // Если мафии столько же, сколько мирных,
        // победила мафия
        if ($aliveMafiaCount >= $aliveTownCount) {
            return 'mafia';
        }

        // Игра продолжается
        return null;
    }


}
