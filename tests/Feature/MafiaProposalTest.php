<?php

namespace Tests\Feature;

use App\Models\Game;
use App\Models\Room;
use App\Services\MafiaMeetingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;
use App\Models\MafiaProposal;

class MafiaProposalTest extends TestCase
{
    use RefreshDatabase;

    private function createTestGame(int $mafiaCount = 2): Game
    {
        $room = Room::create([
            'code' => strtoupper(substr(bin2hex(random_bytes(3)), 0, 6)),
            'host_nickname' => 'Tester',
            'host_token_hash' => hash('sha256', random_bytes(32)),
            'mode' => 'automatic',
            'status' => 'playing',
            'settings' => ['max_players' => 10],
        ]);

        $game = $room->games()->create([
            'status' => 'active',
            'phase' => 'night',
            'round' => 1,
            'started_at' => now(),
            'phase_started_at' => now(),
        ]);

        for ($i = 1; $i <= $mafiaCount; $i++) {
            $player = $room->players()->create([
                'nickname' => "Mafia{$i}",
                'token_hash' => hash('sha256', random_bytes(32)),
                'is_ready' => true,
                'is_connected' => true,
            ]);

            $game->players()->create([
                'room_player_id' => $player->id,
                'role' => 'mafia',
                'team' => 'mafia',
                'is_alive' => true,
            ]);
        }

        for ($i = 1; $i <= 2; $i++) {
            $player = $room->players()->create([
                'nickname' => "Town{$i}",
                'token_hash' => hash('sha256', random_bytes(32)),
                'is_ready' => true,
                'is_connected' => true,
            ]);

            $game->players()->create([
                'room_player_id' => $player->id,
                'role' => 'citizen',
                'team' => 'town',
                'is_alive' => true,
            ]);
        }

        return $game;
    }

    private function createMeeting(Game $game)
    {
        return app(MafiaMeetingService::class)->startMeeting($game);
    }

    public function test_mafia_player_can_propose_target(): void
    {
        $game = $this->createTestGame();

        $meeting = $this->createMeeting($game);

        $mafia = $game->players()
            ->where('team', 'mafia')
            ->first();

        $target = $game->players()
            ->where('team', 'town')
            ->first();

        $proposal = app(MafiaMeetingService::class)
            ->proposeTarget($meeting, $mafia, $target);

        $this->assertDatabaseHas('mafia_proposals', [
            'id' => $proposal->id,
            'meeting_id' => $meeting->id,
            'proposer_id' => $mafia->id,
            'target_id' => $target->id,
            'status' => 'pending',
        ]);
    }


    public function test_mafia_player_can_propose_no_kill(): void
    {
        $game = $this->createTestGame();

        $meeting = $this->createMeeting($game);

        $mafia = $game->players()
            ->where('team', 'mafia')
            ->first();

        $proposal = app(MafiaMeetingService::class)
            ->proposeNoKill($meeting, $mafia);

        $this->assertDatabaseHas('mafia_proposals', [
            'id' => $proposal->id,
            'meeting_id' => $meeting->id,
            'proposer_id' => $mafia->id,
            'target_id' => null,
            'proposal_type' => 'no_kill',
            'status' => 'pending',
        ]);
    }


    public function test_no_kill_proposal_is_accepted_after_all_mafia_confirm(): void
    {
        $game = $this->createTestGame();

        $meeting = $this->createMeeting($game);

        $mafiaPlayers = $game->players()
            ->where('team', 'mafia')
            ->get();

        $service = app(MafiaMeetingService::class);

        $proposal = $service->proposeNoKill(
            $meeting,
            $mafiaPlayers[0]
        );

        $service->respondToProposal(
            $proposal,
            $mafiaPlayers[1],
            'confirm'
        );

        $this->assertDatabaseHas('mafia_proposals', [
            'id' => $proposal->id,
            'proposal_type' => 'no_kill',
            'target_id' => null,
            'status' => 'accepted',
        ]);

        $this->assertDatabaseHas('mafia_meetings', [
            'id' => $meeting->id,
            'status' => 'completed',
        ]);
    }


    public function test_no_kill_proposal_can_be_rejected(): void
    {
        $game = $this->createTestGame(mafiaCount: 3);

        $meeting = $this->createMeeting($game);

        $mafiaPlayers = $game->players()
            ->where('team', 'mafia')
            ->get();

        $service = app(MafiaMeetingService::class);

        $proposal = $service->proposeNoKill(
            $meeting,
            $mafiaPlayers[0]
        );

        $service->respondToProposal(
            $proposal,
            $mafiaPlayers[1],
            'reject'
        );

        $this->assertDatabaseHas('mafia_proposals', [
            'id' => $proposal->id,
            'status' => 'rejected',
        ]);

        $this->assertDatabaseHas('mafia_meetings', [
            'id' => $meeting->id,
            'status' => 'open',
        ]);
    }


    public function test_only_rejector_can_make_next_no_kill_proposal(): void
    {
        $game = $this->createTestGame(mafiaCount: 3);

        $meeting = $this->createMeeting($game);

        $mafiaPlayers = $game->players()
            ->where('team', 'mafia')
            ->get();

        $service = app(MafiaMeetingService::class);

        $proposal = $service->proposeNoKill(
            $meeting,
            $mafiaPlayers[0]
        );

        $service->respondToProposal(
            $proposal,
            $mafiaPlayers[1],
            'reject'
        );

        // Третий мафиози не отклонял предложение.
        // Он не может создать следующее.
        try {
            $service->proposeNoKill(
                $meeting,
                $mafiaPlayers[2]
            );

            $this->fail('Другой мафиози не должен создавать предложение.');
        } catch (ValidationException $exception) {
            $this->assertTrue(true);
        }

        // Отклонивший предложение может создать новое.
        $nextProposal = $service->proposeNoKill(
            $meeting,
            $mafiaPlayers[1]
        );

        $this->assertSame('no_kill', $nextProposal->proposal_type);
        $this->assertSame('pending', $nextProposal->status);
        $this->assertSame($mafiaPlayers[1]->id, $nextProposal->proposer_id);
    }

    public function test_town_player_cannot_propose_target(): void
    {
        $game = $this->createTestGame();

        $meeting = $this->createMeeting($game);

        $town = $game->players()
            ->where('team', 'town')
            ->first();

        $target = $game->players()
            ->where('team', 'town')
            ->where('id', '!=', $town->id)
            ->first();

        $this->expectException(ValidationException::class);

        app(MafiaMeetingService::class)
            ->proposeTarget($meeting, $town, $target);
    }

    public function test_mafia_cannot_propose_another_mafia_player(): void
    {
        $game = $this->createTestGame();

        $meeting = $this->createMeeting($game);

        $mafiaPlayers = $game->players()
            ->where('team', 'mafia')
            ->get();

        $this->expectException(ValidationException::class);

        app(MafiaMeetingService::class)
            ->proposeTarget(
                $meeting,
                $mafiaPlayers[0],
                $mafiaPlayers[1]
            );
    }

    public function test_mafia_cannot_propose_eliminated_player(): void
    {
        $game = $this->createTestGame();

        $meeting = $this->createMeeting($game);

        $mafia = $game->players()
            ->where('team', 'mafia')
            ->first();

        $target = $game->players()
            ->where('team', 'town')
            ->first();

        $target->update([
            'is_alive' => false,
        ]);

        $this->expectException(ValidationException::class);

        app(MafiaMeetingService::class)
            ->proposeTarget($meeting, $mafia, $target);
    }

    public function test_second_proposal_is_forbidden_while_first_is_pending(): void
    {
        $game = $this->createTestGame();

        $meeting = $this->createMeeting($game);

        $mafiaPlayers = $game->players()
            ->where('team', 'mafia')
            ->get();

        $targets = $game->players()
            ->where('team', 'town')
            ->get();

        $service = app(MafiaMeetingService::class);

        $service->proposeTarget(
            $meeting,
            $mafiaPlayers[0],
            $targets[0]
        );

        $this->expectException(ValidationException::class);

        $service->proposeTarget(
            $meeting,
            $mafiaPlayers[1],
            $targets[1]
        );
    }

    public function test_single_alive_mafia_automatically_accepts_proposal(): void
    {
        $game = $this->createTestGame(mafiaCount: 1);

        $meeting = $this->createMeeting($game);

        $mafia = $game->players()
            ->where('team', 'mafia')
            ->first();

        $target = $game->players()
            ->where('team', 'town')
            ->first();

        $proposal = app(MafiaMeetingService::class)
            ->proposeTarget($meeting, $mafia, $target);

        $this->assertDatabaseHas('mafia_proposals', [
            'id' => $proposal->id,
            'status' => 'accepted',
        ]);

        $this->assertDatabaseHas('mafia_meetings', [
            'id' => $meeting->id,
            'status' => 'completed',
        ]);
    }

    private function createPendingProposal(int $mafiaCount = 2): array
    {
        $game = $this->createTestGame($mafiaCount);
        $meeting = $this->createMeeting($game);

        $mafiaPlayers = $game->players()
            ->where('team', 'mafia')
            ->get();

        $target = $game->players()
            ->where('team', 'town')
            ->first();

        $proposal = app(MafiaMeetingService::class)
            ->proposeTarget($meeting, $mafiaPlayers[0], $target);

        return [$game, $meeting, $mafiaPlayers, $proposal];
    }

    public function test_mafia_player_can_confirm_proposal(): void
    {
        [$game, $meeting, $mafiaPlayers, $proposal] =
            $this->createPendingProposal();

        app(MafiaMeetingService::class)->respondToProposal(
            $proposal,
            $mafiaPlayers[1],
            'confirm'
        );

        $this->assertDatabaseHas('mafia_proposal_responses', [
            'proposal_id' => $proposal->id,
            'game_player_id' => $mafiaPlayers[1]->id,
            'response' => 'confirm',
        ]);

        $this->assertDatabaseHas('mafia_proposals', [
            'id' => $proposal->id,
            'status' => 'accepted',
        ]);

        $this->assertDatabaseHas('mafia_meetings', [
            'id' => $meeting->id,
            'status' => 'completed',
        ]);
    }

    public function test_mafia_player_can_reject_proposal(): void
    {
        [, $meeting, $mafiaPlayers, $proposal] =
            $this->createPendingProposal(mafiaCount: 3);

        app(MafiaMeetingService::class)->respondToProposal(
            $proposal,
            $mafiaPlayers[1],
            'reject'
        );

        $this->assertDatabaseHas('mafia_proposal_responses', [
            'proposal_id' => $proposal->id,
            'game_player_id' => $mafiaPlayers[1]->id,
            'response' => 'reject',
        ]);

        $this->assertDatabaseHas('mafia_proposals', [
            'id' => $proposal->id,
            'status' => 'rejected',
        ]);

        $this->assertDatabaseHas('mafia_meetings', [
            'id' => $meeting->id,
            'status' => 'open',
        ]);
    }

    public function test_proposer_cannot_respond_to_own_proposal(): void
    {
        [, , $mafiaPlayers, $proposal] = $this->createPendingProposal();

        $this->expectException(ValidationException::class);

        app(MafiaMeetingService::class)->respondToProposal(
            $proposal,
            $mafiaPlayers[0],
            'confirm'
        );
    }

    public function test_town_player_cannot_respond_to_proposal(): void
    {
        [$game, , , $proposal] = $this->createPendingProposal();

        $town = $game->players()
            ->where('team', 'town')
            ->first();

        $this->expectException(ValidationException::class);

        app(MafiaMeetingService::class)->respondToProposal(
            $proposal,
            $town,
            'confirm'
        );
    }

    public function test_eliminated_mafia_player_cannot_respond(): void
    {
        [, , $mafiaPlayers, $proposal] = $this->createPendingProposal();

        $mafiaPlayers[1]->update(['is_alive' => false]);

        $this->expectException(ValidationException::class);

        app(MafiaMeetingService::class)->respondToProposal(
            $proposal,
            $mafiaPlayers[1],
            'confirm'
        );
    }

    public function test_mafia_player_cannot_respond_twice(): void
    {
        [, , $mafiaPlayers, $proposal] =
            $this->createPendingProposal(mafiaCount: 3);

        $service = app(MafiaMeetingService::class);

        $service->respondToProposal(
            $proposal,
            $mafiaPlayers[1],
            'confirm'
        );

        $this->expectException(ValidationException::class);

        $service->respondToProposal(
            $proposal,
            $mafiaPlayers[1],
            'confirm'
        );
    }

    public function test_proposal_is_accepted_only_after_all_mafia_confirm(): void
    {
        [, $meeting, $mafiaPlayers, $proposal] =
            $this->createPendingProposal(mafiaCount: 3);

        $service = app(MafiaMeetingService::class);

        $service->respondToProposal(
            $proposal,
            $mafiaPlayers[1],
            'confirm'
        );

        $this->assertDatabaseHas('mafia_proposals', [
            'id' => $proposal->id,
            'status' => 'pending',
        ]);

        $service->respondToProposal(
            $proposal,
            $mafiaPlayers[2],
            'confirm'
        );

        $this->assertDatabaseHas('mafia_proposals', [
            'id' => $proposal->id,
            'status' => 'accepted',
        ]);

        $this->assertDatabaseHas('mafia_meetings', [
            'id' => $meeting->id,
            'status' => 'completed',
        ]);
    }

    public function test_only_rejector_can_make_next_proposal(): void
    {
        [$game, $meeting, $mafiaPlayers] =
            $this->createPendingProposal(mafiaCount: 3);

        $town = $game->players()
            ->where('team', 'town')
            ->first();

        $service = app(MafiaMeetingService::class);

        $proposal = $meeting->proposals()->latest('id')->first();

        $service->respondToProposal(
            $proposal,
            $mafiaPlayers[1],
            'reject'
        );

        // Третий мафиози не отклонял предложение,
        // поэтому не может предложить новую цель.
        $this->expectException(ValidationException::class);

        $service->proposeTarget(
            $meeting,
            $mafiaPlayers[2],
            $town
        );
    }

}