<?php

namespace App\Services;

use App\Models\Game;
use App\Models\GamePlayer;
use App\Models\Vote;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class VotingService
{

    public function __construct(
        private GameService $gameService,
        private MafiaMeetingService $mafiaMeetingService
    ) {}

    public function selectVote(
        Game $game,
        GamePlayer $voter,
        ?int $targetId
    ): Vote {

        return DB::transaction(function () use (
            $game,
            $voter,
            $targetId
        ) {
            $lockedGame = Game::whereKey($game->id)
                ->lockForUpdate()
                ->firstOrFail();

            if (
                $lockedGame->status !== 'active' ||
                $lockedGame->paused_at !== null ||
                $lockedGame->phase !== 'voting'
            ) {
                throw ValidationException::withMessages([
                    'game' => 'Сейчас голосование недоступно',
                ]);
            }

            $lockedVoter = GamePlayer::whereKey($voter->id)
                ->where('game_id', $lockedGame->id)
                ->firstOrFail();

            if (!$lockedVoter->is_alive) {
                throw ValidationException::withMessages([
                    'voter' => 'Выбывший игрок не может голосовать',
                ]);
            }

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

            $vote = Vote::where('game_id', $lockedGame->id)
                ->where('voter_id', $lockedVoter->id)
                ->where('round', $lockedGame->round)
                ->lockForUpdate()
                ->first();

            if ($vote && $vote->is_confirmed) {
                throw ValidationException::withMessages([
                    'vote' => 'Вы уже подтвердили свой голос',
                ]);
            }

            if (!$vote) {
                $vote = Vote::create([
                    'game_id' => $lockedGame->id,
                    'voter_id' => $lockedVoter->id,
                    'target_id' => $targetId,
                    'round' => $lockedGame->round,
                    'is_confirmed' => false,
                ]);
            } else {
                $vote->update([
                    'target_id' => $targetId,
                ]);
            }

            return $vote;
        });
    }

    public function cancelVote(
        Game $game,
        GamePlayer $voter
    ): void {

        DB::transaction(function () use ($game, $voter) {

            $lockedGame = Game::whereKey($game->id)
                ->lockForUpdate()
                ->firstOrFail();

            if (
                $lockedGame->status !== 'active' ||
                $lockedGame->paused_at !== null ||
                $lockedGame->phase !== 'voting'
            ) {
                throw ValidationException::withMessages([
                    'game' => 'Сейчас голосование недоступно',
                ]);
            }

            $lockedVoter = GamePlayer::whereKey($voter->id)
                ->where('game_id', $lockedGame->id)
                ->firstOrFail();

            if (!$lockedVoter->is_alive) {
                throw ValidationException::withMessages([
                    'voter' => 'Выбывший игрок не может отменить голос',
                ]);
            }

            $vote = Vote::where('game_id', $lockedGame->id)
                ->where('voter_id', $lockedVoter->id)
                ->where('round', $lockedGame->round)
                ->lockForUpdate()
                ->first();

            if (!$vote) {
                throw ValidationException::withMessages([
                    'vote' => 'У вас ещё нет предварительного голоса',
                ]);
            }

            if ($vote->is_confirmed) {
                throw ValidationException::withMessages([
                    'vote' => 'Подтверждённый голос нельзя отменить',
                ]);
            }

            $vote->delete();
        });
    }

    public function confirmVote(
        Game $game,
        GamePlayer $voter
    ): array {

        return DB::transaction(function () use ($game, $voter) {

            $lockedGame = Game::whereKey($game->id)
                ->lockForUpdate()
                ->firstOrFail();

            if (
                $lockedGame->status !== 'active' ||
                $lockedGame->paused_at !== null ||
                $lockedGame->phase !== 'voting'
            ) {
                throw ValidationException::withMessages([
                    'game' => 'Сейчас голосование недоступно',
                ]);
            }

            $lockedVoter = GamePlayer::whereKey($voter->id)
                ->where('game_id', $lockedGame->id)
                ->firstOrFail();

            if (!$lockedVoter->is_alive) {
                throw ValidationException::withMessages([
                    'voter' => 'Выбывший игрок не может голосовать',
                ]);
            }

            $vote = Vote::where('game_id', $lockedGame->id)
                ->where('voter_id', $lockedVoter->id)
                ->where('round', $lockedGame->round)
                ->lockForUpdate()
                ->first();

            if (!$vote) {
                throw ValidationException::withMessages([
                    'vote' => 'Сначала выберите игрока или воздержитесь',
                ]);
            }

            if ($vote->is_confirmed) {
                throw ValidationException::withMessages([
                    'vote' => 'Вы уже подтвердили свой голос',
                ]);
            }

            $vote->is_confirmed = true;
            $vote->save();

            $completed = $this->hasEveryoneVoted($lockedGame);

            $resolution = null;

            if ($completed) {
                $resolution = $this->resolveVotingLocked($lockedGame);
            }

            return [
                'vote' => $vote,
                'voting_completed' => $completed,
                'resolution' => $resolution,
            ];
        });
    }
    
    public function castVote(
        Game $game,
        GamePlayer $voter,
        ?int $targetId
    ): array {

        return DB::transaction(function () use (
            $game,
            $voter,
            $targetId
        ) {

            // Блокируем игру на время голосования
            $lockedGame = Game::whereKey($game->id)
                ->lockForUpdate()
                ->firstOrFail();

            // Проверяем состояние игры и фазу голосования
            if (
                $lockedGame->status !== 'active' ||
                $lockedGame->paused_at !== null ||
                $lockedGame->phase !== 'voting'
            ) {
                throw ValidationException::withMessages([
                    'game' => $lockedGame->paused_at !== null
                        ? 'Игра на паузе. Голосование временно недоступно'
                        : 'Сейчас голосование недоступно',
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

            // Проверяем выбранную цель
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
            $vote = Vote::create([
                'game_id' => $lockedGame->id,
                'voter_id' => $lockedVoter->id,
                'target_id' => $targetId,
                'round' => $lockedGame->round,
            ]);

            // Проверяем, все ли живые игроки проголосовали
            $completed = $this->hasEveryoneVoted($lockedGame);

            // Если все проголосовали, подсчитываем результат
            $resolution = null;

            if ($completed) {
                $resolution = $this->resolveVotingLocked($lockedGame);
            }

            // Возвращаем голос и результат голосования
            return [
                'vote' => $vote,
                'voting_completed' => $completed,
                'resolution' => $resolution,
            ];
        });
    }


    public function hasEveryoneVoted(Game $game): bool
    {
        // Получаем количество живых игроков.
        $alivePlayersCount = GamePlayer::where('game_id', $game->id)
            ->where('is_alive', true)
            ->whereNull('left_at')
            ->count();

        // Получаем количество живых игроков,
        // которые подтвердили свой голос в текущем раунде.
        $confirmedPlayersCount = Vote::where('game_id', $game->id)
            ->where('round', $game->round)
            ->where('is_confirmed', true)
            ->whereIn(
                'voter_id',
                GamePlayer::where('game_id', $game->id)
                    ->where('is_alive', true)
                    ->whereNull('left_at')
                    ->select('id')
            )
            ->count();

        return $alivePlayersCount > 0
            && $alivePlayersCount === $confirmedPlayersCount;
    }

    
    public function resolveVoting(Game $game): array
    {
        return DB::transaction(function () use ($game) {

            // Блокируем игру на время подсчёта
            $lockedGame = Game::whereKey($game->id)
                ->lockForUpdate()
                ->firstOrFail();

            return $this->resolveVotingLocked($lockedGame);
        });
    }


    private function resolveVotingLocked(Game $lockedGame): array
    {
        // Проверяем состояние игры и фазу голосования
        if (
            $lockedGame->status !== 'active' ||
            $lockedGame->paused_at !== null ||
            $lockedGame->phase !== 'voting'
        ) {
            throw ValidationException::withMessages([
                'game' => 'Сейчас невозможно завершить голосование',
            ]);
        }

        // Получаем голоса текущего раунда
        $votes = Vote::where('game_id', $lockedGame->id)
            ->where('round', $lockedGame->round)
            ->where('is_confirmed', true)
            ->get();

        // Считаем количество голосов за каждого игрока
        $results = $votes
            ->filter(fn ($vote) => $vote->target_id !== null)
            ->groupBy('target_id')
            ->map(fn ($group) => $group->count());

        // Если никто не получил голосов
        if ($results->isEmpty()) {

            $winner = $this->gameService->checkWinner($lockedGame);

            if ($winner !== null) {
                $lockedGame->status = 'finished';
                $lockedGame->winner = $winner;
                $lockedGame->finished_at = now();
                $lockedGame->night_step = null;
                $lockedGame->save();
            } else {
                $this->advanceToNextNightIfAutomatic($lockedGame);
            }

            return [
                'eliminated_player_id' => null,
                'result' => 'no_votes',
                'votes' => $results,
                'winner' => $winner,
                'game_finished' => $winner !== null,
                'next_phase' => $lockedGame->phase,
                'round' => $lockedGame->round,
            ];
        }

        // Находим максимальное количество голосов
        $maxVotes = $results->max();

        $winners = $results->filter(
            fn ($count) => $count === $maxVotes
        );

        // Если ничья — никто не выбывает
        if ($winners->count() > 1) {

            $winner = $this->gameService->checkWinner($lockedGame);

            if ($winner !== null) {
                $lockedGame->status = 'finished';
                $lockedGame->winner = $winner;
                $lockedGame->finished_at = now();
                $lockedGame->night_step = null;
                $lockedGame->save();
            } else {
                $this->advanceToNextNightIfAutomatic($lockedGame);
            }

            return [
                'eliminated_player_id' => null,
                'result' => 'draw',
                'votes' => $results,
                'winner' => $winner,
                'game_finished' => $winner !== null,
                'next_phase' => $lockedGame->phase,
                'round' => $lockedGame->round,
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

        // Проверяем победителя.
        $winner = $this->gameService->checkWinner($lockedGame);

        // Если победитель определён — завершаем игру.
        if ($winner !== null) {
            $lockedGame->status = 'finished';
            $lockedGame->winner = $winner;
            $lockedGame->finished_at = now();
            $lockedGame->night_step = null;
            $lockedGame->save();
        } else {
            // Если победителя нет — переходим к следующей ночи.
            $this->advanceToNextNightIfAutomatic($lockedGame);
        }

        return [
            'eliminated_player_id' => $eliminatedPlayer->id,
            'result' => 'eliminated',
            'votes' => $results,
            'winner' => $winner,
            'game_finished' => $winner !== null,
            'next_phase' => $lockedGame->phase,
            'round' => $lockedGame->round,
        ];
    }

    private function advanceToNextNightIfAutomatic(Game $game): void
    {
        // Получаем режим комнаты.
        $mode = $game->room()->value('mode');

        // В режиме ведущего фазы переключаются вручную.
        if ($mode !== 'automatic') {
            return;
        }

        // Переходим к следующей ночи.
        $game->phase = 'night';
        $game->night_step = 'mafia';
        $game->round++;
        $game->phase_started_at = now();
        $game->transition_started_at = now();

        $game->save();

        $this->mafiaMeetingService->startMeeting($game);
    }


}