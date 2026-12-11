<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::command('players:check-connections')
    ->everyMinute()
    ->withoutOverlapping();

Schedule::command('mafia:close-expired-meetings')
    ->everyMinute()
    ->withoutOverlapping();
