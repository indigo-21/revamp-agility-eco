<?php

namespace Tests\Feature\Email;

use App\Jobs\SendDispatchedEmail;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Support\BuildsDomain;
use Tests\TestCase;

class QueuedResultEmailsTest extends TestCase
{
    use BuildsDomain, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        Model::preventLazyLoading();
    }

    protected function tearDown(): void
    {
        Model::preventLazyLoading(false);
        parent::tearDown();
    }

    public function test_failed_and_passed_rows_are_recorded_and_queued(): void
    {
        $this->templates();
        $failed = $this->queueResultRow($this->job(16));
        $passed = $this->queueResultRow($this->job(3));

        $this->runCommand();

        $this->assertSame(['result_failed', 'result_passed'], DB::table('email_dispatches')->orderBy('id')->pluck('kind')->all());
        $this->assertSame([1, 1], [$this->isSent($failed), $this->isSent($passed)]);
        Queue::assertPushed(SendDispatchedEmail::class, 2);
    }

    public function test_replayed_rows_collapse_but_later_inspections_do_not(): void
    {
        $this->templates();
        $job = $this->job(16);
        $at = now()->subHour()->startOfSecond();
        $this->queueResultRow($job, $at);
        $this->queueResultRow($job, $at);

        $this->runCommand();
        $this->runCommand();
        $this->assertSame(1, DB::table('email_dispatches')->count());

        $this->queueResultRow($job, now());
        $this->runCommand();
        $this->assertSame(2, DB::table('email_dispatches')->count());
    }

    public function test_other_statuses_wait_then_expire(): void
    {
        $this->templates();
        $young = $this->queueResultRow($this->job(1), now()->subDay());
        $old = $this->queueResultRow($this->job(1), now()->subDays(31));

        $this->runCommand();

        $this->assertSame([0, 1], [$this->isSent($young), $this->isSent($old)]);
        $this->assertSame(0, DB::table('email_dispatches')->count());
    }

    public function test_row_waits_while_template_is_missing(): void
    {
        $row = $this->queueResultRow($this->job(16));

        $this->runCommand();

        $this->assertSame(0, $this->isSent($row));
    }

    public function test_soft_deleted_job_does_not_block_others(): void
    {
        $this->templates();
        $gone = $this->job(16);
        $goneRow = $this->queueResultRow($gone);
        $gone->delete();
        $good = $this->queueResultRow($this->job(16));

        $this->runCommand();

        $this->assertSame([1, 1], [$this->isSent($goneRow), $this->isSent($good)]);
        $this->assertSame(1, DB::table('email_dispatches')->count());
    }

    public function test_deleted_rows_are_ignored(): void
    {
        $this->templates();
        $row = $this->queueResultRow($this->job(16));
        DB::table('queued_sms')->where('id', $row)->update(['deleted_at' => now()]);

        $this->runCommand();

        $this->assertSame(0, DB::table('email_dispatches')->count());
    }

    public function test_sweep_requeues_only_overdue_rows_once(): void
    {
        $job = $this->job(16);
        foreach (['overdue' => now()->subMinutes(16), 'backing-off' => now()->addHour()] as $key => $availableAt) {
            DB::table('email_dispatches')->insert([
                'job_id' => $job->id, 'kind' => 'result_failed', 'dedupe_key' => $key,
                'status' => 'pending', 'available_at' => $availableAt,
            ]);
        }

        $this->runCommand();
        $this->runCommand();

        Queue::assertPushed(SendDispatchedEmail::class, 1);
    }

    /** Jobs are built with lazy loading allowed; only the command is strict. */
    private function job(int $statusId)
    {
        return $this->makeJob($statusId);
    }

    private function templates(): void
    {
        $this->makeTemplate(3);
        $this->makeTemplate(6);
    }

    private function runCommand(): void
    {
        $this->artisan('app:send-queued-sms-command')->assertSuccessful();
    }

    private function isSent(int $rowId): int
    {
        return (int) DB::table('queued_sms')->where('id', $rowId)->value('is_sent');
    }
}
