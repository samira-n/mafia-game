<?php

namespace App\Services;

use App\Models\Game;
use App\Models\GamePlayer;
use App\Models\MafiaMeeting;
use App\Models\GameAction;
use App\Models\MafiaProposal;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class NightResolutionService
{
    public function __construct(
        private GameService $gameService
    ) {}

    /**
     * Проверяет, готовы ли все участники к завершению ночи.
     */
    public function canResolveNight(Game $game): bool
    {
        if (
            $game->status !== 'active' ||
            $game->paused_at !== null ||
            $game->phase !== 'night'
        ) {
            return false;
        }

        $meeting = MafiaMeeting::query()
            ->where('game_id', $game->id)
            ->where('round', $game->round)
            ->first();

        if (!$meeting || $meeting->status !== 'completed') {
            return false;
        }

        $doctor = GamePlayer::query()
            ->where('game_id', $game->id)
            ->where('role', 'doctor')
            ->where('is_alive', true)
            ->first();

        if ($doctor) {
            $doctorActed = GameAction::query()
                ->where('game_id', $game->id)
                ->where('actor_id', $doctor->id)
                ->where('action_type', 'doctor_save')
                ->where('round', $game->round)
                ->exists();

            if (!$doctorActed) {
                return false;
            }
        }

        $commissioner = GamePlayer::query()
            ->where('game_id', $game->id)
            ->where('role', 'commissioner')
            ->where('is_alive', true)
            ->first();

        if ($commissioner) {
            $commissionerActed = GameAction::query()
                ->where('game_id', $game->id)
                ->where('actor_id', $commissioner->id)
                ->where('action_type', 'commissioner_check')
                ->where('round', $game->round)
                ->exists();

            if (!$commissionerActed) {
                return false;
            }
        }

        return true;
    }

    /**
     * Завершает ночь и определяет её результат.
     */
    public function resolveNight(Game $game): array
    {
        return DB::transaction(function () use ($game) {

            // Блокируем игру.
            $lockedGame = Game::query()
                ->whereKey($game->id)
                ->lockForUpdate()
                ->firstOrFail();

            // Проверяем, можно ли завершить ночь.
            if (!$this->canResolveNight($lockedGame)) {
                throw ValidationException::withMessages([
                    'night' => 'Ночь ещё не готова к завершению.',
                ]);
            }

            // Получаем совещание текущего раунда.
            $meeting = MafiaMeeting::query()
                ->where('game_id', $lockedGame->id)
                ->where('round', $lockedGame->round)
                ->firstOrFail();

            // Получаем принятое предложение мафии.
            $proposal = MafiaProposal::query()
                ->where('meeting_id', $meeting->id)
                ->where('status', 'accepted')
                ->latest('id')
                ->first();

            // По умолчанию ночью никто не погибает.
            $eliminatedPlayer = null;

            // Учитываем только принятое предложение об убийстве.
            if ($proposal && $proposal->proposal_type === 'kill') {

                // Получаем цель убийства.
                $target = GamePlayer::query()
                    ->whereKey($proposal->target_id)
                    ->where('game_id', $lockedGame->id)
                    ->where('is_alive', true)
                    ->first();

                if ($target) {

                    // Получаем действие живого доктора текущей игры.
                    $doctor = GamePlayer::query()
                        ->where('game_id', $lockedGame->id)
                        ->where('role', 'doctor')
                        ->where('is_alive', true)
                        ->first();

                    $doctorAction = null;

                    if ($doctor) {
                        $doctorAction = GameAction::query()
                            ->where('game_id', $lockedGame->id)
                            ->where('actor_id', $doctor->id)
                            ->where('action_type', 'doctor_save')
                            ->where('round', $lockedGame->round)
                            ->first();
                    }

                    // Если доктор спас цель мафии,
                    // убийство не происходит.
                    $isSaved = $doctorAction &&
                        (int) $doctorAction->target_id === (int) $target->id;

                    if (!$isSaved) {
                        $target->update([
                            'is_alive' => false,
                            'eliminated_at' => now(),
                        ]);

                        $eliminatedPlayer = $target;
                    }
                }
            }

            // Проверяем победителя.
            $winner = $this->gameService->checkWinner($lockedGame);

            // Если победитель определён — завершаем игру.
            if ($winner !== null) {

                $lockedGame->update([
                    'status' => 'finished',
                    'winner' => $winner,
                    'finished_at' => now(),
                    'night_step' => null,
                ]);

                return [
                    'eliminated_player_id' => $eliminatedPlayer?->id,
                    'winner' => $winner,
                    'game_finished' => true,
                    'next_phase' => null,
                    'round' => $lockedGame->round,
                ];
            }

            // Если победителя нет — переходим к голосованию.
            $lockedGame->update([
                'phase' => 'voting',
                'phase_started_at' => now(),
                'night_step' => null,
                'transition_started_at' => now(),
            ]);

            return [
                'eliminated_player_id' => $eliminatedPlayer?->id,
                'winner' => null,
                'game_finished' => false,
                'next_phase' => 'voting',
                'round' => $lockedGame->round,
            ];
        });
    }
}