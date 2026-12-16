<?php

use App\Models\TempSyncLogs;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::command('app:send-queued-sms-command')->everyThirtySeconds()->withoutOverlapping(10)->onOneServer();
Schedule::command('app:first-notif-email-command')->dailyAt('00:00')->withoutOverlapping(10)->onOneServer();
Schedule::command('app:second-notif-email-command')->dailyAt('00:00')->withoutOverlapping(10)->onOneServer();
Schedule::command('model:prune', ['--model' => TempSyncLogs::class])->daily()->onOneServer();
Schedule::command('app:billing-report-command')->monthlyOn('1', '08:00');

