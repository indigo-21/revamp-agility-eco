<?php

namespace Tests\Feature\Email;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\BuildsDomain;
use Tests\TestCase;

class DeploySafetyTest extends TestCase
{
    use BuildsDomain, RefreshDatabase;

    public function test_only_old_unsent_rows_are_marked_handled(): void
    {
        $job = $this->makeJob(16);
        $old = $this->queueResultRow($job, now()->subDays(8));
        $recent = $this->queueResultRow($job, now()->subDays(6));

        (require database_path('migrations/2026_12_14_000000_mark_stale_queued_sms_as_handled.php'))->up();

        $this->assertSame(1, (int) DB::table('queued_sms')->where('id', $old)->value('is_sent'));
        $this->assertSame(0, (int) DB::table('queued_sms')->where('id', $recent)->value('is_sent'));
    }

    public function test_cut_off_runs_before_the_dispatch_table_exists(): void
    {
        // The new command cannot hand anything off until the table exists, so
        // ordering the cut-off first closes the window during migrate.
        $names = array_map('basename', glob(database_path('migrations/2026_12_14_*.php')));
        sort($names);

        $this->assertStringContainsString('mark_stale_queued_sms_as_handled', $names[0]);
    }

    public function test_email_commands_never_overlap(): void
    {
        $this->app->make(Kernel::class)->bootstrap();
        $events = collect($this->app->make(Schedule::class)->events());

        foreach (['app:send-queued-sms-command', 'app:first-notif-email-command', 'app:second-notif-email-command'] as $command) {
            $event = $events->first(fn ($event) => str_contains((string) $event->command, $command));

            $this->assertNotNull($event, $command);
            $this->assertTrue($event->withoutOverlapping, $command);
            $this->assertTrue($event->onOneServer, $command);
            // The default lock lasts a day: a killed run would silence the command until then.
            $this->assertSame(10, $event->expiresAt, $command);
        }
    }
}
