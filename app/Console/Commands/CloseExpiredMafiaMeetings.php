<?php

namespace App\Console\Commands;

use App\Models\MafiaMeeting;
use App\Services\MafiaMeetingService;
use App\Services\NightTurnService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('mafia:close-expired-meetings')]
#[Description('Close expired mafia meetings')]
class CloseExpiredMafiaMeetings extends Command
{
    public function handle(
        MafiaMeetingService $mafiaMeetingService,
        NightTurnService $nightTurnService
    ): int {
        // Находим открытые совещания, время которых истекло.
        $meetings = MafiaMeeting::query()
            ->where('status', 'open')
            ->where('deadline_at', '<=', now())
            ->get();

        $closedCount = 0;

        foreach ($meetings as $meeting) {
            // Закрываем просроченное совещание.
            $meeting = $mafiaMeetingService->closeExpiredMeeting($meeting);

            if ($meeting->status !== 'completed') {
                continue;
            }

            $closedCount++;

            // Передаём ход следующей роли.
            $nightTurnService->afterMafiaMeeting($meeting->game);
        }

        $this->info("Завершено совещаний: {$closedCount}");

        return self::SUCCESS;
    }
}
