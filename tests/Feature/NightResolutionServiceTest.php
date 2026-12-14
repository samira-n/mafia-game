<?php

namespace Tests\Feature;

use App\Models\Room;
use App\Models\RoomPlayer;
use App\Models\Game;
use App\Models\GamePlayer;
use App\Services\MafiaMeetingService;
use App\Services\NightResolutionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class NightResolutionServiceTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Создаёт тестовую игру с мафией, доктором и комиссаром.
     */
    private function createNight(): array
    {
        $room = Room::create([
            'code' => 'NIGHT1',
            'host_nickname' => 'Tester',
            'host_token_hash' => hash('sha256', 'host-token'),
            'mode' => 'automatic',
            'status' => 'playing',
        ]);

        $game = Game::create([
            'room_id' => $room->id,
            'status' => 'active',
            'phase' => 'night',
            'round' => 1,
            'started_at' => now(),
            'phase_started_at' => now(),
        ]);

        $roles = [
            ['role' => 'mafia', 'team' => 'mafia'],
            ['role' => 'mafia', 'team' => 'mafia'],
            ['role' => 'citizen', 'team' => 'town'],
            ['role' => 'doctor', 'team' => 'town'],
            ['role' => 'commissioner', 'team' => 'town'],
        ];

        $players = [];

        foreach ($roles as $index => $roleData) {
            $roomPlayer = RoomPlayer::create([
                'room_id' => $room->id,
                'nickname' => 'Player' . ($index + 1),
                'token_hash' => hash('sha256', 'token-' . $index),
                'is_ready' => true,
                'is_connected' => true,
                'last_seen_at' => now(),
            ]);

            $players[$roleData['role'] . $index] = GamePlayer::create([
                'game_id' => $game->id,
                'room_player_id' => $roomPlayer->id,
                'role' => $roleData['role'],
                'team' => $roleData['team'],
                'is_alive' => true,
            ]);
        }

        $meeting = app(MafiaMeetingService::class)
            ->startMeeting($game);

        return [
            'game' => $game,
            'players' => $players,
            'meeting' => $meeting,
        ];
    }

    /**
     * Завершает совещание мафии.
     */
    private function completeMeeting($meeting): void
    {
        $meeting->update([
            'status' => 'completed',
            'finished_at' => now(),
        ]);
    }

    /**
     * Создаёт действие игрока.
     */
    private function createAction(
        Game $game,
        GamePlayer $actor,
        string $actionType,
        GamePlayer $target
    ): void {
        $game->actions()->create([
            'actor_id' => $actor->id,
            'target_id' => $target->id,
            'action_type' => $actionType,
            'round' => $game->round,
        ]);
    }

    /**
     * Ночь не завершается, если совещание мафии открыто.
     */
    public function test_night_cannot_be_resolved_while_meeting_is_open(): void
    {
        ['game' => $game] = $this->createNight();

        $service = app(NightResolutionService::class);

        $this->assertFalse(
            $service->canResolveNight($game)
        );
    }

    /**
     * Ночь не завершается, если живой доктор не выполнил действие.
     */
    public function test_night_cannot_be_resolved_without_doctor_action(): void
    {
        [
            'game' => $game,
            'players' => $players,
            'meeting' => $meeting,
        ] = $this->createNight();

        $this->completeMeeting($meeting);

        // Комиссар выполнил проверку.
        $this->createAction(
            $game,
            $players['commissioner4'],
            'commissioner_check',
            $players['citizen2']
        );

        $service = app(NightResolutionService::class);

        $this->assertFalse(
            $service->canResolveNight($game)
        );
    }

    /**
     * Ночь не завершается, если живой комиссар не выполнил проверку.
     */
    public function test_night_cannot_be_resolved_without_commissioner_action(): void
    {
        [
            'game' => $game,
            'players' => $players,
            'meeting' => $meeting,
        ] = $this->createNight();

        $this->completeMeeting($meeting);

        // Доктор выполнил лечение.
        $this->createAction(
            $game,
            $players['doctor3'],
            'doctor_save',
            $players['citizen2']
        );

        $service = app(NightResolutionService::class);

        $this->assertFalse(
            $service->canResolveNight($game)
        );
    }

    /**
     * Ночь готова к завершению, если все выполнили действия.
     */
    public function test_night_can_be_resolved_when_all_actions_are_completed(): void
    {
        [
            'game' => $game,
            'players' => $players,
            'meeting' => $meeting,
        ] = $this->createNight();

        $this->completeMeeting($meeting);

        $this->createAction(
            $game,
            $players['doctor3'],
            'doctor_save',
            $players['citizen2']
        );

        $this->createAction(
            $game,
            $players['commissioner4'],
            'commissioner_check',
            $players['citizen2']
        );

        $service = app(NightResolutionService::class);

        $this->assertTrue(
            $service->canResolveNight($game)
        );
    }

    /**
     * Если доктор и комиссар выбыли, ждать их действий не нужно.
     */
    public function test_night_can_be_resolved_when_doctor_and_commissioner_are_dead(): void
    {
        [
            'game' => $game,
            'players' => $players,
            'meeting' => $meeting,
        ] = $this->createNight();

        $this->completeMeeting($meeting);

        $players['doctor3']->update([
            'is_alive' => false,
        ]);

        $players['commissioner4']->update([
            'is_alive' => false,
        ]);

        $service = app(NightResolutionService::class);

        $this->assertTrue(
            $service->canResolveNight($game)
        );
    }

    /**
     * Мафия убивает цель, если доктор спас другого игрока.
     */
    public function test_mafia_kills_target_if_doctor_saves_another_player(): void
    {
        [
            'game' => $game,
            'players' => $players,
            'meeting' => $meeting,
        ] = $this->createNight();

        $mafiaService = app(MafiaMeetingService::class);

        // Мафия предлагает убить мирного жителя.
        $proposal = $mafiaService->proposeTarget(
            $meeting,
            $players['mafia0'],
            $players['citizen2']
        );

        // Второй мафиози подтверждает предложение.
        $mafiaService->respondToProposal(
            $proposal,
            $players['mafia1'],
            'confirm'
        );

        // Доктор лечит другого игрока.
        $this->createAction(
            $game,
            $players['doctor3'],
            'doctor_save',
            $players['commissioner4']
        );

        // Комиссар выполняет проверку.
        $this->createAction(
            $game,
            $players['commissioner4'],
            'commissioner_check',
            $players['citizen2']
        );

        $result = app(\App\Services\NightResolutionService::class)
            ->resolveNight($game);

        $this->assertFalse($players['citizen2']->fresh()->is_alive);
        $this->assertEquals($players['citizen2']->id, $result['eliminated_player_id']);
        $this->assertEquals('mafia', $result['winner']);
        $this->assertTrue($result['game_finished']);
        $this->assertNull($result['next_phase']);
        $this->assertEquals('finished', $game->fresh()->status);
    }

    /**
     * Доктор спасает цель мафии.
     */
    public function test_doctor_saves_mafia_target(): void
    {
        [
            'game' => $game,
            'players' => $players,
            'meeting' => $meeting,
        ] = $this->createNight();

        $mafiaService = app(MafiaMeetingService::class);

        $proposal = $mafiaService->proposeTarget(
            $meeting,
            $players['mafia0'],
            $players['citizen2']
        );

        $mafiaService->respondToProposal(
            $proposal,
            $players['mafia1'],
            'confirm'
        );

        // Доктор лечит цель мафии.
        $this->createAction(
            $game,
            $players['doctor3'],
            'doctor_save',
            $players['citizen2']
        );

        $this->createAction(
            $game,
            $players['commissioner4'],
            'commissioner_check',
            $players['citizen2']
        );

        $result = app(\App\Services\NightResolutionService::class)
            ->resolveNight($game);

        $this->assertTrue($players['citizen2']->fresh()->is_alive);
        $this->assertNull($result['eliminated_player_id']);
        $this->assertEquals('voting', $result['next_phase']);
    }

    /**
     * При принятом предложении no_kill никто не погибает.
     */
    public function test_no_kill_proposal_does_not_eliminate_anyone(): void
    {
        [
            'game' => $game,
            'players' => $players,
            'meeting' => $meeting,
        ] = $this->createNight();

        $mafiaService = app(MafiaMeetingService::class);

        $proposal = $mafiaService->proposeNoKill(
            $meeting,
            $players['mafia0']
        );

        $mafiaService->respondToProposal(
            $proposal,
            $players['mafia1'],
            'confirm'
        );

        $this->createAction(
            $game,
            $players['doctor3'],
            'doctor_save',
            $players['citizen2']
        );

        $this->createAction(
            $game,
            $players['commissioner4'],
            'commissioner_check',
            $players['citizen2']
        );

        $result = app(\App\Services\NightResolutionService::class)
            ->resolveNight($game);

        $this->assertTrue($players['citizen2']->fresh()->is_alive);
        $this->assertNull($result['eliminated_player_id']);
        $this->assertEquals('voting', $result['next_phase']);
    }

    /**
     * После ночного убийства игра переходит к голосованию,
     * если ни одна команда ещё не победила.
     */
    public function test_night_transitions_to_voting_when_game_continues(): void
    {
        [
            'game' => $game,
            'players' => $players,
            'meeting' => $meeting,
        ] = $this->createNight();

        // Убираем одного мафиози, чтобы после убийства мирного
        // игра не завершилась победой мафии.
        $players['mafia1']->update([
            'is_alive' => false,
        ]);

        $mafiaService = app(MafiaMeetingService::class);

        // Оставшийся мафиози предлагает убить гражданина.
        $proposal = $mafiaService->proposeTarget(
            $meeting,
            $players['mafia0'],
            $players['citizen2']
        );

        // Доктор спасает комиссара.
        $this->createAction(
            $game,
            $players['doctor3'],
            'doctor_save',
            $players['commissioner4']
        );

        // Комиссар проверяет гражданина.
        $this->createAction(
            $game,
            $players['commissioner4'],
            'commissioner_check',
            $players['citizen2']
        );

        $result = app(NightResolutionService::class)
            ->resolveNight($game);

        $this->assertFalse($players['citizen2']->fresh()->is_alive);
        $this->assertEquals($players['citizen2']->id, $result['eliminated_player_id']);

        $this->assertFalse($result['game_finished']);
        $this->assertNull($result['winner']);
        $this->assertEquals('voting', $result['next_phase']);

        $this->assertEquals('voting', $game->fresh()->phase);
        $this->assertEquals('active', $game->fresh()->status);
    }

    /**
     * Нельзя повторно завершить уже обработанную ночь.
     */
    public function test_night_cannot_be_resolved_twice(): void
    {
        [
            'game' => $game,
            'players' => $players,
            'meeting' => $meeting,
        ] = $this->createNight();

        $mafiaService = app(MafiaMeetingService::class);

        // Мафия единогласно выбирает никого не убивать.
        $proposal = $mafiaService->proposeNoKill(
            $meeting,
            $players['mafia0']
        );

        $mafiaService->respondToProposal(
            $proposal,
            $players['mafia1'],
            'confirm'
        );

        $this->createAction(
            $game,
            $players['doctor3'],
            'doctor_save',
            $players['citizen2']
        );

        $this->createAction(
            $game,
            $players['commissioner4'],
            'commissioner_check',
            $players['citizen2']
        );

        $service = app(NightResolutionService::class);

        // Первое завершение должно пройти успешно.
        $service->resolveNight($game);

        // Второе завершение должно быть запрещено.
        $this->expectException(
            \Illuminate\Validation\ValidationException::class
        );

        $service->resolveNight($game);
    }

    
}