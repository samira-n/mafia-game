<?php

namespace App\Services;

use App\Models\Game;
use App\Models\GameAction;
use App\Models\GamePlayer;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class NightActionService
{
    /**
     * Доктор выбирает игрока для лечения.
     */
    public function submitDoctorSave(
        Game $game,
        GamePlayer $doctor,
        GamePlayer $target
    ): GameAction {
        return DB::transaction(function () use ($game, $doctor, $target) {

            // Блокируем игру для предотвращения одновременных действий.
            $lockedGame = Game::query()
                ->whereKey($game->id)
                ->lockForUpdate()
                ->firstOrFail();

            // Проверяем состояние игры.
            if (
                $lockedGame->status !== 'active' ||
                $lockedGame->paused_at !== null ||
                $lockedGame->phase !== 'night'
            ) {
                throw ValidationException::withMessages([
                    'game' => $lockedGame->paused_at !== null
                        ? 'Игра на паузе. Ночные действия временно недоступны.'
                        : 'Действие доктора доступно только ночью в активной игре.',
                ]);
            }

            // Проверяем, что сейчас именно ход доктора.
            if ($lockedGame->night_step !== 'doctor') {
                throw ValidationException::withMessages([
                    'night_step' => 'Сейчас не ход доктора.',
                ]);
            }

            // Получаем доктора из текущей игры.
            $doctor = GamePlayer::query()
                ->whereKey($doctor->id)
                ->where('game_id', $lockedGame->id)
                ->lockForUpdate()
                ->first();

            // Проверяем роль и состояние доктора.
            if (
                !$doctor ||
                !$doctor->is_alive ||
                $doctor->role !== 'doctor'
            ) {
                throw ValidationException::withMessages([
                    'doctor' => 'Действие доступно только живому доктору.',
                ]);
            }

            // Получаем цель из текущей игры.
            $target = GamePlayer::query()
                ->whereKey($target->id)
                ->where('game_id', $lockedGame->id)
                ->lockForUpdate()
                ->first();

            // Проверяем существование и состояние цели.
            if (!$target || !$target->is_alive) {
                throw ValidationException::withMessages([
                    'target' => 'Нельзя лечить несуществующего или выбывшего игрока.',
                ]);
            }

            // Проверяем, не выполнял ли доктор действие этой ночью.
            $alreadyActed = GameAction::query()
                ->where('game_id', $lockedGame->id)
                ->where('actor_id', $doctor->id)
                ->where('action_type', 'doctor_save')
                ->where('round', $lockedGame->round)
                ->exists();

            if ($alreadyActed) {
                throw ValidationException::withMessages([
                    'doctor' => 'Вы уже выбрали игрока для лечения этой ночью.',
                ]);
            }

            // Сохраняем действие доктора.
            return $lockedGame->actions()->create([
                'actor_id' => $doctor->id,
                'target_id' => $target->id,
                'action_type' => 'doctor_save',
                'round' => $lockedGame->round,
            ]);
        });
    }


    /**
     * Комиссар проверяет игрока.
     */
    public function submitCommissionerCheck(
        Game $game,
        GamePlayer $commissioner,
        GamePlayer $target
    ): GameAction {
        return DB::transaction(function () use ($game, $commissioner, $target) {

            // Блокируем игру для предотвращения одновременных действий.
            $lockedGame = Game::query()
                ->whereKey($game->id)
                ->lockForUpdate()
                ->firstOrFail();

            // Проверяем состояние игры.
            if (
                $lockedGame->status !== 'active' ||
                $lockedGame->paused_at !== null ||
                $lockedGame->phase !== 'night'
            ) {
                throw ValidationException::withMessages([
                    'game' => $lockedGame->paused_at !== null
                        ? 'Игра на паузе. Ночные действия временно недоступны.'
                        : 'Действие комиссара доступно только ночью в активной игре.',
                ]);
            }

            // Проверяем, что сейчас именно ход комиссара.
            if ($lockedGame->night_step !== 'commissioner') {
                throw ValidationException::withMessages([
                    'night_step' => 'Сейчас не ход комиссара.',
                ]);
            }

            // Получаем комиссара из текущей игры.
            $commissioner = GamePlayer::query()
                ->whereKey($commissioner->id)
                ->where('game_id', $lockedGame->id)
                ->lockForUpdate()
                ->first();

            // Проверяем роль и состояние комиссара.
            if (
                !$commissioner ||
                !$commissioner->is_alive ||
                $commissioner->role !== 'commissioner'
            ) {
                throw ValidationException::withMessages([
                    'commissioner' => 'Действие доступно только живому комиссару.',
                ]);
            }

            // Получаем цель из текущей игры.
            $target = GamePlayer::query()
                ->whereKey($target->id)
                ->where('game_id', $lockedGame->id)
                ->lockForUpdate()
                ->first();

            // Проверяем существование и состояние цели.
            if (!$target || !$target->is_alive) {
                throw ValidationException::withMessages([
                    'target' => 'Нельзя проверить несуществующего или выбывшего игрока.',
                ]);
            }

            // Проверяем, не выполнял ли комиссар действие этой ночью.
            $alreadyActed = GameAction::query()
                ->where('game_id', $lockedGame->id)
                ->where('actor_id', $commissioner->id)
                ->where('action_type', 'commissioner_check')
                ->where('round', $lockedGame->round)
                ->exists();

            if ($alreadyActed) {
                throw ValidationException::withMessages([
                    'commissioner' => 'Вы уже проверяли игрока этой ночью.',
                ]);
            }

            // Сохраняем действие комиссара.
            return $lockedGame->actions()->create([
                'actor_id' => $commissioner->id,
                'target_id' => $target->id,
                'action_type' => 'commissioner_check',
                'round' => $lockedGame->round,
            ]);
        });
    }

    
    /**
     * Получает результат проверки комиссара.
     */
    public function getCommissionerCheckResult(
        Game $game,
        GamePlayer $commissioner
    ): ?array {
        // Проверяем, что комиссар принадлежит этой игре,
        // жив и действительно имеет роль комиссара.
        $commissioner = GamePlayer::query()
            ->whereKey($commissioner->id)
            ->where('game_id', $game->id)
            ->first();

        if (
            !$commissioner ||
            !$commissioner->is_alive ||
            $commissioner->role !== 'commissioner'
        ) {
            throw ValidationException::withMessages([
                'commissioner' => 'Информация доступна только живому комиссару.',
            ]);
        }

        // Ищем проверку комиссара за текущую ночь.
        $action = GameAction::query()
            ->with('target.roomPlayer:id,nickname')
            ->where('game_id', $game->id)
            ->where('actor_id', $commissioner->id)
            ->where('action_type', 'commissioner_check')
            ->where('round', $game->round)
            ->first();

        if (!$action || !$action->target) {
            return null;
        }

        // Дон и мафия для комиссара имеют одинаковый результат.
        $isMafia = in_array(
            $action->target->role,
            ['mafia', 'don'],
            true
        );

        return [
            'target_id' => $action->target_id,
            'target_nickname' => $action->target->roomPlayer?->nickname,
            'result' => $isMafia ? 'mafia' : 'town',
        ];
    }


}
