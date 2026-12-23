<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Room;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use App\Models\RoomPlayer;
use Illuminate\Support\Facades\DB;
use App\Services\GameService;
use App\Services\VotingService;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use App\Models\GamePlayer;
use App\Services\MafiaMeetingService;
use App\Services\NightTurnService;

class RoomController extends Controller
{
    
    public function store(Request $request)
    {
        //Проверяем входящие данные
        $validated = $request->validate([
            'host_nickname' => [
                'required',
                'string',
                'min:2',
                'max:20',
            ],

            'avatar' => ['nullable', 'string', 'max:3000000'],

            'mode' => [
                'required',
                Rule::in(['automatic', 'moderator']),
            ],

            'settings' => [
                'sometimes',
                'array',
            ],

            'settings.max_players' => [
                'sometimes',
                'integer',
                'min:5',
                'max:12',
            ],

            'settings.voting_time' => [
                'sometimes',
                'integer',
                'min:15',
                'max:300',
            ],

            'settings.discussion_time' => [
                'sometimes',
                'integer',
                'min:30',
                'max:600',
            ],
        ]);

        //Настройки комнаты по умолчанию
        $settings = array_merge([
            'max_players' => 10,
            'voting_time' => 60,
            'discussion_time' => 180,
        ], $validated['settings'] ?? []);

        //Генерируем токен владельца
        $hostToken = bin2hex(random_bytes(32));

        //Генерируем токен игрока только для automatic
        $playerToken = null;

        if ($validated['mode'] === 'automatic') {
            $playerToken = bin2hex(random_bytes(32));
            $hostToken = $playerToken;
        }

        //Создаём комнату и при необходимости игрока
        $room = DB::transaction(function () use (
            $validated,
            $settings,
            $hostToken,
            $playerToken,
        ) {
            // Генерируем уникальный код комнаты
            do {
                $code = strtoupper(Str::random(6));
            } while (Room::where('code', $code)->exists());

            // Создаём комнату
            $avatarPath = $this->storeAvatar($validated['avatar'] ?? null);

            $room = Room::create([
                'code' => $code,
                'host_nickname' => $validated['host_nickname'],
                'host_token_hash' => hash('sha256', $hostToken),
                'mode' => $validated['mode'],
                'status' => 'waiting',
                'settings' => $settings,
                'host_avatar' => $avatarPath,
            ]);

            // В automatic создатель становится первым игроком
            if ($playerToken !== null) {
                $room->players()->create([
                    'nickname' => $validated['host_nickname'],
                    'token_hash' => hash('sha256', $playerToken),
                    'is_host' => true,
                    'last_seen_at' => now(),
                    'avatar' => $avatarPath,
                ]);
            }

            return $room;
        });

        //Формируем ответ
        $response = [
            'message' => 'Комната успешно создана',
            'room' => [
                'id' => $room->id,
                'code' => $room->code,
                'host_nickname' => $room->host_nickname,
                'mode' => $room->mode,
                'status' => $room->status,
                'settings' => $room->settings,
            ],
            'host_token' => $hostToken,
        ];

        // Токен игрока возвращаем только в automatic
        if ($playerToken !== null) {
            $response['player_token'] = $playerToken;
        }

        return response()->json($response, 201);
    }


    public function show(string $code)
    {
        // Ищем комнату по коду
        $room = Room::where('code', strtoupper($code))->first();

        // Если комната не найдена
        if (!$room) {
            return response()->json([
                'message' => 'Комната не найдена',
            ], 404);
        }

        // Получаем участников комнаты
        $players = $room->players()
            ->select('id', 'nickname', 'is_ready', 'is_connected', 'is_host', 'avatar')
            ->orderBy('id', 'asc')
            ->get();

        // Формируем ответ
        return response()->json([
            'room' => [
                'code' => $room->code,
                'host_nickname' => $room->host_nickname,
                'host_avatar' => $room->host_avatar,
                'mode' => $room->mode,
                'status' => $room->status,
                'players_count' => $players->count(),
                'players' => $players,
                'settings' => $room->settings,
            ],
        ]);
    }


    public function join(Request $request, string $code)
    {
        //Проверяем никнейм
        $validated = $request->validate([
            'nickname' => [
                'required',
                'string',
                'min:2',
                'max:20',
            ],

            'avatar' => ['nullable', 'string', 'max:3000000'],
        ]);

        // 2. Ищем комнату
        $room = Room::where('code', strtoupper($code))->first();

        if (!$room) {
            return response()->json([
                'message' => 'Комната не найдена',
            ], 404);
        }

        //Проверяем статус комнаты
        if ($room->status !== 'waiting') {
            return response()->json([
                'message' => 'Игра уже началась или комната закрыта',
            ], 409);
        }

        //Проверяем, не занят ли никнейм
        $nicknameExists = $room->players()
            ->whereRaw('LOWER(nickname) = ?', [
                mb_strtolower($validated['nickname'])
            ])
            ->exists();

        if ($nicknameExists) {
            return response()->json([
                'message' => 'Этот никнейм уже занят',
            ], 409);
        }

        //Проверяем количество участников
        $playersCount = $room->players()->count();

        if ($playersCount >= $room->settings['max_players']) {
            return response()->json([
                'message' => 'В комнате нет свободных мест',
            ], 409);
        }

        //Генерируем токен игрока
        $playerToken = bin2hex(random_bytes(32));

        //Создаём участника комнаты
        $avatarPath = $this->storeAvatar($validated['avatar'] ?? null);

        $player = $room->players()->create([
            'nickname' => $validated['nickname'],
            'token_hash' => hash('sha256', $playerToken),
            'is_ready' => false,
            'is_connected' => true,
            'last_seen_at' => now(),
            'avatar' => $avatarPath,
        ]);

        //Возвращаем ответ
        return response()->json([
            'message' => 'Вы успешно присоединились к комнате',
            'player' => [
                'id' => $player->id,
                'nickname' => $player->nickname,
                'is_ready' => $player->is_ready,
                'is_connected' => $player->is_connected,
            ],
            'player_token' => $playerToken,
        ], 201);
    }

    public function me(Request $request)
    {
        // Получаем игрока, которого определил Middleware
        $player = $request->attributes->get('roomPlayer');

        return response()->json([
            'player' => [
                'id' => $player->id,
                'nickname' => $player->nickname,
                'is_ready' => $player->is_ready,
                'is_connected' => $player->is_connected,
            ],
        ]);
    }

    public function reconnect(Request $request)
    {
        //Получаем авторизованного игрока из middleware
        $player = $request->attributes->get('roomPlayer');

        //Отмечаем игрока как подключённого
        $player->is_connected = true;
        $player->last_seen_at = now();
        $player->disconnected_at = null;
        $player->save();

        return response()->json([
            'message' => 'Вы успешно переподключились к комнате',
            'player' => [
                'id' => $player->id,
                'nickname' => $player->nickname,
                'is_ready' => $player->is_ready,
                'is_connected' => $player->is_connected,
            ],
            'room' => [
                'code' => $player->room->code,
                'status' => $player->room->status,
            ],
        ]);
    }

    public function ready(Request $request)
    {
        //Получаем авторизованного игрока
        $player = $request->attributes->get('roomPlayer');

        //Получаем комнату игрока
        $room = $player->room;

        //Проверяем, что игра ещё не началась
        if ($room->status !== 'waiting') {
            return response()->json([
                'message' => 'Нельзя изменить готовность: игра уже началась',
            ], 409);
        }

        //Проверяем переданное значение
        $validated = $request->validate([
            'is_ready' => ['required', 'boolean'],
        ]);

        //Обновляем готовность
        $player->is_ready = $validated['is_ready'];
        $player->save();

        return response()->json([
            'message' => 'Статус готовности обновлён',
            'player' => [
                'id' => $player->id,
                'nickname' => $player->nickname,
                'is_ready' => $player->is_ready,
            ],
        ]);
    }

    public function hostInfo(Request $request)
    {
        //Получаем комнату, найденную middleware
        $room = $request->attributes->get('hostRoom');

        return response()->json([
            'message' => 'Авторизация ведущего успешна',
            'room' => [
                'id' => $room->id,
                'code' => $room->code,
                'host_nickname' => $room->host_nickname,
                'mode' => $room->mode,
                'status' => $room->status,
            ],
        ]);
    }

    public function start(Request $request, GameService $gameService)
    {
        // Получаем комнату из middleware
        $room = $request->attributes->get('hostRoom');

        // Запускаем игру
        $game = $gameService->startGame($room);

        return response()->json([
            'message' => 'Игра успешно началась',
            'game' => [
                'id' => $game->id,
                'status' => $game->status,
                'phase' => $game->phase,
                'round' => $game->round,
                'players_count' => $game->players->count(),
            ],
        ], 201);
    }

    /**
     * Ставит игру на паузу.
     */
    public function pause(Request $request)
    {
        $room = $request->attributes->get('hostRoom');

        $result = DB::transaction(function () use ($room) {

            // Блокируем активную игру.
            $game = $room->games()
                ->where('status', 'active')
                ->latest('id')
                ->lockForUpdate()
                ->first();

            if (!$game) {
                return [
                    'success' => false,
                    'message' => 'Активная игра не найдена.',
                    'status' => 404,
                ];
            }

            // Проверяем, не стоит ли игра уже на паузе.
            if ($game->paused_at !== null) {
                return [
                    'success' => false,
                    'message' => 'Игра уже находится на паузе.',
                    'status' => 409,
                ];
            }

            // Ставим игру на паузу.
            $game->paused_at = now();
            $game->remaining_seconds = null;
            $game->save();

            return [
                'success' => true,
                'game' => $game,
            ];
        });

        if (!$result['success']) {
            return response()->json([
                'message' => $result['message'],
            ], $result['status']);
        }

        return response()->json([
            'message' => 'Игра поставлена на паузу.',
            'game' => [
                'status' => $result['game']->status,
                'paused_at' => $result['game']->paused_at,
                'remaining_seconds' => $result['game']->remaining_seconds,
            ],
        ]);
    }

        /**
     * Возобновляет игру после паузы.
     */
    public function resume(Request $request)
    {
        $room = $request->attributes->get('hostRoom');

        $result = DB::transaction(function () use ($room) {

            // Блокируем активную игру.
            $game = $room->games()
                ->where('status', 'active')
                ->latest('id')
                ->lockForUpdate()
                ->first();

            if (!$game) {
                return [
                    'success' => false,
                    'message' => 'Активная игра не найдена.',
                    'status' => 404,
                ];
            }

            // Проверяем, находится ли игра на паузе.
            if ($game->paused_at === null) {
                return [
                    'success' => false,
                    'message' => 'Игра не находится на паузе.',
                    'status' => 409,
                ];
            }

            // Снимаем игру с паузы.
            $game->paused_at = null;
            $game->remaining_seconds = null;
            $game->save();

            return [
                'success' => true,
                'game' => $game,
            ];
        });

        if (!$result['success']) {
            return response()->json([
                'message' => $result['message'],
            ], $result['status']);
        }

        return response()->json([
            'message' => 'Игра возобновлена.',
            'game' => [
                'status' => $result['game']->status,
                'paused_at' => null,
            ],
        ]);
    }
    
    public function gameInfo(Request $request)
    {
        // Получаем авторизованного игрока
        $player = $request->attributes->get('roomPlayer');

        // Получаем последнюю игру комнаты независимо от её статуса
        $game = $player->room->games()
            ->latest('id')
            ->first();

        if (!$game) {
            return response()->json([
                'message' => 'Игра не найдена',
            ], 404);
        }

        // Проверяем, что игрок действительно участвовал в этой игре
        $isParticipant = $game->players()
            ->where('room_player_id', $player->id)
            ->exists();

        if (!$isParticipant) {
            return response()->json([
                'message' => 'Вы не участвуете в этой игре',
            ], 404);
        }

        // Получаем участников, не загружая их роли и команды
        $players = $game->players()
            ->with('roomPlayer:id,nickname,avatar,is_host')
            ->get(['id', 'room_player_id', 'is_alive', 'left_at']);

        return response()->json([
            'host' => [
                'nickname' => $player->room->host_nickname,
                'avatar' => $player->room->host_avatar,
            ],
            'game' => [
                'id' => $game->id,
                'status' => $game->status,
                'phase' => $game->phase,
                'night_step' => $game->night_step,
                'round' => $game->round,
                'winner' => $game->winner,
                'started_at' => $game->started_at,
                'phase_started_at' => $game->phase_started_at,
                'transition_started_at' => $game->transition_started_at,
                'server_time' => now()->toISOString(),
                'paused_at' => $game->paused_at,
                'remaining_seconds' => $game->remaining_seconds,
                'finished_at' => $game->finished_at,
                'players_count' => $players->count(),

                'players' => $players->map(function ($gamePlayer) {
                    return [
                        'id' => $gamePlayer->id,
                        'nickname' => $gamePlayer->roomPlayer->nickname,
                        'avatar' => $gamePlayer->roomPlayer->avatar,
                        'is_alive' => $gamePlayer->is_alive,
                        'is_host' => $gamePlayer->roomPlayer->is_host,
                        'left_at' => $gamePlayer->left_at,
                    ];
                }),
            ],
        ]);
    }


    public function myGameInfo(Request $request)
    {
        // Получаем авторизованного игрока
        $player = $request->attributes->get('roomPlayer');

        // Ищем активную игру в комнате
        $game = $player->room->games()
            ->where('status', 'active')
            ->latest('id')
            ->first();

        if (!$game) {
            return response()->json([
                'message' => 'Активная игра не найдена',
            ], 404);
        }

        // Находим игровую запись именно этого игрока
        $gamePlayer = $game->players()
            ->where('room_player_id', $player->id)
            ->first(['id', 'role', 'team', 'is_alive']);

        if (!$gamePlayer) {
            return response()->json([
                'message' => 'Вы не участвуете в этой игре',
            ], 404);
        }

        return response()->json([
            'player' => [
                'role' => $gamePlayer->role,
                'team' => $gamePlayer->team,
                'is_alive' => $gamePlayer->is_alive,
            ],
        ]);
    }

    
    public function hostGameInfo(Request $request)
    {
        // Получаем комнату из middleware ведущего
        $room = $request->attributes->get('hostRoom');

        // В automatic создатель является игроком,
        // поэтому ему нельзя показывать все роли
        if ($room->mode !== 'moderator') {
            return response()->json([
                'message' => 'Полная информация об игре доступна только ведущему в режиме moderator',
            ], 403);
        }

        // Получаем последнюю игру независимо от статуса
        $game = $room->games()
            ->latest('id')
            ->first();

        if (!$game) {
            return response()->json([
                'message' => 'Игра не найдена',
            ], 404);
        }

        // Получаем всех участников вместе с их никнеймами
        $players = $game->players()
        ->with('roomPlayer:id,nickname,avatar')
        ->get([
            'id',
            'room_player_id',
            'role',
            'team',
            'is_alive',
            'left_at',
        ]);

        // Публичное состояние голосования для ведущего.
        $votingState = null;

        if ($game->phase === 'voting') {
            $votes = \App\Models\Vote::with([
                'voter.roomPlayer',
                'target.roomPlayer',
            ])
                ->where('game_id', $game->id)
                ->where('round', $game->round)
                ->get();

            $publicVotes = $votes->map(function ($vote) {
                return [
                    'voter_id' => $vote->voter_id,
                    'voter_nickname' => $vote->voter?->roomPlayer?->nickname,
                    'target_id' => $vote->target_id,
                    'target_nickname' => $vote->target?->roomPlayer?->nickname,
                    'abstained' => $vote->target_id === null,
                    'is_confirmed' => $vote->is_confirmed,
                ];
            })->values();

            $alivePlayers = $players
                ->where('is_alive', true)
                ->whereNull('left_at');

            $votedPlayerIds = $votes->pluck('voter_id');

            $pendingPlayers = $alivePlayers
                ->whereNotIn('id', $votedPlayerIds)
                ->map(function ($alivePlayer) {
                    return [
                        'player_id' => $alivePlayer->id,
                        'nickname' => $alivePlayer->roomPlayer?->nickname,
                    ];
                })
                ->values();

            $confirmedCount = $votes->where('is_confirmed', true)->count();
            $aliveCount = $alivePlayers->count();

            $votingState = [
                'phase' => $game->phase,
                'round' => $game->round,
                'votes' => $publicVotes,
                'pending_players' => $pendingPlayers,
                'selected_count' => $votes->count(),
                'confirmed_count' => $confirmedCount,
                'alive_count' => $aliveCount,
                'voting_completed' => $confirmedCount === $aliveCount,
            ];
        }

        return response()->json([
            'host' => [
                'nickname' => $room->host_nickname,
                'avatar' => $room->host_avatar,
            ],
            'game' => [
                'id' => $game->id,
                'status' => $game->status,
                'phase' => $game->phase,
                'night_step' => $game->night_step,
                'round' => $game->round,
                'winner' => $game->winner,
                'started_at' => $game->started_at,
                'phase_started_at' => $game->phase_started_at,
                'transition_started_at' => $game->transition_started_at,
                'server_time' => now()->toISOString(),
                'paused_at' => $game->paused_at,
                'remaining_seconds' => $game->remaining_seconds,
                'finished_at' => $game->finished_at,
                'players_count' => $players->count(),

                'players' => $players->map(function ($gamePlayer) {
                    return [
                        'id' => $gamePlayer->id,
                        'nickname' => $gamePlayer->roomPlayer->nickname,
                        'avatar' => $gamePlayer->roomPlayer->avatar,
                        'role' => $gamePlayer->role,
                        'team' => $gamePlayer->team,
                        'is_alive' => $gamePlayer->is_alive,
                        'left_at' => $gamePlayer->left_at,
                    ];
                }),
                'voting_state' => $votingState,
            ],
        ]);
    }


    public function heartbeat(Request $request)
    {
        // Получаем авторизованного игрока
        $player = $request->attributes->get('roomPlayer');

        // Обновляем время последней активности
        $player->last_seen_at = now();

        // Если игрок возвращается после отключения,
        // восстанавливаем подключение
        $player->is_connected = true;
        $player->disconnected_at = null;

        $player->save();

        return response()->json([
            'message' => 'Сигнал активности получен',
            'player' => [
                'id' => $player->id,
                'nickname' => $player->nickname,
                'is_connected' => $player->is_connected,
                'last_seen_at' => $player->last_seen_at,
            ],
        ]);
    }

    
    public function vote(
        Request $request,
        VotingService $votingService
    ) {
        // Получаем авторизованного игрока
        $player = $request->attributes->get('roomPlayer');

        // Проверяем переданные данные
        $validated = $request->validate([
            'target_id' => ['present', 'nullable', 'integer'],
        ]);

        // Получаем активную игру комнаты
        $game = $player->room->games()
            ->where('status', 'active')
            ->latest('id')
            ->first();

        if (!$game) {
            return response()->json([
                'message' => 'Активная игра не найдена',
            ], 404);
        }

        // Находим игровую запись текущего игрока
        $gamePlayer = $game->players()
            ->where('room_player_id', $player->id)
            ->first();

        if (!$gamePlayer) {
            return response()->json([
                'message' => 'Вы не участвуете в этой игре',
            ], 404);
        }

        // Передаём голос в сервис
        $vote = $votingService->selectVote(
            $game,
            $gamePlayer,
            $validated['target_id']
        );

        return response()->json([
            'message' => 'Предварительный голос сохранён',
            'vote' => [
                'id' => $vote->id,
                'target_id' => $vote->target_id,
                'round' => $vote->round,
                'is_confirmed' => $vote->is_confirmed,
            ],
        ]);
    }

    public function confirmVote(Request $request, VotingService $votingService)
    {
        $player = $request->attributes->get('roomPlayer');

        $game = $player->room->games()
            ->where('status', 'active')
            ->latest('id')
            ->first();

        if (!$game) {
            return response()->json([
                'message' => 'Активная игра не найдена',
            ], 404);
        }

        $gamePlayer = $game->players()
            ->where('room_player_id', $player->id)
            ->first();

        if (!$gamePlayer) {
            return response()->json([
                'message' => 'Игрок не найден в текущей игре',
            ], 404);
        }

        $result = $votingService->confirmVote($game, $gamePlayer);

        return response()->json([
            'message' => 'Голос подтверждён',
            'vote' => [
                'id' => $result['vote']->id,
                'target_id' => $result['vote']->target_id,
                'is_confirmed' => $result['vote']->is_confirmed,
            ],
            'voting_completed' => $result['voting_completed'],
            'resolution' => $result['resolution'],
        ]);
    }

    public function cancelVote(Request $request, VotingService $votingService)
    {
        $player = $request->attributes->get('roomPlayer');

        $game = $player->room->games()
            ->where('status', 'active')
            ->latest('id')
            ->first();

        if (!$game) {
            return response()->json([
                'message' => 'Активная игра не найдена',
            ], 404);
        }

        $gamePlayer = $game->players()
            ->where('room_player_id', $player->id)
            ->first();

        if (!$gamePlayer) {
            return response()->json([
                'message' => 'Игрок не найден в текущей игре',
            ], 404);
        }

        $votingService->cancelVote($game, $gamePlayer);

        return response()->json([
            'message' => 'Предварительный голос отменён',
        ]);
    }

    public function votingState(Request $request)
    {
        $player = $request->attributes->get('roomPlayer');

        $game = $player->room->games()
            ->where('status', 'active')
            ->latest('id')
            ->first();

        if (!$game) {
            return response()->json([
                'message' => 'Активная игра не найдена',
            ], 404);
        }

        $gamePlayer = $game->players()
            ->where('room_player_id', $player->id)
            ->first();

        if (!$gamePlayer) {
            return response()->json([
                'message' => 'Игрок не найден в текущей игре',
            ], 404);
        }

        $votes = \App\Models\Vote::with([
            'voter.roomPlayer',
            'target.roomPlayer',
        ])
            ->where('game_id', $game->id)
            ->where('round', $game->round)
            ->get();

        $publicVotes = $votes->map(function ($vote) {
            return [
                'voter_id' => $vote->voter_id,
                'voter_nickname' => $vote->voter?->roomPlayer?->nickname,
                'target_id' => $vote->target_id,
                'target_nickname' => $vote->target?->roomPlayer?->nickname,
                'abstained' => $vote->target_id === null,
                'is_confirmed' => $vote->is_confirmed,
            ];
        })->values();

        $alivePlayers = $game->players()
            ->with('roomPlayer')
            ->where('is_alive', true)
            ->whereNull('left_at')
            ->get();

        $votedPlayerIds = $votes->pluck('voter_id');

        $pendingPlayers = $alivePlayers
            ->whereNotIn('id', $votedPlayerIds)
            ->map(function ($alivePlayer) {
                return [
                    'player_id' => $alivePlayer->id,
                    'nickname' => $alivePlayer->roomPlayer?->nickname,
                ];
            })
            ->values();

        return response()->json([
            'phase' => $game->phase,
            'round' => $game->round,
            'votes' => $publicVotes,
            'pending_players' => $pendingPlayers,
            'selected_count' => $votes->count(),
            'confirmed_count' => $votes->where('is_confirmed', true)->count(),
            'alive_count' => $alivePlayers->count(),
            'voting_completed' => $votes->where('is_confirmed', true)->count()
                === $alivePlayers->count(),
        ]);
    }

    public function transferHost(Request $request)
    {
        // Получаем комнату из middleware ведущего
        $room = $request->attributes->get('hostRoom');

        // Проверяем переданный ID участника
        $validated = $request->validate([
            'target_player_id' => ['required', 'integer'],
        ]);

        $result = DB::transaction(function () use ($room, $validated) {
            // Блокируем комнату на время передачи прав
            $lockedRoom = Room::whereKey($room->id)
                ->lockForUpdate()
                ->firstOrFail();

            // Передавать права можно только до начала игры
            if ($lockedRoom->status !== 'waiting') {
                return [
                    'success' => false,
                    'message' => 'Передавать права можно только до начала игры.',
                ];
            }

            // Ищем выбранного участника
            $player = $lockedRoom->players()
                ->whereKey($validated['target_player_id'])
                ->where('is_host', false)
                ->first();

            if (!$player) {
                return [
                    'success' => false,
                    'message' => 'Участник не найден в этой комнате.',
                ];
            }

            // Снимаем права администратора с прежнего участника
            $lockedRoom->players()
                ->where('is_host', true)
                ->update(['is_host' => false]);

            // Назначаем нового администратора
            $player->is_host = true;
            $player->save();

            // Обновляем данные администратора комнаты
            $lockedRoom->host_nickname = $player->nickname;
            $lockedRoom->host_token_hash = $player->token_hash;
            $lockedRoom->save();

            return [
                'success' => true,
                'nickname' => $player->nickname,
            ];
        });

        if (!$result['success']) {
            return response()->json([
                'message' => $result['message'],
            ], 409);
        }

        return response()->json([
            'message' => 'Права администратора успешно переданы.',
            'host_nickname' => $result['nickname'],
        ]);
    }


    /**
     * Удаление участника из комнаты владельцем или ведущим.
     */
    public function removePlayer(Request $request, string $code, int $player)
    {
        $room = $request->attributes->get('hostRoom');

        $result = DB::transaction(function () use ($room, $player) {
            // Блокируем комнату на время операции.
            $lockedRoom = Room::whereKey($room->id)
                ->lockForUpdate()
                ->firstOrFail();

            // Удалять игроков можно только до начала игры.
            if ($lockedRoom->status !== 'waiting') {
                return [
                    'success' => false,
                    'message' => 'Удалять игроков можно только до начала игры.',
                    'status' => 409,
                ];
            }

            // Ищем участника именно в этой комнате.
            $targetPlayer = RoomPlayer::where('room_id', $lockedRoom->id)
                ->whereKey($player)
                ->lockForUpdate()
                ->first();

            if (!$targetPlayer) {
                return [
                    'success' => false,
                    'message' => 'Участник не найден в этой комнате.',
                    'status' => 404,
                ];
            }

            // Нельзя удалить владельца или ведущего.
            if ($targetPlayer->is_host) {
                return [
                    'success' => false,
                    'message' => 'Нельзя удалить владельца комнаты или ведущего.',
                    'status' => 403,
                ];
            }

            $nickname = $targetPlayer->nickname;

            // Удаляем запись участника.
            // Его старый токен после этого перестанет работать.
            $targetPlayer->delete();

            return [
                'success' => true,
                'nickname' => $nickname,
            ];
        });

        if (!$result['success']) {
            return response()->json([
                'message' => $result['message'],
            ], $result['status']);
        }

        return response()->json([
            'message' => "Игрок {$result['nickname']} удалён из комнаты.",
            'nickname' => $result['nickname'],
        ]);
    }


    public function leaveHost(Request $request)
    {
        // Получаем комнату из middleware ведущего
        $room = $request->attributes->get('hostRoom');

        $result = DB::transaction(function () use ($room) {
            $lockedRoom = Room::whereKey($room->id)
                ->lockForUpdate()
                ->firstOrFail();

            // Если игра уже началась — удаляем игру и комнату
            if ($lockedRoom->status !== 'waiting') {
                $lockedRoom->games()->delete();
                $lockedRoom->delete();

                return [
                    'success' => true,
                    'room_deleted' => true,
                ];
            }

            // Получаем всех участников, кроме текущего администратора.
            $players = $lockedRoom->players()
                ->where('is_host', false)
                ->get();

            // Если участников больше нет — удаляем комнату
            if ($players->isEmpty()) {
                $lockedRoom->delete();

                return [
                    'success' => true,
                    'room_deleted' => true,
                ];
            }

            // Выбираем случайного нового администратора
            $newHost = $players->random();

            // Удаляем запись прежнего ведущего, если она существует.
            // Это важно для moderator, когда ведущему ранее передали права.
            $lockedRoom->players()
                ->where('is_host', true)
                ->delete();

            // Назначаем нового администратора
            $newHost->is_host = true;
            $newHost->save();

            // Обновляем данные комнаты
            $lockedRoom->host_nickname = $newHost->nickname;
            $lockedRoom->host_token_hash = $newHost->token_hash;
            $lockedRoom->save();

            return [
                'success' => true,
                'room_deleted' => false,
                'new_host_nickname' => $newHost->nickname,
            ];
        });

        if (!$result['success']) {
            return response()->json([
                'message' => $result['message'],
            ], 409);
        }

        return response()->json([
            'message' => $result['room_deleted']
                ? 'Комната удалена, так как участников не осталось.'
                : 'Права администратора переданы новому участнику.',
            'room_deleted' => $result['room_deleted'],
            'new_host_nickname' => $result['new_host_nickname'] ?? null,
        ]);
    }

    public function leave(
        Request $request,
        GameService $gameService,
        MafiaMeetingService $mafiaMeetingService,
        NightTurnService $nightTurnService
    ) {
        $player = $request->attributes->get('roomPlayer');

        $result = DB::transaction(function () use ($player, $gameService) {

            $room = Room::whereKey($player->room_id)
                ->lockForUpdate()
                ->firstOrFail();

            // Находим активную игру.
            $game = $room->games()
                ->latest('id')
                ->lockForUpdate()
                ->first();

            // Если игра ещё не началась.
            if (!$game) {

                if ($room->status !== 'waiting') {
                    return [
                        'success' => false,
                        'message' => 'Невозможно покинуть эту комнату.',
                    ];
                }

                // Администратор automatic-комнаты.
                if ($player->is_host && $room->mode === 'automatic') {

                    $players = $room->players()
                        ->where('id', '!=', $player->id)
                        ->get();

                    if ($players->isEmpty()) {
                        $room->delete();

                        return [
                            'success' => true,
                            'room_deleted' => true,
                        ];
                    }

                    $newHost = $players->random();

                    $player->is_host = false;
                    $player->save();

                    $newHost->is_host = true;
                    $newHost->save();

                    $room->host_nickname = $newHost->nickname;
                    $room->host_token_hash = $newHost->token_hash;
                    $room->save();

                    RoomPlayer::whereKey($player->id)->delete();

                    return [
                        'success' => true,
                        'room_deleted' => false,
                        'message' => 'Административные права переданы другому участнику.',
                    ];
                }

                if ($player->is_host) {
                    return [
                        'success' => false,
                        'message' => 'Ведущий должен покидать комнату через специальный метод.',
                    ];
                }

                RoomPlayer::whereKey($player->id)->delete();

                return [
                    'success' => true,
                    'room_deleted' => false,
                ];
            }

            // Во время игры выход ведущего moderator запрещён.
            if ($player->is_host && $room->mode === 'moderator') {
                return [
                    'success' => false,
                    'message' => 'Ведущий не может покинуть активную игру.',
                ];
            }

            // Находим игровую запись участника.
            $gamePlayer = $game->players()
                ->where('room_player_id', $player->id)
                ->lockForUpdate()
                ->first();

            if (!$gamePlayer) {
                return [
                    'success' => false,
                    'message' => 'Вы не участвуете в этой игре.',
                ];
            }

            // Если игрок уже покинул игру.
            if ($gamePlayer->left_at !== null) {
                return [
                    'success' => false,
                    'message' => 'Вы уже покинули игру.',
                ];
            }

            // Исключаем игрока из партии.
            $gamePlayer->update([
                'is_alive' => false,
                'left_at' => now(),
            ]);

            // Передаём административные права создателя automatic-комнаты.
            if ($player->is_host && $room->mode === 'automatic') {

                $newHostCandidates = $game->players()
                    ->whereNull('left_at')
                    ->where('id', '!=', $gamePlayer->id)
                    ->with('roomPlayer')
                    ->get()
                    ->filter(fn ($gp) => $gp->roomPlayer !== null);

                $newHostGamePlayer = $newHostCandidates->isNotEmpty()
                    ? $newHostCandidates->random()
                    : null;

                if ($newHostGamePlayer) {

                    $newHost = $newHostGamePlayer->roomPlayer;

                    $room->players()
                        ->where('is_host', true)
                        ->update(['is_host' => false]);

                    $newHost->is_host = true;
                    $newHost->save();

                    $room->host_nickname = $newHost->nickname;
                    $room->host_token_hash = $newHost->token_hash;
                    $room->save();

                } else {

                    // Если живых участников не осталось,
                    // отзываем старый административный токен.
                    $room->host_token_hash = hash('sha256', Str::random(64));
                    $room->save();

                    $player->is_host = false;
                    $player->save();
                }
            }

            // Проверяем, завершилась ли игра после выхода.
            $winner = $gameService->checkWinner($game);

            if ($winner !== null) {
                $game->update([
                    'status' => 'finished',
                    'winner' => $winner,
                    'finished_at' => now(),
                    'night_step' => null,
                ]);
            }

            // Проверяем, остались ли участники в комнате.
            $remainingPlayers = $game->players()
                ->whereNull('left_at')
                ->count();

            if ($remainingPlayers === 0) {
                // Сначала удаляем партии, чтобы не нарушить внешний ключ.
                $room->games()->delete();

                // Затем удаляем саму комнату.
                $room->delete();

                return [
                    'success' => true,
                    'room_deleted' => true,
                    'game_finished' => true,
                ];
            }

            return [
                'success' => true,
                'room_deleted' => false,
                'game_id' => $game->id,
                'game_finished' => $winner !== null,
            ];
        });

        if (!$result['success']) {
            return response()->json([
                'message' => $result['message'],
            ], 409);
        }

        // Обрабатываем незавершённое совещание мафии.
        if (!empty($result['game_id']) && empty($result['game_finished'])) {

            $gamePlayer = GamePlayer::query()
                ->where('game_id', $result['game_id'])
                ->where('room_player_id', $player->id)
                ->first();

            if ($gamePlayer) {
                $meeting = $mafiaMeetingService->handlePlayerLeaving($gamePlayer);

                if ($meeting && $meeting->status === 'completed') {
                    $game = $gamePlayer->game;

                    $nightTurnService->afterMafiaMeeting($game);
                }
            }
        }

        return response()->json([
            'message' => !empty($result['room_deleted'])
                ? 'Комната удалена.'
                : 'Вы успешно покинули игру.',
            'room_deleted' => $result['room_deleted'] ?? false,
        ]);
    }

    /**
     * Сохраняет аватар игрока в публичное хранилище.
     */
    private function storeAvatar(?string $avatar): ?string
    {
        if (!$avatar) {
            return null;
        }

        // Стандартные аватары уже находятся в public.
        $defaultAvatars = [
            '/avatars/male.png',
            '/avatars/female.png',
        ];

        if (in_array($avatar, $defaultAvatars, true)) {
            return $avatar;
        }

        // Проверяем формат Base64 Data URL.
        if (!preg_match(
            '/^data:image\/(png|jpeg|webp);base64,([A-Za-z0-9+\/=\r\n]+)$/',
            $avatar,
            $matches
        )) {
            throw ValidationException::withMessages([
                'avatar' => 'Недопустимый формат аватара.',
            ]);
        }

        // Декодируем изображение.
        $imageData = base64_decode($matches[2], true);

        if ($imageData === false || strlen($imageData) > 2 * 1024 * 1024) {
            throw ValidationException::withMessages([
                'avatar' => 'Изображение не должно превышать 2 МБ.',
            ]);
        }

        // Проверяем реальный MIME-тип изображения.
        $imageInfo = @getimagesizefromstring($imageData);

        $extensions = [
            'image/png' => 'png',
            'image/jpeg' => 'jpg',
            'image/webp' => 'webp',
        ];

        $mimeType = $imageInfo['mime'] ?? null;

        if (!isset($extensions[$mimeType])) {
            throw ValidationException::withMessages([
                'avatar' => 'Разрешены только PNG, JPEG и WEBP.',
            ]);
        }

        // Генерируем уникальное имя и сохраняем файл.
        $path = 'avatars/' . Str::uuid() . '.' . $extensions[$mimeType];

        Storage::disk('public')->put($path, $imageData);

        return $path;
    }

}
