<?php

namespace App\Services;

use App\Models\Game;
use App\Models\GamePlayer;
use App\Models\Vote;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class VotingService
{
    public function castVote(
        Game $game,
        GamePlayer $voter,
        ?int $targetId
    ): Vote {

        return DB::transaction(function () use (
            $game,
            $voter,
            $targetId
        ) {

            // Блокируем игру на время голосования
            $lockedGame = Game::whereKey($game->id)
                ->lockForUpdate()
                ->firstOrFail();

            // Проверяем фазу игры
            if (
                $lockedGame->status !== 'active' ||
                $lockedGame->phase !== 'voting'
            ) {
                throw ValidationException::withMessages([
                    'game' => 'Сейчас голосование недоступно',
                ]);
            }

            // Проверяем, что голосующий жив
            $lockedVoter = GamePlayer::whereKey($voter->id)
                ->where('game_id', $lockedGame->id)
                ->firstOrFail();

            if (!$lockedVoter->is_alive) {
                throw ValidationException::withMessages([
                    'voter' => 'Выбывший игрок не может голосовать',
                ]);
            }

            // Проверяем, не голосовал ли игрок ранее
            $alreadyVoted = Vote::where('game_id', $lockedGame->id)
                ->where('voter_id', $lockedVoter->id)
                ->where('round', $lockedGame->round)
                ->exists();

            if ($alreadyVoted) {
                throw ValidationException::withMessages([
                    'vote' => 'Вы уже проголосовали в этом раунде',
                ]);
            }

            // Если игрок выбрал цель, проверяем её
            if ($targetId !== null) {

                $target = GamePlayer::whereKey($targetId)
                    ->where('game_id', $lockedGame->id)
                    ->first();

                if (!$target || !$target->is_alive) {
                    throw ValidationException::withMessages([
                        'target_id' => 'Выбранный игрок не существует или выбыл',
                    ]);
                }
            }

            // Сохраняем голос
            return Vote::create([
                'game_id' => $lockedGame->id,
                'voter_id' => $lockedVoter->id,
                'target_id' => $targetId,
                'round' => $lockedGame->round,
            ]);
        });
    }

    public function hasEveryoneVoted(Game $game): bool
    {
        // Получаем количество живых игроков
        $alivePlayersCount = GamePlayer::where('game_id', $game->id)
            ->where('is_alive', true)
            ->count();

        // Получаем количество живых игроков,
        // которые уже проголосовали в текущем раунде
        $votedPlayersCount = Vote::where('game_id', $game->id)
            ->where('round', $game->round)
            ->whereIn(
                'voter_id',
                GamePlayer::where('game_id', $game->id)
                    ->where('is_alive', true)
                    ->select('id')
            )
            ->count();

        return $alivePlayersCount > 0
            && $alivePlayersCount === $votedPlayersCount;
    }

    public function resolveVoting(Game $game): array
    {
        return DB::transaction(function () use ($game) {

            // Блокируем игру на время подсчёта
            $lockedGame = Game::whereKey($game->id)
                ->lockForUpdate()
                ->firstOrFail();

            // Проверяем фазу
            if (
                $lockedGame->status !== 'active' ||
                $lockedGame->phase !== 'voting'
            ) {
                throw ValidationException::withMessages([
                    'game' => 'Сейчас невозможно завершить голосование',
                ]);
            }

            // Получаем все голоса текущего раунда
            $votes = Vote::where('game_id', $lockedGame->id)
                ->where('round', $lockedGame->round)
                ->get();

            // Считаем количество голосов за каждого игрока
            $results = $votes
                ->filter(fn ($vote) => $vote->target_id !== null)
                ->groupBy('target_id')
                ->map(fn ($group) => $group->count());

            // Если никто не получил ни одного голоса
            if ($results->isEmpty()) {
                return [
                    'eliminated_player_id' => null,
                    'result' => 'no_votes',
                    'votes' => $results,
                ];
            }

            // Находим максимальное количество голосов
            $maxVotes = $results->max();

            // Определяем игроков с максимальным количеством голосов
            $winners = $results->filter(
                fn ($count) => $count === $maxVotes
            );

            // Если ничья — никто не выбывает
            if ($winners->count() > 1) {
                return [
                    'eliminated_player_id' => null,
                    'result' => 'draw',
                    'votes' => $results,
                ];
            }

            // Определяем выбывшего игрока
            $eliminatedId = (int) $winners->keys()->first();

            $eliminatedPlayer = GamePlayer::whereKey($eliminatedId)
                ->where('game_id', $lockedGame->id)
                ->where('is_alive', true)
                ->first();

            if (!$eliminatedPlayer) {
                throw ValidationException::withMessages([
                    'game' => 'Не удалось определить выбывшего игрока',
                ]);
            }

            // Исключаем игрока из игры
            $eliminatedPlayer->is_alive = false;
            $eliminatedPlayer->eliminated_at = now();
            $eliminatedPlayer->save();

            return [
                'eliminated_player_id' => $eliminatedPlayer->id,
                'result' => 'eliminated',
                'votes' => $results,
            ];
        });
    }
}