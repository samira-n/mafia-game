<?php

namespace App\Services;

use App\Models\Game;
use App\Models\MafiaMeeting;
use Illuminate\Validation\ValidationException;
use App\Models\GamePlayer;
use App\Models\MafiaProposal;
use Illuminate\Support\Facades\DB;

class MafiaMeetingService
{

    /**
     * Создаёт совещание мафии для текущей игровой ночи.
     */
    public function startMeeting(Game $game): MafiaMeeting
    {
        // Проверяем, что игра активна
        if (
            $game->status !== 'active' ||
            $game->paused_at !== null
        ) {
            throw ValidationException::withMessages([
                'meeting' => 'Игра не активна.',
            ]);
        }

        // Совещание можно запускать только ночью
        if ($game->phase !== 'night') {
            throw ValidationException::withMessages([
                'meeting' => 'Совещание мафии доступно только ночью.',
            ]);
        }

        // Проверяем наличие живых участников мафии
        $hasAliveMafia = $game->players()
            ->where('is_alive', true)
            ->where('team', 'mafia')
            ->exists();

        if (!$hasAliveMafia) {
            throw ValidationException::withMessages([
                'meeting' => 'В игре нет живых участников мафии.',
            ]);
        }

        // Проверяем, не было ли уже создано совещание в этом раунде
        $existingMeeting = $game->mafiaMeetings()
            ->where('round', $game->round)
            ->first();

        if ($existingMeeting) {
            return $existingMeeting;
        }

        // Фиксируем время начала
        $startedAt = now();

        // Создаём бессрочное совещание
        return $game->mafiaMeetings()->create([
            'round' => $game->round,
            'status' => 'open',
            'started_at' => $startedAt,
            'deadline_at' => $startedAt,
        ]);
    }

    
    /**
     * Автоматическое завершение совещания отключено.
     * Совещание завершается только после принятия предложения мафией.
     */
    public function closeExpiredMeeting(MafiaMeeting $meeting): MafiaMeeting
    {
        return $meeting->fresh();
    }


    /**
     * Создаёт предложение не убивать никого этой ночью.
     */
    public function proposeNoKill(
        MafiaMeeting $meeting,
        GamePlayer $proposer
    ): MafiaProposal {
        return DB::transaction(function () use ($meeting, $proposer) {

            // Сначала блокируем игру.
            $game = Game::query()
                ->whereKey($meeting->game_id)
                ->lockForUpdate()
                ->firstOrFail();

            // Затем блокируем совещание.
            $lockedMeeting = MafiaMeeting::query()
                ->whereKey($meeting->id)
                ->lockForUpdate()
                ->firstOrFail();

            // Во время паузы предложения недоступны.
            if ($game->paused_at !== null) {
                throw ValidationException::withMessages([
                    'meeting' => 'Игра на паузе. Действия мафии временно недоступны.',
                ]);
            }

            // Проверяем состояние совещания.
            if ($lockedMeeting->status !== 'open') {
                throw ValidationException::withMessages([
                    'meeting' => 'Совещание уже завершено.',
                ]);
            }

            if (
                $game->status !== 'active' ||
                $game->phase !== 'night' ||
                $game->round !== $lockedMeeting->round
            ) {
                throw ValidationException::withMessages([
                    'meeting' => 'Сейчас нельзя создавать предложение.',
                ]);
            }

            // Проверяем инициатора.
            $proposer = GamePlayer::query()
                ->whereKey($proposer->id)
                ->where('game_id', $game->id)
                ->lockForUpdate()
                ->first();

            if (
                !$proposer ||
                !$proposer->is_alive ||
                $proposer->team !== 'mafia'
            ) {
                throw ValidationException::withMessages([
                    'proposer' => 'Предложение может создать только живой мафиози.',
                ]);
            }

            // Получаем последнее предложение.
            $lastProposal = $lockedMeeting->proposals()
                ->orderByDesc('id')
                ->lockForUpdate()
                ->first();

            if ($lastProposal && $lastProposal->status === 'pending') {
                throw ValidationException::withMessages([
                    'proposal' => 'Предыдущее предложение ещё не разрешено.',
                ]);
            }

            // После отклонения новое предложение может создать
            // только игрок, который его отклонил.
            if ($lastProposal && $lastProposal->status === 'rejected') {
                $rejectorId = $lastProposal->responses()
                    ->where('response', 'reject')
                    ->value('game_player_id');

                // Проверяем, жив ли игрок, отклонивший предложение.
                $rejectorIsAlive = $rejectorId !== null
                    && $game->players()
                        ->whereKey($rejectorId)
                        ->where('is_alive', true)
                        ->exists();

                // Если отклонивший игрок ещё жив,
                // новое предложение может создать только он.
                // Если он выбыл или покинул игру — любой живой мафиози.
                if (
                    $rejectorIsAlive &&
                    (int) $proposer->id !== (int) $rejectorId
                ) {
                    throw ValidationException::withMessages([
                        'proposer' => 'Новое предложение может создать только игрок, отклонивший предыдущее.',
                    ]);
                }
            }

            // Если предыдущее предложение не было отклонено,
            // создавать новое нельзя.
            if (
                $lastProposal &&
                $lastProposal->status !== 'rejected'
            ) {
                throw ValidationException::withMessages([
                    'proposal' => 'Невозможно создать новое предложение.',
                ]);
            }

            // Создаём предложение никого не убивать.
            $proposal = $lockedMeeting->proposals()->create([
                'proposer_id' => $proposer->id,
                'target_id' => null,
                'proposal_type' => 'no_kill',
                'status' => 'pending',
            ]);

            // Считаем количество живых мафиози.
            $aliveMafiaCount = $game->players()
                ->where('is_alive', true)
                ->where('team', 'mafia')
                ->count();

            // Если остался только один мафиози,
            // предложение автоматически принимается.
            if ($aliveMafiaCount === 1) {

                $proposal->update([
                    'status' => 'accepted',
                ]);

                $lockedMeeting->update([
                    'status' => 'completed',
                    'finished_at' => now(),
                ]);
            }

            return $proposal;
        });
    }



    /**
     * Создаёт новое предложение об убийстве.
     */
    public function proposeTarget(
        MafiaMeeting $meeting,
        GamePlayer $proposer,
        GamePlayer $target
    ): MafiaProposal {
        return DB::transaction(function () use ($meeting, $proposer, $target) {

            // Сначала блокируем игру.
            $game = Game::query()
                ->whereKey($meeting->game_id)
                ->lockForUpdate()
                ->firstOrFail();

            // Затем блокируем совещание.
            $lockedMeeting = MafiaMeeting::query()
                ->whereKey($meeting->id)
                ->lockForUpdate()
                ->firstOrFail();

            // Проверяем паузу.
            if ($game->paused_at !== null) {
                throw ValidationException::withMessages([
                    'meeting' => 'Игра на паузе. Действия мафии временно недоступны.',
                ]);
            }

            // Проверяем состояние совещания.
            if ($lockedMeeting->status !== 'open') {
                throw ValidationException::withMessages([
                    'meeting' => 'Совещание уже завершено.',
                ]);
            }

            if (
                $game->status !== 'active' ||
                $game->phase !== 'night' ||
                $game->round !== $lockedMeeting->round
            ) {
                throw ValidationException::withMessages([
                    'meeting' => 'Сейчас нельзя предлагать цель.',
                ]);
            }

            // Проверяем инициатора.
            $proposer = GamePlayer::query()
                ->whereKey($proposer->id)
                ->where('game_id', $game->id)
                ->lockForUpdate()
                ->first();

            if (
                !$proposer ||
                !$proposer->is_alive ||
                $proposer->team !== 'mafia'
            ) {
                throw ValidationException::withMessages([
                    'proposer' => 'Предложение может создать только живой мафиози.',
                ]);
            }

            // Проверяем выбранную цель.
            $target = GamePlayer::query()
                ->whereKey($target->id)
                ->where('game_id', $game->id)
                ->lockForUpdate()
                ->first();

            if (!$target || !$target->is_alive) {
                throw ValidationException::withMessages([
                    'target' => 'Выбранный игрок не существует или уже выбыл.',
                ]);
            }

            if ($target->team === 'mafia') {
                throw ValidationException::withMessages([
                    'target' => 'Нельзя выбрать участника своей команды.',
                ]);
            }

            // Получаем последнее предложение.
            $lastProposal = $lockedMeeting->proposals()
                ->orderByDesc('id')
                ->lockForUpdate()
                ->first();

            if ($lastProposal && $lastProposal->status === 'pending') {
                throw ValidationException::withMessages([
                    'proposal' => 'Предыдущее предложение ещё не разрешено.',
                ]);
            }

            // Если предложение уже отклонили,
            // новым инициатором становится отклонивший.
            if ($lastProposal && $lastProposal->status === 'rejected') {
                $rejectorId = $lastProposal->responses()
                    ->where('response', 'reject')
                    ->value('game_player_id');

                // Проверяем, жив ли игрок, отклонивший предложение.
                $rejectorIsAlive = $rejectorId !== null
                    && $game->players()
                        ->whereKey($rejectorId)
                        ->where('is_alive', true)
                        ->exists();

                // Если отклонивший игрок ещё жив,
                // новое предложение может создать только он.
                // Если он выбыл или покинул игру — любой живой мафиози.
                if (
                    $rejectorIsAlive &&
                    (int) $proposer->id !== (int) $rejectorId
                ) {
                    throw ValidationException::withMessages([
                        'proposer' => 'Новое предложение может создать только игрок, отклонивший предыдущее.',
                    ]);
                }
            }

            // Если предыдущая кандидатура не была отклонена,
            // создавать новое предложение нельзя.
            if (
                $lastProposal &&
                $lastProposal->status !== 'rejected'
            ) {
                throw ValidationException::withMessages([
                    'proposal' => 'Невозможно создать новое предложение.',
                ]);
            }

            // Создаём предложение.
            $proposal = $lockedMeeting->proposals()->create([
                'proposer_id' => $proposer->id,
                'target_id' => $target->id,
                'status' => 'pending',
            ]);

            // Считаем количество живых мафиози.
            $aliveMafiaCount = $game->players()
                ->where('is_alive', true)
                ->where('team', 'mafia')
                ->count();

            // Если остался только один мафиози,
            // его предложение автоматически принимается.
            if ($aliveMafiaCount === 1) {

                $proposal->update([
                    'status' => 'accepted',
                ]);

                $lockedMeeting->update([
                    'status' => 'completed',
                    'finished_at' => now(),
                ]);
            }

            return $proposal;
        });
    }


    /**
     * Обрабатывает ответ мафиози на предложение об убийстве.
     */
    public function respondToProposal(
        MafiaProposal $proposal,
        GamePlayer $responder,
        string $response
    ): MafiaProposal {
        return DB::transaction(function () use ($proposal, $responder, $response) {

            // Проверяем допустимое значение ответа.
            if (!in_array($response, ['confirm', 'reject'], true)) {
                throw ValidationException::withMessages([
                    'response' => 'Недопустимый вариант ответа.',
                ]);
            }

            // Получаем совещание.
            $meeting = MafiaMeeting::query()
                ->whereKey($proposal->meeting_id)
                ->firstOrFail();

            // Сначала блокируем игру.
            $game = Game::query()
                ->whereKey($meeting->game_id)
                ->lockForUpdate()
                ->firstOrFail();

            // Затем блокируем совещание.
            $meeting = MafiaMeeting::query()
                ->whereKey($meeting->id)
                ->lockForUpdate()
                ->firstOrFail();

            // Проверяем паузу.
            if ($game->paused_at !== null) {
                throw ValidationException::withMessages([
                    'meeting' => 'Игра на паузе. Действия мафии временно недоступны.',
                ]);
            }

            if ($meeting->status !== 'open') {
                throw ValidationException::withMessages([
                    'meeting' => 'Совещание уже завершено.',
                ]);
            }

            if (
                $game->status !== 'active' ||
                $game->phase !== 'night' ||
                $game->round !== $meeting->round
            ) {
                throw ValidationException::withMessages([
                    'meeting' => 'Сейчас нельзя отвечать на предложение.',
                ]);
            }

            // Получаем предложение с блокировкой.
            $lockedProposal = MafiaProposal::query()
                ->whereKey($proposal->id)
                ->where('meeting_id', $meeting->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($lockedProposal->status !== 'pending') {
                throw ValidationException::withMessages([
                    'proposal' => 'Это предложение уже разрешено.',
                ]);
            }

            // Проверяем участника, который отвечает.
            $responder = GamePlayer::query()
                ->whereKey($responder->id)
                ->where('game_id', $game->id)
                ->lockForUpdate()
                ->first();

            if (
                !$responder ||
                !$responder->is_alive ||
                $responder->team !== 'mafia'
            ) {
                throw ValidationException::withMessages([
                    'responder' => 'Отвечать может только живой участник мафии.',
                ]);
            }

            // Автор предложения уже считается согласившимся.
            if ((int) $lockedProposal->proposer_id === (int) $responder->id) {
                throw ValidationException::withMessages([
                    'responder' => 'Автор предложения уже учтён как согласившийся.',
                ]);
            }

            // Проверяем, не отвечал ли игрок ранее.
            $alreadyResponded = $lockedProposal->responses()
                ->where('game_player_id', $responder->id)
                ->exists();

            if ($alreadyResponded) {
                throw ValidationException::withMessages([
                    'response' => 'Вы уже ответили на это предложение.',
                ]);
            }

            // Сохраняем ответ.
            $lockedProposal->responses()->create([
                'game_player_id' => $responder->id,
                'response' => $response,
                'responded_at' => now(),
            ]);

            // Если хотя бы один мафиози против,
            // предложение сразу отклоняется.
            if ($response === 'reject') {
                $lockedProposal->update([
                    'status' => 'rejected',
                ]);

                return $lockedProposal->fresh();
            }

            // Считаем количество живых мафиози.
            $aliveMafiaCount = $game->players()
                ->where('is_alive', true)
                ->where('team', 'mafia')
                ->count();

            // Автор предложения автоматически считается согласившимся.
            $confirmationsCount = 1 + $lockedProposal->responses()
                ->where('response', 'confirm')
                ->count();

            // Если все живые мафиози согласны,
            // принимаем предложение и завершаем совещание.
            if ($confirmationsCount >= $aliveMafiaCount) {
                $lockedProposal->update([
                    'status' => 'accepted',
                ]);

                $meeting->update([
                    'status' => 'completed',
                    'finished_at' => now(),
                ]);
            }

            return $lockedProposal->fresh();
        });
    }

    /**
     * Обрабатывает выход участника во время совещания мафии.
     */
    public function handlePlayerLeaving(GamePlayer $player): ?MafiaMeeting
    {
        return DB::transaction(function () use ($player) {
            $game = Game::query()
                ->whereKey($player->game_id)
                ->lockForUpdate()
                ->firstOrFail();

            $meeting = MafiaMeeting::query()
                ->where('game_id', $game->id)
                ->where('round', $game->round)
                ->lockForUpdate()
                ->first();

            if (!$meeting || $meeting->status !== 'open') {
                return null;
            }

            $proposal = $meeting->proposals()
                ->where('status', 'pending')
                ->lockForUpdate()
                ->first();

            if (!$proposal) {
                return $meeting;
            }

            // Если вышел автор предложения, исключаем его
            // автоматическое подтверждение.
            if ((int) $proposal->proposer_id === (int) $player->id) {
                $proposal->update([
                    'status' => 'rejected',
                ]);

                return $meeting;
            }

            // Пересчитываем число живых мафиози после выхода.
            $aliveMafiaCount = $game->players()
                ->where('team', 'mafia')
                ->where('is_alive', true)
                ->count();

            $confirmationsCount = 1 + $proposal->responses()
                ->where('response', 'confirm')
                ->whereHas('gamePlayer', function ($query) {
                    $query->where('is_alive', true);
                })
                ->count();

            if ($aliveMafiaCount > 0 && $confirmationsCount >= $aliveMafiaCount) {
                $proposal->update([
                    'status' => 'accepted',
                ]);

                $meeting->update([
                    'status' => 'completed',
                    'finished_at' => now(),
                ]);
            }

            return $meeting->fresh();
        });
    }

}