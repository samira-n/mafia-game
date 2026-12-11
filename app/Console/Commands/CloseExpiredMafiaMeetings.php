<?php

namespace App\Console\Commands;

use App\Models\MafiaMeeting;
use App\Services\MafiaMeetingService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('mafia:close-expired-meetings')]
#[Description('Close expired mafia meetings')]
class CloseExpiredMafiaMeetings extends Command
{
    /**
     * Execute the console command.
     */
    public function handle(MafiaMeetingService $mafiaMeetingService): int
    {
        // Находим открытые совещания, время которых истекло.
        $meetings = MafiaMeeting::query()
            ->where('status', 'open')
            ->where('deadline_at', '<=', now())
            ->get();

        $closedCount = 0;

        foreach ($meetings as $meeting) {
            $mafiaMeetingService->closeExpiredMeeting($meeting);

            $closedCount++;
        }

        $this->info("Завершено совещаний: {$closedCount}");

        return self::SUCCESS;
    }
}
