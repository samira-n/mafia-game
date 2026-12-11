<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\MafiaMeeting;
use App\Models\MafiaProposal;
use App\Services\MafiaMeetingService;
use Illuminate\Http\Request;

class MafiaController extends Controller
{
    /**
     * Создание предложения об убийстве.
     */
    public function propose(
        Request $request,
        MafiaMeetingService $mafiaMeetingService
    ) {
        // Получаем авторизованного игрока.
        $player = $request->attributes->get('roomPlayer');

        // Проверяем входящие данные.
        $validated = $request->validate([
            'target_id' => ['required', 'integer'],
        ]);

        // Получаем активную игру комнаты.
        $game = $player->room->games()
            ->where('status', 'active')
            ->latest('id')
            ->first();

        if (!$game) {
            return response()->json([
                'message' => 'Активная игра не найдена',
            ], 404);
        }

        // Получаем игровую запись текущего игрока.
        $gamePlayer = $game->players()
            ->where('room_player_id', $player->id)
            ->first();

        if (!$gamePlayer) {
            return response()->json([
                'message' => 'Вы не участвуете в этой игре',
            ], 404);
        }

        // Находим совещание текущего раунда.
        $meeting = $game->mafiaMeetings()
            ->where('round', $game->round)
            ->first();

        if (!$meeting) {
            return response()->json([
                'message' => 'Совещание мафии не найдено',
            ], 404);
        }

        // Находим выбранную цель внутри этой игры.
        $target = $game->players()
            ->whereKey($validated['target_id'])
            ->first();

        if (!$target) {
            return response()->json([
                'message' => 'Игрок не найден',
            ], 404);
        }

        // Передаём создание предложения сервису.
        $proposal = $mafiaMeetingService->proposeTarget(
            $meeting,
            $gamePlayer,
            $target
        );

        return response()->json([
            'message' => 'Предложение успешно создано',

            'proposal' => [
                'id' => $proposal->id,
                'proposer_id' => $proposal->proposer_id,
                'target_id' => $proposal->target_id,
                'status' => $proposal->status,
            ],
        ], 201);
    }


    /**
     * Ответ мафиози на предложение.
     */
    public function respond(
        Request $request,
        string $code,
        string $proposal,
        MafiaMeetingService $service
    ) {
        // Получаем авторизованного игрока.
        $player = $request->attributes->get('roomPlayer');

        // Проверяем входящие данные.
        $validated = $request->validate([
            'response' => ['required', 'in:confirm,reject'],
        ]);

        // Получаем активную игру комнаты.
        $game = $player->room->games()
            ->where('status', 'active')
            ->latest('id')
            ->first();

        if (!$game) {
            return response()->json([
                'message' => 'Активная игра не найдена',
            ], 404);
        }

        // Получаем игровую запись текущего игрока.
        $gamePlayer = $game->players()
            ->where('room_player_id', $player->id)
            ->first();

        if (!$gamePlayer) {
            return response()->json([
                'message' => 'Вы не участвуете в этой игре',
            ], 404);
        }

        // Ищем предложение только в текущей игре и раунде.
        $mafiaProposal = MafiaProposal::query()
            ->whereKey($proposal)
            ->whereHas('meeting', function ($query) use ($game) {
                $query->where('game_id', $game->id)
                    ->where('round', $game->round);
            })
            ->first();

        if (!$mafiaProposal) {
            return response()->json([
                'message' => 'Предложение не найдено',
            ], 404);
        }

        // Передаём ответ сервису.
        $result = $service->respondToProposal(
            $mafiaProposal,
            $gamePlayer,
            $validated['response']
        );

        // Получаем актуальное состояние совещания.
        $meeting = MafiaMeeting::findOrFail(
            $result->meeting_id
        );

        return response()->json([
            'message' => 'Ваш ответ принят',

            'proposal' => [
                'id' => $result->id,
                'target_id' => $result->target_id,
                'status' => $result->status,
            ],

            'meeting' => [
                'id' => $meeting->id,
                'status' => $meeting->status,
                'deadline_at' => $meeting->deadline_at,
            ],
        ]);
    }

    /**
     * Получение состояния совещания мафии.
     */
    public function state(Request $request, string $code)
    {
        // Получаем авторизованного игрока.
        $player = $request->attributes->get('roomPlayer');

        // Получаем активную игру комнаты.
        $game = $player->room->games()
            ->where('status', 'active')
            ->latest('id')
            ->first();

        if (!$game) {
            return response()->json([
                'message' => 'Активная игра не найдена',
            ], 404);
        }

        // Получаем игровую запись текущего игрока.
        $gamePlayer = $game->players()
            ->where('room_player_id', $player->id)
            ->first();

        if (!$gamePlayer) {
            return response()->json([
                'message' => 'Вы не участвуете в этой игре',
            ], 404);
        }

        // Проверяем, что игрок жив и принадлежит к мафии.
        if (!$gamePlayer->is_alive || $gamePlayer->team !== 'mafia') {
            return response()->json([
                'message' => 'Доступ разрешён только живым игрокам мафии',
            ], 403);
        }

        // Получаем совещание текущего раунда.
        $meeting = $game->mafiaMeetings()
            ->where('round', $game->round)
            ->first();

        if (!$meeting) {
            return response()->json([
                'message' => 'Совещание мафии не найдено',
            ], 404);
        }

        // Получаем последнее предложение.
        $proposal = $meeting->proposals()
            ->with([
                'proposer.roomPlayer',
                'target.roomPlayer',
                'responses.gamePlayer.roomPlayer',
            ])
            ->latest('id')
            ->first();

        // Вычисляем оставшееся время.
        $remainingSeconds = 0;

        if ($meeting->status === 'open') {
            $remainingSeconds = max(
                0,
                now()->diffInSeconds($meeting->deadline_at, false)
            );
        }

        return response()->json([
            'meeting' => [
                'id' => $meeting->id,
                'status' => $meeting->status,
                'started_at' => $meeting->started_at,
                'deadline_at' => $meeting->deadline_at,
                'remaining_seconds' => $remainingSeconds,
            ],

            'proposal' => $proposal ? [
                'id' => $proposal->id,

                'proposer_id' => $proposal->proposer_id,
                'target_id' => $proposal->target_id,

                'proposer' => [
                    'id' => $proposal->proposer_id,
                    'nickname' => $proposal->proposer->roomPlayer->nickname,
                ],

                'target' => [
                    'id' => $proposal->target_id,
                    'nickname' => $proposal->target->roomPlayer->nickname,
                ],

                'status' => $proposal->status,

                'responses' => $proposal->responses->map(function ($response) {
                    return [
                        'game_player_id' => $response->game_player_id,
                        'nickname' => $response->gamePlayer->roomPlayer->nickname,
                        'response' => $response->response,
                        'responded_at' => $response->responded_at,
                    ];
                })->values(),
            ] : null,
        ]);
    }
}
