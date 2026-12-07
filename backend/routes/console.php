<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Runs via the www-data cron "schedule:run" (/etc/cron.d/whatsapp-bot-scheduler in prod)
Schedule::command('sanctum:prune-expired --hours=24')->dailyAt('03:40');
