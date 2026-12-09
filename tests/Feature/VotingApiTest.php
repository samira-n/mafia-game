<?php

namespace Tests\Feature;

use App\Models\Room;
use App\Models\RoomPlayer;
use App\Models\Game;
use App\Models\GamePlayer;
use App\Models\Vote;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;
use App\Services\VotingService;

class VotingApiTest extends TestCase
{
    use RefreshDatabase;

    private function createVotingGame(): array
    {
        $room = Room::create([
            'code' => 'ABC123',
            'host_nickname' => 'Samira',
            'host_token_hash' => hash('sha256', 'host-token'),
            'mode' => 'automatic',
            'status' => 'playing',
        ]);

        $game = Game::create([
            'room_id' => $room->id,
            'status' => 'active',
            'phase' => 'voting',
            'round' => 1,
            'started_at' => now(),
            'phase_started_at' => now(),
        ]);

        $players = [];

        for ($i = 1; $i <= 5; $i++) {
            $roomPlayer = RoomPlayer::create([
                'room_id' => $room->id,
                'nickname' => "Player{$i}",
                'token_hash' => hash('sha256', "player-token-{$i}"),
                'is_ready' => true,
                'is_connected' => true,
                'last_seen_at' => now(),
            ]);

            $players[] = GamePlayer::create([
                'game_id' => $game->id,
                'room_player_id' => $roomPlayer->id,
                'role' => 'citizen',
                'team' => 'town',
                'is_alive' => true,
            ]);
        }

        return [$room, $game, $players];
    }

    public function test_player_can_vote_for_another_player(): void
    {
        [$room, $game, $players] = $this->createVotingGame();

        $response = $this->postJson(
            "/api/rooms/{$room->code}/vote",
            [
                'target_id' => $players[1]->id,
            ],
            [
                'Authorization' => 'Bearer player-token-1',
            ]
        );

        $response->assertCreated()
            ->assertJson([
                'message' => 'Ваш голос принят',
                'vote' => [
                    'target_id' => $players[1]->id,
                    'round' => 1,
                ],
            ]);

        $this->assertDatabaseHas('votes', [
            'game_id' => $game->id,
            'voter_id' => $players[0]->id,
            'target_id' => $players[1]->id,
            'round' => 1,
        ]);
    }

    public function test_player_can_abstain_from_voting(): void
    {
        [$room, $game, $players] = $this->createVotingGame();

        $response = $this->postJson(
            "/api/rooms/{$room->code}/vote",
            [
                'target_id' => null,
            ],
            [
                'Authorization' => 'Bearer player-token-1',
            ]
        );

        $response->assertCreated();

        $this->assertDatabaseHas('votes', [
            'game_id' => $game->id,
            'voter_id' => $players[0]->id,
            'target_id' => null,
            'round' => 1,
        ]);
    }

    public function test_player_cannot_vote_twice(): void
    {
        [$room, $game, $players] = $this->createVotingGame();

        $this->postJson(
            "/api/rooms/{$room->code}/vote",
            ['target_id' => $players[1]->id],
            ['Authorization' => 'Bearer player-token-1']
        )->assertCreated();

        $this->postJson(
            "/api/rooms/{$room->code}/vote",
            ['target_id' => $players[2]->id],
            ['Authorization' => 'Bearer player-token-1']
        )->assertUnprocessable();

        $this->assertDatabaseCount('votes', 1);
    }

    public function test_player_cannot_vote_for_eliminated_player(): void
    {
        [$room, $game, $players] = $this->createVotingGame();

        $players[1]->update([
            'is_alive' => false,
        ]);

        $response = $this->postJson(
            "/api/rooms/{$room->code}/vote",
            ['target_id' => $players[1]->id],
            ['Authorization' => 'Bearer player-token-1']
        );

        $response->assertUnprocessable();

        $this->assertDatabaseCount('votes', 0);
    }

    public function test_eliminated_player_cannot_vote(): void
    {
        [$room, $game, $players] = $this->createVotingGame();

        $players[0]->update([
            'is_alive' => false,
        ]);

        $response = $this->postJson(
            "/api/rooms/{$room->code}/vote",
            ['target_id' => $players[1]->id],
            ['Authorization' => 'Bearer player-token-1']
        );

        $response->assertUnprocessable();

        $this->assertDatabaseCount('votes', 0);
    }

    public function test_player_cannot_vote_outside_voting_phase(): void
    {
        [$room, $game, $players] = $this->createVotingGame();

        $game->update([
            'phase' => 'night',
        ]);

        $response = $this->postJson(
            "/api/rooms/{$room->code}/vote",
            ['target_id' => $players[1]->id],
            ['Authorization' => 'Bearer player-token-1']
        );

        $response->assertUnprocessable();

        $this->assertDatabaseCount('votes', 0);
    }

    public function test_player_with_most_votes_is_eliminated(): void
    {
        [$room, $game, $players] = $this->createVotingGame();

        // Три голоса за пятого игрока
        foreach ([0, 1, 2] as $index) {
            Vote::create([
                'game_id' => $game->id,
                'voter_id' => $players[$index]->id,
                'target_id' => $players[4]->id,
                'round' => 1,
            ]);
        }

        // Один голос за четвёртого игрока
        Vote::create([
            'game_id' => $game->id,
            'voter_id' => $players[3]->id,
            'target_id' => $players[2]->id,
            'round' => 1,
        ]);

        // Пятый игрок воздержался
        Vote::create([
            'game_id' => $game->id,
            'voter_id' => $players[4]->id,
            'target_id' => null,
            'round' => 1,
        ]);

        $result = app(\App\Services\VotingService::class)
            ->resolveVoting($game);

        $this->assertEquals('eliminated', $result['result']);

        $this->assertEquals(
            $players[4]->id,
            $result['eliminated_player_id']
        );

        $this->assertFalse($players[4]->fresh()->is_alive);
        $this->assertNotNull($players[4]->fresh()->eliminated_at);
    }

    public function test_voting_ends_in_draw_when_players_have_equal_votes(): void
    {
        [$room, $game, $players] = $this->createVotingGame();

        // Два голоса за пятого игрока
        foreach ([0, 1] as $index) {
            Vote::create([
                'game_id' => $game->id,
                'voter_id' => $players[$index]->id,
                'target_id' => $players[4]->id,
                'round' => 1,
            ]);
        }

        // Два голоса за четвёртого игрока
        foreach ([2, 3] as $index) {
            Vote::create([
                'game_id' => $game->id,
                'voter_id' => $players[$index]->id,
                'target_id' => $players[3]->id,
                'round' => 1,
            ]);
        }

        // Пятый игрок воздержался
        Vote::create([
            'game_id' => $game->id,
            'voter_id' => $players[4]->id,
            'target_id' => null,
            'round' => 1,
        ]);

        $result = app(\App\Services\VotingService::class)
            ->resolveVoting($game);

        $this->assertEquals('draw', $result['result']);
        $this->assertNull($result['eliminated_player_id']);

        // Все игроки остались живы
        foreach ($players as $player) {
            $this->assertTrue($player->fresh()->is_alive);
        }
    }

    public function test_no_player_is_eliminated_if_everyone_abstains(): void
    {
        [$room, $game, $players] = $this->createVotingGame();

        foreach ($players as $player) {
            Vote::create([
                'game_id' => $game->id,
                'voter_id' => $player->id,
                'target_id' => null,
                'round' => 1,
            ]);
        }

        $result = app(\App\Services\VotingService::class)
            ->resolveVoting($game);

        $this->assertEquals('no_votes', $result['result']);
        $this->assertNull($result['eliminated_player_id']);

        foreach ($players as $player) {
            $this->assertTrue($player->fresh()->is_alive);
        }
    }

    public function test_voting_is_not_complete_if_not_everyone_has_voted(): void
    {
        [$room, $game, $players] = $this->createVotingGame();

        // Голосуют только 4 из 5 игроков
        for ($i = 0; $i < 4; $i++) {
            Vote::create([
                'game_id' => $game->id,
                'voter_id' => $players[$i]->id,
                'target_id' => $players[4]->id,
                'round' => 1,
            ]);
        }

        $votingService = app(VotingService::class);

        $this->assertFalse($votingService->hasEveryoneVoted($game));
    }

    public function test_voting_is_complete_if_everyone_has_voted(): void
    {
        [$room, $game, $players] = $this->createVotingGame();

        // Все 5 игроков отдали голоса
        foreach ($players as $player) {
            Vote::create([
                'game_id' => $game->id,
                'voter_id' => $player->id,
                'target_id' => $players[4]->id,
                'round' => 1,
            ]);
        }

        $votingService = app(VotingService::class);

        $this->assertTrue($votingService->hasEveryoneVoted($game));
    }

    public function test_abstention_counts_as_a_vote(): void
    {
        [$room, $game, $players] = $this->createVotingGame();

        // Первые 4 игрока голосуют за пятого
        for ($i = 0; $i < 4; $i++) {
            Vote::create([
                'game_id' => $game->id,
                'voter_id' => $players[$i]->id,
                'target_id' => $players[4]->id,
                'round' => 1,
            ]);
        }

        // Пятый игрок воздерживается
        Vote::create([
            'game_id' => $game->id,
            'voter_id' => $players[4]->id,
            'target_id' => null,
            'round' => 1,
        ]);

        $votingService = app(VotingService::class);

        $this->assertTrue($votingService->hasEveryoneVoted($game));
    }
}