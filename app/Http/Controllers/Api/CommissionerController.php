<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\NightActionService;
use Illuminate\Http\Request;

class CommissionerController extends Controller
{
    /**
     * Комиссар проверяет игрока.
     */
    public function check(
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

        $action = $nightActionService->submitCommissionerCheck(
            $game,
            $commissioner,
            $target
        );

        return response()->json([
            'message' => 'Проверка игрока выполнена',
            'action' => [
                'id' => $action->id,
                'target_id' => $action->target_id,
                'round' => $action->round,
                'created_at' => $action->created_at,
            ],
        ], 201);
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
                'round' => $game->round,
            ],
            'has_checked' => $result !== null,
            'result' => $result,
        ]);
    }
}
