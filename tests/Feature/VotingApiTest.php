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

        $response->assertOk()
            ->assertJson([
                'message' => 'Предварительный голос сохранён',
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
            'is_confirmed' => false,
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

        $response->assertOk();

        $this->assertDatabaseHas('votes', [
            'game_id' => $game->id,
            'voter_id' => $players[0]->id,
            'target_id' => null,
            'round' => 1,
            'is_confirmed' => false,
        ]);
    }

    public function test_player_can_change_preliminary_vote(): void
    {
        [$room, $game, $players] = $this->createVotingGame();

        $this->postJson(
            "/api/rooms/{$room->code}/vote",
            ['target_id' => $players[1]->id],
            ['Authorization' => 'Bearer player-token-1']
        )->assertOk();

        $this->postJson(
            "/api/rooms/{$room->code}/vote",
            ['target_id' => $players[2]->id],
            ['Authorization' => 'Bearer player-token-1']
        )->assertOk();

        $this->assertDatabaseCount('votes', 1);

        $this->assertDatabaseHas('votes', [
            'game_id' => $game->id,
            'voter_id' => $players[0]->id,
            'target_id' => $players[2]->id,
            'round' => 1,
            'is_confirmed' => false,
        ]);
    }

    public function test_player_can_confirm_vote(): void
    {
        [$room, $game, $players] = $this->createVotingGame();

        $this->postJson(
            "/api/rooms/{$room->code}/vote",
            ['target_id' => $players[1]->id],
            ['Authorization' => 'Bearer player-token-1']
        )->assertOk();

        $response = $this->postJson(
            "/api/rooms/{$room->code}/vote/confirm",
            [],
            ['Authorization' => 'Bearer player-token-1']
        );

        $response->assertOk();

        $this->assertDatabaseHas('votes', [
            'game_id' => $game->id,
            'voter_id' => $players[0]->id,
            'target_id' => $players[1]->id,
            'is_confirmed' => true,
        ]);
    }

    public function test_player_can_cancel_preliminary_vote(): void
    {
        [$room, $game, $players] = $this->createVotingGame();

        $this->postJson(
            "/api/rooms/{$room->code}/vote",
            ['target_id' => $players[1]->id],
            ['Authorization' => 'Bearer player-token-1']
        )->assertOk();

        $response = $this->postJson(
            "/api/rooms/{$room->code}/vote/cancel",
            [],
            ['Authorization' => 'Bearer player-token-1']
        );

        $response->assertOk();

        $this->assertDatabaseMissing('votes', [
            'game_id' => $game->id,
            'voter_id' => $players[0]->id,
            'round' => 1,
        ]);
    }

    public function test_player_cannot_change_confirmed_vote(): void
    {
        [$room, $game, $players] = $this->createVotingGame();

        $this->postJson(
            "/api/rooms/{$room->code}/vote",
            ['target_id' => $players[1]->id],
            ['Authorization' => 'Bearer player-token-1']
        )->assertOk();

        $this->postJson(
            "/api/rooms/{$room->code}/vote/confirm",
            [],
            ['Authorization' => 'Bearer player-token-1']
        )->assertOk();

        $this->postJson(
            "/api/rooms/{$room->code}/vote",
            ['target_id' => $players[2]->id],
            ['Authorization' => 'Bearer player-token-1']
        )->assertUnprocessable();

        $this->postJson(
            "/api/rooms/{$room->code}/vote/cancel",
            [],
            ['Authorization' => 'Bearer player-token-1']
        )->assertUnprocessable();

        $this->assertDatabaseHas('votes', [
            'game_id' => $game->id,
            'voter_id' => $players[0]->id,
            'target_id' => $players[1]->id,
            'is_confirmed' => true,
        ]);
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
                'is_confirmed' => true,
            ]);
        }

        // Один голос за четвёртого игрока
        Vote::create([
            'game_id' => $game->id,
            'voter_id' => $players[3]->id,
            'target_id' => $players[2]->id,
            'round' => 1,
            'is_confirmed' => true,
        ]);

        // Пятый игрок воздержался
        Vote::create([
            'game_id' => $game->id,
            'voter_id' => $players[4]->id,
            'target_id' => null,
            'round' => 1,
            'is_confirmed' => true,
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
                'is_confirmed' => true,
            ]);
        }

        // Два голоса за четвёртого игрока
        foreach ([2, 3] as $index) {
            Vote::create([
                'game_id' => $game->id,
                'voter_id' => $players[$index]->id,
                'target_id' => $players[3]->id,
                'round' => 1,
                'is_confirmed' => true,
            ]);
        }

        // Пятый игрок воздержался
        Vote::create([
            'game_id' => $game->id,
            'voter_id' => $players[4]->id,
            'target_id' => null,
            'round' => 1,
            'is_confirmed' => true,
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
                'is_confirmed' => true,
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
                'is_confirmed' => true,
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
                'is_confirmed' => true,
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
                'is_confirmed' => true,
            ]);
        }

        // Пятый игрок воздерживается
        Vote::create([
            'game_id' => $game->id,
            'voter_id' => $players[4]->id,
            'target_id' => null,
            'round' => 1,
            'is_confirmed' => true,
        ]);

        $votingService = app(VotingService::class);

        $this->assertTrue($votingService->hasEveryoneVoted($game));
    }

    public function test_town_wins_when_last_mafia_player_is_eliminated(): void
    {
        [$room, $game, $players] = $this->createVotingGame();

        // Первый игрок — мафия
        $players[0]->update([
            'role' => 'mafia',
            'team' => 'mafia',
        ]);

        // Остальные игроки — мирные жители
        // Все голосуют против мафии, кроме неё самой
        for ($i = 1; $i < 5; $i++) {
            $headers = [
                'Authorization' => "Bearer player-token-" . ($i + 1),
            ];

            $this->postJson(
                "/api/rooms/{$room->code}/vote",
                ['target_id' => $players[0]->id],
                $headers
            )->assertOk();

            $this->postJson(
                "/api/rooms/{$room->code}/vote/confirm",
                [],
                $headers
            )->assertOk();
        }

        // Мафия воздерживается
        $headers = [
            'Authorization' => 'Bearer player-token-1',
        ];

        $this->postJson(
            "/api/rooms/{$room->code}/vote",
            ['target_id' => null],
            $headers
        )->assertOk();

        $response = $this->postJson(
            "/api/rooms/{$room->code}/vote/confirm",
            [],
            $headers
        );

        $response->assertOk()
            ->assertJson([
                'voting_completed' => true,
                'resolution' => [
                    'result' => 'eliminated',
                    'winner' => 'town',
                    'game_finished' => true,
                ],
            ]);

        $this->assertDatabaseHas('games', [
            'id' => $game->id,
            'status' => 'finished',
            'winner' => 'town',
        ]);

        $this->assertNotNull($game->fresh()->finished_at);
    }

    public function test_mafia_wins_when_its_count_equals_town_count(): void
    {
        [$room, $game, $players] = $this->createVotingGame();

        // Два мафиози
        $players[0]->update(['team' => 'mafia', 'role' => 'mafia']);
        $players[1]->update(['team' => 'mafia', 'role' => 'mafia']);

        // Один игрок уже выбыл до этого голосования.
        // Остаются 2 мафиози и 2 мирных.
        $players[4]->update(['is_alive' => false]);

        // Оба мафиози и один мирный голосуют против второго мирного.
        foreach ([0, 1, 3] as $index) {
            $headers = [
                'Authorization' => 'Bearer player-token-' . ($index + 1),
            ];

            $this->postJson(
                "/api/rooms/{$room->code}/vote",
                ['target_id' => $players[2]->id],
                $headers
            )->assertOk();

            $this->postJson(
                "/api/rooms/{$room->code}/vote/confirm",
                [],
                $headers
            )->assertOk();
        }

        // Второй мирный воздерживается
        $headers = [
            'Authorization' => 'Bearer player-token-3',
        ];

        $this->postJson(
            "/api/rooms/{$room->code}/vote",
            ['target_id' => null],
            $headers
        )->assertOk();

        $response = $this->postJson(
            "/api/rooms/{$room->code}/vote/confirm",
            [],
            $headers
        );

        $response->assertOk()
            ->assertJson([
                'voting_completed' => true,
                'resolution' => [
                    'result' => 'eliminated',
                    'winner' => 'mafia',
                    'game_finished' => true,
                ],
            ]);

        $this->assertDatabaseHas('games', [
            'id' => $game->id,
            'status' => 'finished',
            'winner' => 'mafia',
        ]);

        $this->assertNotNull($game->fresh()->finished_at);
    }

    public function test_game_continues_when_mafia_has_not_reached_parity(): void
    {
        [$room, $game, $players] = $this->createVotingGame();

        // Один мафиози и четыре мирных
        $players[0]->update([
            'role' => 'mafia',
            'team' => 'mafia',
        ]);

        for ($i = 0; $i < 5; $i++) {
            $targetId = $i === 1 ? null : $players[1]->id;

            $headers = [
                'Authorization' => 'Bearer player-token-' . ($i + 1),
            ];

            $this->postJson(
                "/api/rooms/{$room->code}/vote",
                ['target_id' => $targetId],
                $headers
            )->assertOk();

            $this->postJson(
                "/api/rooms/{$room->code}/vote/confirm",
                [],
                $headers
            )->assertOk();
        }

        $this->assertDatabaseHas('games', [
            'id' => $game->id,
            'status' => 'active',
            'winner' => null,
        ]);

        $this->assertNull($game->fresh()->finished_at);
    }

    public function test_game_moves_to_next_night_after_player_elimination(): void
    {
        [$room, $game, $players] = $this->createVotingGame();

        // Первый игрок — мафия.
        $players[0]->update([
            'role' => 'mafia',
            'team' => 'mafia',
        ]);

        // Первые четыре игрока голосуют против пятого.
        for ($i = 0; $i < 4; $i++) {
            $headers = [
                'Authorization' => 'Bearer player-token-' . ($i + 1),
            ];

            $this->postJson(
                "/api/rooms/{$room->code}/vote",
                ['target_id' => $players[4]->id],
                $headers
            )->assertOk();

            $this->postJson(
                "/api/rooms/{$room->code}/vote/confirm",
                [],
                $headers
            )->assertOk();
        }

        // Пятый игрок воздерживается.
        $headers = [
            'Authorization' => 'Bearer player-token-5',
        ];

        $this->postJson(
            "/api/rooms/{$room->code}/vote",
            ['target_id' => null],
            $headers
        )->assertOk();

        $this->postJson(
            "/api/rooms/{$room->code}/vote/confirm",
            [],
            $headers
        )->assertOk();

        // Проверяем переход к следующей ночи.
        $this->assertDatabaseHas('games', [
            'id' => $game->id,
            'status' => 'active',
            'phase' => 'night',
            'round' => 2,
        ]);

        // Проверяем создание нового совещания мафии.
        $this->assertDatabaseHas('mafia_meetings', [
            'game_id' => $game->id,
            'round' => 2,
            'status' => 'open',
        ]);

        // Проверяем, что игра ожидает ход мафии.
        $this->assertEquals('mafia', $game->fresh()->night_step);

        // Проверяем, что совещание мафии бессрочное.
        $meeting = \App\Models\MafiaMeeting::where('game_id', $game->id)
            ->where('round', 2)
            ->firstOrFail();

        $this->assertEquals(
            0,
            $meeting->started_at->diffInSeconds($meeting->deadline_at)
        );

        // Проверяем, что пятый игрок выбыл.
        $this->assertFalse($players[4]->fresh()->is_alive);
    }

    public function test_game_moves_to_next_night_after_draw(): void
    {
        [$room, $game, $players] = $this->createVotingGame();

        // Первый игрок — мафия.
        $players[0]->update([
            'role' => 'mafia',
            'team' => 'mafia',
        ]);

        // Два голоса за пятого игрока
        foreach ([0, 1] as $index) {
        $headers = [
            'Authorization' => 'Bearer player-token-' . ($index + 1),
        ];

        $this->postJson(
            "/api/rooms/{$room->code}/vote",
            ['target_id' => $players[4]->id],
            $headers
        )->assertOk();

        $this->postJson(
            "/api/rooms/{$room->code}/vote/confirm",
            [],
            $headers
        )->assertOk();
    }

        // Два голоса за второго игрока
        foreach ([2, 3] as $index) {
            $headers = [
                'Authorization' => 'Bearer player-token-' . ($index + 1),
            ];

            $this->postJson(
                "/api/rooms/{$room->code}/vote",
                ['target_id' => $players[1]->id],
                $headers
            )->assertOk();

            $this->postJson(
                "/api/rooms/{$room->code}/vote/confirm",
                [],
                $headers
            )->assertOk();
        }

        // Пятый игрок воздерживается
        $headers = [
            'Authorization' => 'Bearer player-token-5',
        ];

        $this->postJson(
            "/api/rooms/{$room->code}/vote",
            ['target_id' => null],
            $headers
        )->assertOk();

        $this->postJson(
            "/api/rooms/{$room->code}/vote/confirm",
            [],
            $headers
        )->assertOk();

        $this->assertDatabaseHas('games', [
            'id' => $game->id,
            'status' => 'active',
            'phase' => 'night',
            'round' => 2,
        ]);

        // Все игроки остались живы
        foreach ($players as $player) {
            $this->assertTrue($player->fresh()->is_alive);
        }
    }

    public function test_game_moves_to_next_night_when_everyone_abstains(): void
    {
        [$room, $game, $players] = $this->createVotingGame();

        // Первый игрок — мафия.
        $players[0]->update([
            'role' => 'mafia',
            'team' => 'mafia',
        ]);

        foreach ($players as $index => $player) {
            $headers = [
                'Authorization' => 'Bearer player-token-' . ($index + 1),
            ];

            $this->postJson(
                "/api/rooms/{$room->code}/vote",
                ['target_id' => null],
                $headers
            )->assertOk();

            $this->postJson(
                "/api/rooms/{$room->code}/vote/confirm",
                [],
                $headers
            )->assertOk();
        }

        $this->assertDatabaseHas('games', [
            'id' => $game->id,
            'status' => 'active',
            'phase' => 'night',
            'round' => 2,
        ]);

        foreach ($players as $player) {
            $this->assertTrue($player->fresh()->is_alive);
        }
    }

    public function test_moderator_mode_does_not_automatically_advance_phase(): void
    {
        [$room, $game, $players] = $this->createVotingGame();

        // Первый игрок — мафия.
        $players[0]->update([
            'role' => 'mafia',
            'team' => 'mafia',
        ]);

        // Переключаем комнату в режим ведущего
        $room->update([
            'mode' => 'moderator',
        ]);

        // Все игроки воздерживаются
        foreach ($players as $index => $player) {
            $headers = [
                'Authorization' => 'Bearer player-token-' . ($index + 1),
            ];

            $this->postJson(
                "/api/rooms/{$room->code}/vote",
                ['target_id' => null],
                $headers
            )->assertOk();

            $this->postJson(
                "/api/rooms/{$room->code}/vote/confirm",
                [],
                $headers
            )->assertOk();
        }

        // Фаза и раунд не изменились
        $this->assertDatabaseHas('games', [
            'id' => $game->id,
            'status' => 'active',
            'phase' => 'voting',
            'round' => 1,
        ]);
    }
}