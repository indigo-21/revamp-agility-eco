<?php

namespace Tests\Feature\Email;

use App\Jobs\SendDispatchedEmail;
use App\Models\Job;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\BuildsDomain;
use Tests\TestCase;

class NoticeEmailsTest extends TestCase
{
    use BuildsDomain, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        foreach ([4, 5] as $dataId) {
            $this->makeTemplate($dataId, 'cat1');
            $this->makeTemplate($dataId, 'nc');
        }
    }

    protected function tearDown(): void
    {
        Model::preventLazyLoading(false);
        parent::tearDown();
    }

    public static function schedule(): array
    {
        return [
            'first cat1' => ['app:first-notif-email-command', 'first_notice', 'Cat1', 1],
            'first nc' => ['app:first-notif-email-command', 'first_notice', 'NC', 7],
            'second cat1' => ['app:second-notif-email-command', 'second_notice', 'Cat1', 7],
            'second nc' => ['app:second-notif-email-command', 'second_notice', 'NC', 30],
        ];
    }

    #[DataProvider('schedule')]
    public function test_notice_is_recorded_once_on_its_due_day(string $command, string $kind, string $type, int $days): void
    {
        $due = $this->completed($type, $days);
        $this->completed($type, $days - 1);
        $this->completed($type, $days + 1);

        $this->runStrict($command);
        $this->runStrict($command);

        $this->assertSame(
            [["{$kind}:{$due->id}", $kind]],
            DB::table('email_dispatches')->get()->map(fn ($r) => [$r->dedupe_key, $r->kind])->all()
        );
        Queue::assertPushed(SendDispatchedEmail::class, 1);
    }

    public function test_ineligible_jobs_get_nothing(): void
    {
        $remediated = $this->completed('NC', 7);
        $this->logRemediation($remediated);
        $this->completeJob($this->makeJob(3, 'NC'), now()->subDays(7));
        $this->makeJob(16, 'NC');

        $this->runStrict('app:first-notif-email-command');

        $this->assertSame(0, DB::table('email_dispatches')->count());
    }

    private function completed(string $type, int $daysAgo): Job
    {
        $job = $this->makeJob(16, $type);
        $this->completeJob($job, now()->subDays($daysAgo));

        return $job;
    }

    private function runStrict(string $command): void
    {
        Model::preventLazyLoading();
        $this->artisan($command)->assertSuccessful();
        Model::preventLazyLoading(false);
    }
}
