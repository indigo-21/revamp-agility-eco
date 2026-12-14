<?php

namespace App\Console\Commands;

use App\Enums\EmailKind;

class SecondNotifEmailCommand extends NoticeEmailCommand
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'app:second-notif-email-command';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Send second notification email for jobs that are due today and have no remediations';

    protected function kind(): EmailKind
    {
        return EmailKind::SecondNotice;
    }

    protected function daysAfter(): array
    {
        return ['Cat1' => 7, 'NC' => 30];
    }
}
