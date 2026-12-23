<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\NightActionService;
use Illuminate\Http\Request;
use App\Services\NightTurnService;

class CommissionerController extends Controller
{
    /**
     * Комиссар проверяет игрока.
     */
    public function check(
        Request $request,
        NightActionService $nightActionService,
    ) {
        $roomPlayer = $request->attributes->get('roomPlayer');

        $game = $roomPlayer->room->games()
            ->where('status', 'active')
            ->latest('id')
            ->first();

        if (!$game) {
            return response()->json([
                'message' => 'Активная игра не найдена',
            ], 404);
        }

        $commissioner = $game->players()
            ->where('room_player_id', $roomPlayer->id)
            ->first();

        if (!$commissioner) {
            return response()->json([
                'message' => 'Вы не участвуете в этой игре',
            ], 404);
        }

        $validated = $request->validate([
            'target_id' => ['required', 'integer'],
        ]);

        $target = $game->players()
            ->whereKey($validated['target_id'])
            ->first();

        if (!$target) {
            return response()->json([
                'message' => 'Выбранный игрок не найден в этой игре',
            ], 404);
        }

        // Сохраняем действие комиссара.
        $action = $nightActionService->submitCommissionerCheck(
            $game,
            $commissioner,
            $target
        );

        $game->refresh();

        $nightResolved = $game->status === 'finished'
            || $game->phase !== 'night';

        return response()->json([
            'message' => 'Проверка игрока выполнена',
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
     * Комиссар подтверждает, что запомнил результат проверки.
     */
    public function confirm(
        Request $request,
        NightTurnService $nightTurnService
    ) {
        $roomPlayer = $request->attributes->get('roomPlayer');

        $game = $roomPlayer->room->games()
            ->where('status', 'active')
            ->latest('id')
            ->first();

        if (!$game) {
            return response()->json([
                'message' => 'Активная игра не найдена',
            ], 404);
        }

        $commissioner = $game->players()
            ->where('room_player_id', $roomPlayer->id)
            ->first();

        if (!$commissioner || $commissioner->role !== 'commissioner') {
            return response()->json([
                'message' => 'Только комиссар может подтвердить проверку',
            ], 403);
        }

        if (!$commissioner->is_alive) {
            return response()->json([
                'message' => 'Выбывший комиссар не может подтвердить проверку',
            ], 403);
        }

        $nightTurnService->afterCommissionerAction($game);

        $game->refresh();

        return response()->json([
            'message' => 'Результат проверки подтверждён',
            'night_resolved' => $game->status === 'finished'
                || $game->phase !== 'night',
        ]);
    }

    /**
     * Комиссар получает результат своей проверки.
     */
    public function state(
        Request $request,
        NightActionService $nightActionService
    ) {
        $roomPlayer = $request->attributes->get('roomPlayer');

        $game = $roomPlayer->room->games()
            ->where('status', 'active')
            ->latest('id')
            ->first();

        if (!$game) {
            return response()->json([
                'message' => 'Активная игра не найдена',
            ], 404);
        }

        $commissioner = $game->players()
            ->where('room_player_id', $roomPlayer->id)
            ->first();

        if (!$commissioner) {
            return response()->json([
                'message' => 'Вы не участвуете в этой игре',
            ], 404);
        }

        $result = $nightActionService->getCommissionerCheckResult(
            $game,
            $commissioner
        );

        return response()->json([
            'game' => [
                'phase' => $game->phase,
                'night_step' => $game->night_step,
                'round' => $game->round,
            ],
            'has_checked' => $result !== null,
            'result' => $result,
        ]);
    }
}
