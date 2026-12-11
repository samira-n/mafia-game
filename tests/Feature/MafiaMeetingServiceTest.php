<?php

namespace Tests\Feature;

use App\Models\Game;
use App\Models\Room;
use App\Services\MafiaMeetingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;
use App\Models\MafiaProposal;
use Illuminate\Support\Carbon;

class MafiaMeetingServiceTest extends TestCase
{
    use RefreshDatabase;

    // Создаёт тестовую игру с мафией и мирными жителями.
    private function createTestGame(
        string $status = 'active',
        string $phase = 'night',
        bool $aliveMafia = true
    ): Game {
        $room = Room::create([
            'code' => strtoupper(substr(bin2hex(random_bytes(3)), 0, 6)),
            'host_nickname' => 'Tester',
            'host_token_hash' => hash('sha256', random_bytes(32)),
            'mode' => 'automatic',
            'status' => 'playing',
            'settings' => [
                'max_players' => 10,
            ],
        ]);

        // Создаём игровую сессию.
        $game = $room->games()->create([
            'status' => $status,
            'phase' => $phase,
            'round' => 1,
            'started_at' => now(),
            'phase_started_at' => now(),
        ]);

        // Создаём игрока мафии.
        $mafiaPlayer = $room->players()->create([
            'nickname' => 'MafiaPlayer',
            'token_hash' => hash('sha256', random_bytes(32)),
            'is_ready' => true,
            'is_connected' => true,
        ]);

        $game->players()->create([
            'room_player_id' => $mafiaPlayer->id,
            'role' => 'mafia',
            'team' => 'mafia',
            'is_alive' => $aliveMafia,
        ]);

        // Создаём мирного жителя.
        $townPlayer = $room->players()->create([
            'nickname' => 'TownPlayer',
            'token_hash' => hash('sha256', random_bytes(32)),
            'is_ready' => true,
            'is_connected' => true,
        ]);

        $game->players()->create([
            'room_player_id' => $townPlayer->id,
            'role' => 'citizen',
            'team' => 'town',
            'is_alive' => true,
        ]);

        return $game;
    }

    // Проверяем успешное создание совещания.
    public function test_meeting_can_be_started(): void
    {
        $game = $this->createTestGame();

        $service = new MafiaMeetingService();

        $meeting = $service->startMeeting($game);

        $this->assertDatabaseCount('mafia_meetings', 1);

        $this->assertSame('open', $meeting->status);
        $this->assertSame(1, $meeting->round);
        $this->assertSame($game->id, $meeting->game_id);
    }

    // Проверяем, что таймер устанавливается ровно на 60 секунд.
    public function test_meeting_deadline_is_60_seconds_after_start(): void
    {
        $game = $this->createTestGame();

        $service = new MafiaMeetingService();

        $meeting = $service->startMeeting($game);

        $difference = $meeting->deadline_at->getTimestamp()
            - $meeting->started_at->getTimestamp();

        $this->assertSame(60, $difference);
    }

    // Проверяем, что повторный вызов не создаёт новое совещание.
    public function test_meeting_is_not_created_twice_in_same_round(): void
    {
        $game = $this->createTestGame();

        $service = new MafiaMeetingService();

        $firstMeeting = $service->startMeeting($game);

        $secondMeeting = $service->startMeeting($game);

        $this->assertSame(
            $firstMeeting->id,
            $secondMeeting->id
        );

        $this->assertDatabaseCount('mafia_meetings', 1);
    }

    // Нельзя создавать совещание в неактивной игре.
    public function test_meeting_cannot_start_if_game_is_not_active(): void
    {
        $game = $this->createTestGame(status: 'finished');

        $service = new MafiaMeetingService();

        $this->expectException(ValidationException::class);

        $service->startMeeting($game);
    }

    // Нельзя создавать совещание вне ночной фазы.
    public function test_meeting_cannot_start_outside_night_phase(): void
    {
        $game = $this->createTestGame(phase: 'day');

        $service = new MafiaMeetingService();

        $this->expectException(ValidationException::class);

        $service->startMeeting($game);
    }

    // Нельзя создавать совещание, если живая мафия отсутствует.
    public function test_meeting_cannot_start_without_alive_mafia(): void
    {
        $game = $this->createTestGame(aliveMafia: false);

        $service = new MafiaMeetingService();

        $this->expectException(ValidationException::class);

        $service->startMeeting($game);
    }

    // Если время истекло, непринятое предложение автоматически принимается.
    public function test_expired_meeting_rejects_pending_proposal(): void
    {
        $game = $this->createTestGame();

        $service = new MafiaMeetingService();

        $meeting = $service->startMeeting($game);

        $mafia = $game->players()
            ->where('team', 'mafia')
            ->first();

        $town = $game->players()
            ->where('team', 'town')
            ->first();

        $proposal = $meeting->proposals()->create([
            'proposer_id' => $mafia->id,
            'target_id' => $town->id,
            'status' => 'pending',
        ]);

        Carbon::setTestNow($meeting->deadline_at->copy()->addSecond());

        $result = $service->closeExpiredMeeting($meeting);

        $this->assertSame('completed', $result->status);
        $this->assertSame('rejected', $proposal->fresh()->status);
        $this->assertNotNull($result->finished_at);
    }

    // Если предложение отклонено, убийства не происходит.
    public function test_expired_meeting_does_not_accept_rejected_proposal(): void
    {
        $game = $this->createTestGame();

        $service = new MafiaMeetingService();

        $meeting = $service->startMeeting($game);

        $mafia = $game->players()
            ->where('team', 'mafia')
            ->first();

        $town = $game->players()
            ->where('team', 'town')
            ->first();

        $proposal = $meeting->proposals()->create([
            'proposer_id' => $mafia->id,
            'target_id' => $town->id,
            'status' => 'rejected',
        ]);

        Carbon::setTestNow($meeting->deadline_at->copy()->addSecond());

        $result = $service->closeExpiredMeeting($meeting);

        $this->assertSame('completed', $result->status);
        $this->assertSame('rejected', $proposal->fresh()->status);
    }

    // Если предложений не было, совещание завершается без убийства.
    public function test_expired_meeting_without_proposals_is_completed(): void
    {
        $game = $this->createTestGame();

        $service = new MafiaMeetingService();

        $meeting = $service->startMeeting($game);

        Carbon::setTestNow($meeting->deadline_at->copy()->addSecond());

        $result = $service->closeExpiredMeeting($meeting);

        $this->assertSame('completed', $result->status);
        $this->assertNull($result->proposals()->first());
        $this->assertNotNull($result->finished_at);
    }

    // До истечения времени совещание остаётся открытым.
    public function test_meeting_is_not_closed_before_deadline(): void
    {
        $game = $this->createTestGame();

        $service = new MafiaMeetingService();

        $meeting = $service->startMeeting($game);

        Carbon::setTestNow($meeting->started_at->copy()->addSeconds(30));

        $result = $service->closeExpiredMeeting($meeting);

        $this->assertSame('open', $result->status);
        $this->assertNull($result->finished_at);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }
}