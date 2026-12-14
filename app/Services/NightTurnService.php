<?php

namespace App\Services;

use App\Models\Game;
use App\Models\GamePlayer;
use App\Models\MafiaMeeting;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class NightTurnService
{
    public function __construct(
        private NightResolutionService $nightResolutionService
    ) {}

    /**
     * Переход после завершения совещания мафии.
     */
    public function afterMafiaMeeting(Game $game): void
    {
        DB::transaction(function () use ($game) {

            $lockedGame = Game::query()
                ->whereKey($game->id)
                ->lockForUpdate()
                ->firstOrFail();

            if (
                $lockedGame->status !== 'active' ||
                $lockedGame->phase !== 'night'
            ) {
                return;
            }

            // Проверяем, что совещание действительно завершено.
            $meeting = MafiaMeeting::query()
                ->where('game_id', $lockedGame->id)
                ->where('round', $lockedGame->round)
                ->first();

            if (!$meeting || $meeting->status !== 'completed') {
                return;
            }

            // Проверяем наличие живого доктора.
            $hasDoctor = $lockedGame->players()
                ->where('role', 'doctor')
                ->where('is_alive', true)
                ->exists();

            // Если доктор жив, начинаем его ход.
            if ($hasDoctor) {
                $lockedGame->update([
                    'night_step' => 'doctor',
                ]);

                return;
            }

            // Если доктора нет, проверяем комиссара.
            $hasCommissioner = $lockedGame->players()
                ->where('role', 'commissioner')
                ->where('is_alive', true)
                ->exists();

            // Если комиссар жив, начинаем его ход.
            if ($hasCommissioner) {
                $lockedGame->update([
                    'night_step' => 'commissioner',
                ]);

                return;
            }

            // Если обе роли отсутствуют или выбыли,
            // сразу завершаем ночь.
            $this->resolveNight($lockedGame);
        });
    }

    /**
     * Переход после действия доктора.
     */
    public function afterDoctorAction(Game $game): void
    {
        DB::transaction(function () use ($game) {

            $lockedGame = Game::query()
                ->whereKey($game->id)
                ->lockForUpdate()
                ->firstOrFail();

            if (
                $lockedGame->status !== 'active' ||
                $lockedGame->phase !== 'night' ||
                $lockedGame->night_step !== 'doctor'
            ) {
                throw ValidationException::withMessages([
                    'night_step' => 'Сейчас не ход доктора.',
                ]);
            }

            // Проверяем наличие живого комиссара.
            $hasCommissioner = $lockedGame->players()
                ->where('role', 'commissioner')
                ->where('is_alive', true)
                ->exists();

            if ($hasCommissioner) {
                $lockedGame->update([
                    'night_step' => 'commissioner',
                ]);

                return;
            }

            // Если комиссара нет, завершаем ночь.
            $this->resolveNight($lockedGame);
        });
    }

    /**
     * Завершение ночи после действия комиссара.
     */
    public function afterCommissionerAction(Game $game): void
    {
        DB::transaction(function () use ($game) {

            $lockedGame = Game::query()
                ->whereKey($game->id)
                ->lockForUpdate()
                ->firstOrFail();

            if (
                $lockedGame->status !== 'active' ||
                $lockedGame->phase !== 'night' ||
                $lockedGame->night_step !== 'commissioner'
            ) {
                throw ValidationException::withMessages([
                    'night_step' => 'Сейчас не ход комиссара.',
                ]);
            }

            $this->resolveNight($lockedGame);
        });
    }

    /**
     * Проверяет готовность и завершает ночь.
     */
    private function resolveNight(Game $game): void
    {
        if (!$this->nightResolutionService->canResolveNight($game)) {
            throw ValidationException::withMessages([
                'night' => 'Ночь ещё не готова к завершению.',
            ]);
        }

        $this->nightResolutionService->resolveNight($game);
    }
}
