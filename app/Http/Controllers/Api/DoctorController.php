<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\GamePlayer;
use App\Services\NightActionService;
use Illuminate\Http\Request;
use App\Services\NightTurnService;

class DoctorController extends Controller
{
    /**
     * Доктор выбирает игрока для лечения.
     */
    public function save(
        Request $request,
        NightActionService $nightActionService,
        NightTurnService $nightTurnService
    ) {
        // Получаем авторизованного игрока.
        $roomPlayer = $request->attributes->get('roomPlayer');

        // Находим активную игру комнаты.
        $game = $roomPlayer->room->games()
            ->where('status', 'active')
            ->latest('id')
            ->first();

        if (!$game) {
            return response()->json([
                'message' => 'Активная игра не найдена',
            ], 404);
        }

        // Находим игровую запись доктора.
        $doctor = $game->players()
            ->where('room_player_id', $roomPlayer->id)
            ->first();

        if (!$doctor) {
            return response()->json([
                'message' => 'Вы не участвуете в этой игре',
            ], 404);
        }

        // Проверяем переданные данные.
        $validated = $request->validate([
            'target_id' => ['required', 'integer'],
        ]);

        // Находим цель среди участников текущей игры.
        $target = $game->players()
            ->whereKey($validated['target_id'])
            ->first();

        if (!$target) {
            return response()->json([
                'message' => 'Выбранный игрок не найден в этой игре',
            ], 404);
        }

        // Сохраняем действие доктора.
        $action = $nightActionService->submitDoctorSave(
            $game,
            $doctor,
            $target
        );

        // Передаём ход следующему этапу ночи.
        $nightTurnService->afterDoctorAction($game);

        // Получаем актуальное состояние игры.
        $game->refresh();

        $nightResolved = $game->status === 'finished'
            || $game->phase !== 'night';

        return response()->json([
            'message' => 'Вы выбрали игрока для лечения',
            'night_resolved' => $nightResolved,

            'action' => [
                'id' => $action->id,
                'target_id' => $action->target_id,
                'round' => $action->round,
                'created_at' => $action->created_at,
            ],
        ], 201);
    }

    /**
     * Получение состояния действия доктора.
     */
    public function state(Request $request)
    {
        // Получаем авторизованного игрока.
        $roomPlayer = $request->attributes->get('roomPlayer');

        // Находим активную игру.
        $game = $roomPlayer->room->games()
            ->where('status', 'active')
            ->latest('id')
            ->first();

        if (!$game) {
            return response()->json([
                'message' => 'Активная игра не найдена',
            ], 404);
        }

        // Находим игровую запись игрока.
        $doctor = $game->players()
            ->where('room_player_id', $roomPlayer->id)
            ->first();

        if (!$doctor) {
            return response()->json([
                'message' => 'Вы не участвуете в этой игре',
            ], 404);
        }

        // Проверяем роль и состояние игрока.
        if ($doctor->role !== 'doctor' || !$doctor->is_alive) {
            return response()->json([
                'message' => 'Информация доступна только живому доктору',
            ], 403);
        }

        // Получаем действие доктора за текущую ночь.
        $action = $game->actions()
            ->with('target.roomPlayer:id,nickname')
            ->where('actor_id', $doctor->id)
            ->where('action_type', 'doctor_save')
            ->where('round', $game->round)
            ->first();

        return response()->json([
            'game' => [
                'phase' => $game->phase,
                'round' => $game->round,
                'night_step' => $game->night_step,
            ],

            'has_acted' => $action !== null,

            'action' => $action ? [
                'id' => $action->id,
                'target_id' => $action->target_id,
                'target_nickname' => $action->target?->roomPlayer?->nickname,
                'created_at' => $action->created_at,
            ] : null,
        ]);
    }
}

