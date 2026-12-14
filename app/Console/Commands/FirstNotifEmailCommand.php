<?php

namespace App\Console\Commands;

use App\Enums\EmailKind;

class FirstNotifEmailCommand extends NoticeEmailCommand
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'app:first-notif-email-command';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Send first notification email for jobs that are due today and have no remediations';

    protected function kind(): EmailKind
    {
        return EmailKind::FirstNotice;
    }

    protected function daysAfter(): array
    {
        return ['Cat1' => 1, 'NC' => 7];
    }
}
