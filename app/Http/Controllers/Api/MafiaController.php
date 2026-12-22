<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\MafiaMeeting;
use App\Models\MafiaProposal;
use App\Services\MafiaMeetingService;
use Illuminate\Http\Request;
use App\Services\NightTurnService;

class MafiaController extends Controller
{
    /**
     * Создание предложения об убийстве.
     */
    public function propose(
        Request $request,
        MafiaMeetingService $mafiaMeetingService,
        NightTurnService $nightTurnService
    ) {
        // Получаем авторизованного игрока.
        $player = $request->attributes->get('roomPlayer');

        // Проверяем входящие данные.
        $validated = $request->validate([
            'proposal_type' => ['sometimes', 'required', 'in:kill,no_kill'],
            'target_id' => [
                'nullable',
                'integer',
                'required_unless:proposal_type,no_kill',
                'prohibited_if:proposal_type,no_kill',
            ],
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

        // Определяем тип предложения.
        $proposalType = $validated['proposal_type'] ?? 'kill';

        // Создаём предложение в зависимости от типа.
        if ($proposalType === 'no_kill') {
            $proposal = $mafiaMeetingService->proposeNoKill(
                $meeting,
                $gamePlayer
            );
        } else {
            // Находим выбранную цель внутри этой игры.
            $target = $game->players()
                ->whereKey($validated['target_id'])
                ->first();

            if (!$target) {
                return response()->json([
                    'message' => 'Игрок не найден',
                ], 404);
            }

            $proposal = $mafiaMeetingService->proposeTarget(
                $meeting,
                $gamePlayer,
                $target
            );
        }

        // Проверяем, завершилось ли совещание мафии.
        $meeting->refresh();

        if ($meeting->status === 'completed') {
            $nightTurnService->afterMafiaMeeting($game);
        }

        // Получаем актуальное состояние игры.
        $game->refresh();

        $nightResolved = $game->status === 'finished'
            || $game->phase !== 'night';

        return response()->json([
            'message' => 'Предложение успешно создано',
            'night_resolved' => $nightResolved,
            'night_step' => $game->night_step,

            'proposal' => [
                'id' => $proposal->id,
                'proposer_id' => $proposal->proposer_id,
                'proposal_type' => $proposal->proposal_type,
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
        MafiaMeetingService $service,
        NightTurnService $nightTurnService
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

        // Если все мафиози подтвердили предложение,
        // совещание завершается и начинается следующий ход.
        $meeting->refresh();

        if ($meeting->status === 'completed') {
            $nightTurnService->afterMafiaMeeting($game);
        }

        // Получаем актуальное состояние игры.
        $game->refresh();

        $nightResolved = $game->status === 'finished'
            || $game->phase !== 'night';

        return response()->json([
            'message' => 'Ваш ответ принят',
            'night_resolved' => $nightResolved,
            'night_step' => $game->night_step,

            'proposal' => [
                'id' => $result->id,
                'proposal_type' => $result->proposal_type,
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
    public function state(
        Request $request,
        string $code,
        MafiaMeetingService $mafiaMeetingService,
        NightTurnService $nightTurnService
    )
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

        // Проверяем, не истекло ли время собрания.
        if ($meeting->status === 'open') {
            $meeting = $mafiaMeetingService->closeExpiredMeeting($meeting);
        }

        // Если собрание завершено, переводим игру к следующему ночному этапу.
        if ($meeting->status === 'completed') {
            $nightTurnService->afterMafiaMeeting($game);
        }

        // Обновляем состояние игры и собрания.
        $game->refresh();
        $meeting->refresh();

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
            if ($game->paused_at !== null) {
                // Во время паузы используем сохранённое время.
                $remainingSeconds = $game->remaining_seconds ?? 0;
            } else {
                // В обычном режиме считаем время по дедлайну.
                $remainingSeconds = max(
                    0,
                    now()->diffInSeconds($meeting->deadline_at, false)
                );
            }
        }

        // Получаем живых участников команды мафии.
        $mafiaMembers = $game->players()
            ->with('roomPlayer')
            ->where('is_alive', true)
            ->where('team', 'mafia')
            ->get()
            ->map(function ($member) {
                return [
                    'id' => $member->id,
                    'nickname' => $member->roomPlayer->nickname,
                ];
            })
            ->values();

        return response()->json([
            'night_step' => $game->night_step,
            'mafia_members' => $mafiaMembers,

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
                'proposal_type' => $proposal->proposal_type,
                'target_id' => $proposal->target_id,

                'proposer' => [
                    'id' => $proposal->proposer_id,
                    'nickname' => $proposal->proposer->roomPlayer->nickname,
                ],

                'target' => $proposal->target ? [
                    'id' => $proposal->target_id,
                    'nickname' => $proposal->target->roomPlayer->nickname,
                ] : null,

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
