<?php

namespace Tests\Feature;

use App\Models\Room;
use App\Models\RoomPlayer;
use App\Models\Game;
use App\Models\GamePlayer;
use App\Models\MafiaProposal;
use App\Services\MafiaMeetingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class MafiaApiTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Создаёт игру с мафиози и мирными жителями.
     */
    private function createMafiaGame(
        string $code = 'ABC123',
        int $mafiaCount = 3
    ): array {
        $room = Room::create([
            'code' => $code,
            'host_nickname' => 'Tester',
            'host_token_hash' => hash('sha256', "host-token-{$code}"),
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

        $players = [];
        $tokens = [];

        // Создаём мафиози и мирных жителей.
        $totalPlayers = $mafiaCount + 2;

        for ($i = 1; $i <= $totalPlayers; $i++) {

            $token = "player-token-{$code}-{$i}";

            $roomPlayer = RoomPlayer::create([
                'room_id' => $room->id,
                'nickname' => "Player{$i}",
                'token_hash' => hash('sha256', $token),
                'is_ready' => true,
                'is_connected' => true,
                'last_seen_at' => now(),
            ]);

            $isMafia = $i <= $mafiaCount;

            $gamePlayer = GamePlayer::create([
                'game_id' => $game->id,
                'room_player_id' => $roomPlayer->id,
                'role' => $isMafia ? 'mafia' : 'citizen',
                'team' => $isMafia ? 'mafia' : 'town',
                'is_alive' => true,
            ]);

            $players[] = $gamePlayer;
            $tokens[] = $token;
        }

        // Запускаем совещание мафии.
        $meeting = app(MafiaMeetingService::class)
            ->startMeeting($game);

        return [
            $room,
            $game,
            $players,
            $tokens,
            $meeting,
        ];
    }


    /**
     * Мафия может предложить цель.
     */
    public function test_mafia_player_can_propose_target(): void
    {
        [$room, $game, $players, $tokens] =
            $this->createMafiaGame();

        $target = $players[3];

        $response = $this->postJson(
            "/api/rooms/{$room->code}/mafia/proposals",
            [
                'target_id' => $target->id,
            ],
            [
                'Authorization' => "Bearer {$tokens[0]}",
            ]
        );

        $response->assertCreated()
            ->assertJson([
                'message' => 'Предложение успешно создано',
                'proposal' => [
                    'proposer_id' => $players[0]->id,
                    'target_id' => $target->id,
                    'status' => 'pending',
                ],
            ]);

        $this->assertDatabaseHas('mafia_proposals', [
            'meeting_id' => $game->mafiaMeetings()->first()->id,
            'proposer_id' => $players[0]->id,
            'target_id' => $target->id,
            'status' => 'pending',
        ]);
    }

    /**
     * Мафия может предложить никого не убивать.
     */
    public function test_mafia_player_can_propose_no_kill(): void
    {
        [$room, $game, $players, $tokens] =
            $this->createMafiaGame();

        $response = $this->postJson(
            "/api/rooms/{$room->code}/mafia/proposals",
            [
                'proposal_type' => 'no_kill',
            ],
            [
                'Authorization' => "Bearer {$tokens[0]}",
            ]
        );

        $response->assertCreated()
            ->assertJson([
                'message' => 'Предложение успешно создано',
                'proposal' => [
                    'proposer_id' => $players[0]->id,
                    'proposal_type' => 'no_kill',
                    'target_id' => null,
                    'status' => 'pending',
                ],
            ]);

        $this->assertDatabaseHas('mafia_proposals', [
            'meeting_id' => $game->mafiaMeetings()->first()->id,
            'proposer_id' => $players[0]->id,
            'proposal_type' => 'no_kill',
            'target_id' => null,
            'status' => 'pending',
        ]);
    }

    /**
     * Мирный житель не может предложить цель.
     */
    public function test_town_player_cannot_propose_target(): void
    {
        [$room, $game, $players, $tokens] =
            $this->createMafiaGame();

        $response = $this->postJson(
            "/api/rooms/{$room->code}/mafia/proposals",
            [
                'target_id' => $players[4]->id,
            ],
            [
                'Authorization' => "Bearer {$tokens[3]}",
            ]
        );

        $response->assertUnprocessable();

        $this->assertDatabaseCount('mafia_proposals', 0);
    }


    /**
     * Нельзя создавать предложение без токена.
     */
    public function test_proposal_requires_player_token(): void
    {
        [$room] = $this->createMafiaGame();

        $response = $this->postJson(
            "/api/rooms/{$room->code}/mafia/proposals",
            [
                'target_id' => 4,
            ]
        );

        $response->assertUnauthorized();
    }


    /**
     * Игрок не может использовать токен другой комнаты.
     */
    public function test_player_cannot_access_another_room_mafia_api(): void
    {
        [$roomA, , , $tokensA] =
            $this->createMafiaGame('ABC123');

        [$roomB] = $this->createMafiaGame('DEF456');

        $response = $this->postJson(
            "/api/rooms/{$roomB->code}/mafia/proposals",
            [
                'target_id' => 4,
            ],
            [
                'Authorization' => "Bearer {$tokensA[0]}",
            ]
        );

        $response->assertForbidden();
    }


    /**
     * Мафиози может подтвердить предложение.
     */
    public function test_mafia_player_can_confirm_proposal(): void
    {
        [$room, $game, $players, $tokens, $meeting] =
            $this->createMafiaGame();

        // Первый мафиози предлагает цель.
        $proposal = app(MafiaMeetingService::class)
            ->proposeTarget(
                $meeting,
                $players[0],
                $players[3]
            );

        // Второй мафиози подтверждает.
        $response = $this->postJson(
            "/api/rooms/{$room->code}/mafia/proposals/{$proposal->id}/respond",
            [
                'response' => 'confirm',
            ],
            [
                'Authorization' => "Bearer {$tokens[1]}",
            ]
        );

        $response->assertOk()
            ->assertJson([
                'message' => 'Ваш ответ принят',
                'proposal' => [
                    'id' => $proposal->id,
                    'status' => 'pending',
                ],
                'meeting' => [
                    'status' => 'open',
                ],
            ]);

        $this->assertDatabaseHas('mafia_proposal_responses', [
            'proposal_id' => $proposal->id,
            'game_player_id' => $players[1]->id,
            'response' => 'confirm',
        ]);
    }


    /**
     * Мафиози может отклонить предложение.
     */
    public function test_mafia_player_can_reject_proposal(): void
    {
        [$room, $game, $players, $tokens, $meeting] =
            $this->createMafiaGame();

        $proposal = app(MafiaMeetingService::class)
            ->proposeTarget(
                $meeting,
                $players[0],
                $players[3]
            );

        $response = $this->postJson(
            "/api/rooms/{$room->code}/mafia/proposals/{$proposal->id}/respond",
            [
                'response' => 'reject',
            ],
            [
                'Authorization' => "Bearer {$tokens[1]}",
            ]
        );

        $response->assertOk()
            ->assertJson([
                'proposal' => [
                    'id' => $proposal->id,
                    'status' => 'rejected',
                ],
                'meeting' => [
                    'status' => 'open',
                ],
            ]);

        $this->assertDatabaseHas('mafia_proposal_responses', [
            'proposal_id' => $proposal->id,
            'game_player_id' => $players[1]->id,
            'response' => 'reject',
        ]);
    }


    /**
     * Нельзя ответить на предложение дважды.
     */
    public function test_mafia_player_cannot_respond_twice(): void
    {
        [$room, $game, $players, $tokens, $meeting] =
            $this->createMafiaGame();

        $proposal = app(MafiaMeetingService::class)
            ->proposeTarget(
                $meeting,
                $players[0],
                $players[3]
            );

        $url = "/api/rooms/{$room->code}/mafia/proposals/{$proposal->id}/respond";

        // Первый ответ.
        $this->postJson(
            $url,
            ['response' => 'confirm'],
            ['Authorization' => "Bearer {$tokens[1]}"]
        )->assertOk();

        // Повторный ответ.
        $this->postJson(
            $url,
            ['response' => 'confirm'],
            ['Authorization' => "Bearer {$tokens[1]}"]
        )->assertUnprocessable();

        $this->assertDatabaseCount('mafia_proposal_responses', 1);
    }


    /**
     * Нельзя отвечать на предложение из другой игры.
     */
    public function test_player_cannot_respond_to_proposal_from_another_game(): void
    {
        [$roomA, $gameA, $playersA, $tokensA] =
            $this->createMafiaGame('ABC123');

        [, $gameB, $playersB, , $meetingB] =
            $this->createMafiaGame('DEF456');

        // Создаём предложение во второй игре.
        $proposal = app(MafiaMeetingService::class)
            ->proposeTarget(
                $meetingB,
                $playersB[0],
                $playersB[3]
            );

        // Пытаемся ответить на него из первой комнаты.
        $response = $this->postJson(
            "/api/rooms/{$roomA->code}/mafia/proposals/{$proposal->id}/respond",
            [
                'response' => 'confirm',
            ],
            [
                'Authorization' => "Bearer {$tokensA[1]}",
            ]
        );

        $response->assertNotFound();
    }

    public function test_living_mafia_player_can_view_meeting_state(): void
    {
        [$room, $game, $players, $tokens] = $this->createMafiaGame();

        // Создаём предложение от первого мафиози.
        $proposal = app(\App\Services\MafiaMeetingService::class)
            ->proposeTarget(
                $game->mafiaMeetings()->first(),
                $players[0],
                $players[3]
            );

        // Второй мафиози получает состояние совещания.
        $response = $this->getJson(
            "/api/rooms/{$room->code}/mafia/meeting",
            [
                'Authorization' => "Bearer {$tokens[1]}",
            ]
        );

        $response->assertOk()
            ->assertJsonPath('meeting.status', 'open')
            ->assertJsonPath('proposal.id', $proposal->id)
            ->assertJsonPath('proposal.target_id', $players[3]->id)
            ->assertJsonPath('proposal.status', 'pending');
    }

    /**
     * Состояние совещания корректно возвращает предложение no_kill.
     */
    public function test_meeting_state_returns_no_kill_proposal(): void
    {
        [$room, $game, $players, $tokens, $meeting] =
            $this->createMafiaGame();

        // Первый мафиози предлагает никого не убивать.
        $proposal = app(MafiaMeetingService::class)
            ->proposeNoKill(
                $meeting,
                $players[0]
            );

        // Второй мафиози получает состояние совещания.
        $response = $this->getJson(
            "/api/rooms/{$room->code}/mafia/meeting",
            [
                'Authorization' => "Bearer {$tokens[1]}",
            ]
        );

        $response->assertOk()
            ->assertJsonPath('proposal.id', $proposal->id)
            ->assertJsonPath('proposal.proposal_type', 'no_kill')
            ->assertJsonPath('proposal.target_id', null)
            ->assertJsonPath('proposal.target', null)
            ->assertJsonPath('proposal.status', 'pending');
    }

    public function test_town_player_cannot_view_meeting_state(): void
    {
        [$room, $game, $players, $tokens] = $this->createMafiaGame();

        $response = $this->getJson(
            "/api/rooms/{$room->code}/mafia/meeting",
            [
                'Authorization' => "Bearer {$tokens[3]}",
            ]
        );

        $response->assertForbidden();
    }

    public function test_eliminated_mafia_player_cannot_view_meeting_state(): void
    {
        [$room, $game, $players, $tokens] = $this->createMafiaGame();

        // Выбывание первого мафиози.
        $players[0]->update([
            'is_alive' => false,
        ]);

        $response = $this->getJson(
            "/api/rooms/{$room->code}/mafia/meeting",
            [
                'Authorization' => "Bearer {$tokens[0]}",
            ]
        );

        $response->assertForbidden();
    }

    public function test_meeting_state_contains_player_nicknames_and_responses(): void
    {
        [$room, $game, $players, $tokens, $meeting] =
            $this->createMafiaGame();

        // Первый мафиози предлагает цель.
        $proposal = app(MafiaMeetingService::class)
            ->proposeTarget(
                $meeting,
                $players[0],
                $players[3]
            );

        // Второй мафиози подтверждает предложение.
        app(MafiaMeetingService::class)
            ->respondToProposal(
                $proposal,
                $players[1],
                'confirm'
            );

        // Получаем состояние совещания от третьего мафиози.
        $response = $this->getJson(
            "/api/rooms/{$room->code}/mafia/meeting",
            [
                'Authorization' => "Bearer {$tokens[2]}",
            ]
        );

        $response->assertOk()
            ->assertJsonPath('proposal.proposer.nickname', 'Player1')
            ->assertJsonPath('proposal.target.nickname', 'Player4')
            ->assertJsonPath('proposal.responses.0.nickname', 'Player2')
            ->assertJsonPath('proposal.responses.0.response', 'confirm');
    }
}
