<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// D-092: exported files are deleted 24 hours after they were written (run by the `scheduler` service)
Schedule::command('eora:exports:expire')->hourly()->withoutOverlapping();

// doc 43: an export whose queue message was lost (Redis restart, server restore) is queued again
Schedule::command('eora:exports:resume')->everyFiveMinutes()->withoutOverlapping();
Schedule::command('eora:imports:resume')->everyFiveMinutes()->withoutOverlapping();

// BR-INV-11: the balance projection is checked against the ledger every night (run by the `scheduler` service)
Schedule::command('eora:inventory:verify-balances')->dailyAt('02:30')->withoutOverlapping();

// doc 38 S-6: a released SPK the planner did not close is closed by the system 24 hours after its production day
Schedule::command('eora:spk:auto-close')->hourly()->withoutOverlapping();
