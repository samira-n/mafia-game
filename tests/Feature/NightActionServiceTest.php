<?php

namespace Tests\Feature;

use App\Models\Game;
use App\Models\Room;
use App\Models\GameAction;
use App\Services\NightActionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class NightActionServiceTest extends TestCase
{
    use RefreshDatabase;

    private function createTestGame(
        string $phase = 'night',
        bool $doctorAlive = true
    ): array {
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
            'phase' => $phase,
            'night_step' => 'doctor',
            'round' => 1,
            'started_at' => now(),
            'phase_started_at' => now(),
        ]);

        $doctorRoomPlayer = $room->players()->create([
            'nickname' => 'Doctor',
            'token_hash' => hash('sha256', random_bytes(32)),
            'is_ready' => true,
            'is_connected' => true,
        ]);

        $doctor = $game->players()->create([
            'room_player_id' => $doctorRoomPlayer->id,
            'role' => 'doctor',
            'team' => 'town',
            'is_alive' => $doctorAlive,
        ]);

        $townRoomPlayer = $room->players()->create([
            'nickname' => 'Citizen',
            'token_hash' => hash('sha256', random_bytes(32)),
            'is_ready' => true,
            'is_connected' => true,
        ]);

        $town = $game->players()->create([
            'room_player_id' => $townRoomPlayer->id,
            'role' => 'citizen',
            'team' => 'town',
            'is_alive' => true,
        ]);

        return [$game, $doctor, $town];
    }

    public function test_doctor_can_save_another_player(): void
    {
        [$game, $doctor, $town] = $this->createTestGame();

        $service = new NightActionService();

        $action = $service->submitDoctorSave($game, $doctor, $town);

        $this->assertSame('doctor_save', $action->action_type);
        $this->assertSame($doctor->id, $action->actor_id);
        $this->assertSame($town->id, $action->target_id);
        $this->assertSame(1, $action->round);
    }

    public function test_doctor_can_save_himself(): void
    {
        [$game, $doctor] = $this->createTestGame();

        $service = new NightActionService();

        $action = $service->submitDoctorSave($game, $doctor, $doctor);

        $this->assertSame($doctor->id, $action->target_id);
    }

    public function test_doctor_can_save_same_player_in_next_round(): void
    {
        [$game, $doctor, $town] = $this->createTestGame();

        $service = new NightActionService();

        $service->submitDoctorSave($game, $doctor, $town);

        $game->update(['round' => 2]);

        $action = $service->submitDoctorSave(
            $game->fresh(),
            $doctor->fresh(),
            $town->fresh()
        );

        $this->assertSame(2, $action->round);

        $this->assertDatabaseCount('game_actions', 2);
    }

    public function test_doctor_cannot_act_twice_in_same_night(): void
    {
        [$game, $doctor, $town] = $this->createTestGame();

        $service = new NightActionService();

        $service->submitDoctorSave($game, $doctor, $town);

        $this->expectException(ValidationException::class);

        $service->submitDoctorSave($game, $doctor, $doctor);
    }

    public function test_citizen_cannot_use_doctor_action(): void
    {
        [$game, $doctor, $town] = $this->createTestGame();

        $service = new NightActionService();

        $this->expectException(ValidationException::class);

        $service->submitDoctorSave($game, $town, $doctor);
    }

    public function test_eliminated_doctor_cannot_save_player(): void
    {
        [$game, $doctor, $town] = $this->createTestGame(
            doctorAlive: false
        );

        $service = new NightActionService();

        $this->expectException(ValidationException::class);

        $service->submitDoctorSave($game, $doctor, $town);
    }

    public function test_doctor_cannot_save_eliminated_player(): void
    {
        [$game, $doctor, $town] = $this->createTestGame();

        $town->update(['is_alive' => false]);

        $service = new NightActionService();

        $this->expectException(ValidationException::class);

        $service->submitDoctorSave($game, $doctor, $town);
    }

    public function test_doctor_cannot_act_during_day(): void
    {
        [$game, $doctor, $town] = $this->createTestGame(
            phase: 'day'
        );

        $service = new NightActionService();

        $this->expectException(ValidationException::class);

        $service->submitDoctorSave($game, $doctor, $town);
    }
}
