<?php

namespace Tests\Feature\Email;

use App\Enums\EmailKind;
use App\Exceptions\EmailSendFailed;
use App\Jobs\SendDispatchedEmail;
use App\Models\EmailDispatch;
use App\Models\Job;
use App\Services\MailService;
use App\Services\RemediationEmailComposer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\BuildsDomain;
use Tests\TestCase;

class SendDispatchedEmailTest extends TestCase
{
    use BuildsDomain, RefreshDatabase;

    public function test_sends_once_when_run_twice(): void
    {
        $dispatch = $this->dispatchFor(EmailKind::ResultFailed, $this->makeJob(16));

        $this->run_($dispatch);
        $this->run_($dispatch);

        $this->assertCount(1, $this->sent());
        $this->assertSame('sent', $dispatch->refresh()->status);
        $this->assertNotNull($dispatch->sent_at);
    }

    public function test_subject_and_link_match_current_emails(): void
    {
        config(['app.url' => 'https://eco.example.test']);
        $expected = [
            [EmailKind::ResultFailed, 'NC - Subject 3', true],
            [EmailKind::ResultPassed, 'Passed - Subject 6', true],
            [EmailKind::FirstNotice, 'Subject 4', false],
            [EmailKind::SecondNotice, 'Subject 5', false],
        ];

        foreach ($expected as [$kind, $subject, $anchored]) {
            $this->run_($this->dispatchFor($kind, $this->makeJob(16)));
            $email = $this->sent()->last()->getOriginalMessage();

            $this->assertSame($subject, $email->getSubject(), $kind->value);
            $this->assertStringContainsString('Ian Installer', $email->getHtmlBody());
            $this->assertSame($anchored, str_contains($email->getHtmlBody(), '<a href="https://eco.example.test">'), $kind->value);
            $this->assertStringContainsString('https://eco.example.test', $email->getHtmlBody());
        }
    }

    public function test_fresh_sending_claim_is_left_alone(): void
    {
        $dispatch = $this->dispatchFor(EmailKind::ResultFailed, $this->makeJob(16), ['status' => 'sending', 'claimed_at' => now()]);

        $this->run_($dispatch);

        $this->assertCount(0, $this->sent());
    }

    public function test_stale_sending_claim_is_taken_over(): void
    {
        $dispatch = $this->dispatchFor(EmailKind::ResultFailed, $this->makeJob(16), ['status' => 'sending', 'claimed_at' => now()->subMinutes(11)]);

        $this->run_($dispatch);

        $this->assertCount(1, $this->sent());
    }

    public function test_transport_failure_returns_row_to_pending(): void
    {
        $this->freezeSecond();
        $dispatch = $this->dispatchFor(EmailKind::ResultFailed, $this->makeJob(16));
        $this->mock(MailService::class)->shouldReceive('sendEmail')->andThrow(new \RuntimeException('postmark down'));

        try {
            $this->run_($dispatch);
            $this->fail('The exception should reach the queue so it retries.');
        } catch (\RuntimeException $e) {
            // The worker logs this message, so it must not carry the provider's text.
            $this->assertStringNotContainsString('postmark down', $e->getMessage());
            $this->assertNull($e->getPrevious());
        }

        $dispatch->refresh();
        $this->assertSame('pending', $dispatch->status);
        $this->assertSame(1, $dispatch->attempts);
        $this->assertTrue($dispatch->available_at->equalTo(now()->addSeconds(60)));
        $this->assertSame('postmark down', $dispatch->last_error);
    }

    public function test_error_before_sending_counts_as_an_attempt(): void
    {
        $dispatch = $this->dispatchFor(EmailKind::ResultFailed, $this->makeJob(16));
        $this->mock(RemediationEmailComposer::class)->shouldReceive('compose')->andThrow(new \TypeError('bad data'));

        try {
            $this->run_($dispatch);
            $this->fail('The error should reach the queue so it retries.');
        } catch (\RuntimeException $e) {
        }

        $dispatch->refresh();
        $this->assertSame('pending', $dispatch->status);
        $this->assertSame(1, $dispatch->attempts);
        $this->assertSame('bad data', $dispatch->last_error);
    }

    public function test_final_failure_keeps_the_real_error(): void
    {
        $dispatch = $this->dispatchFor(EmailKind::ResultFailed, $this->makeJob(16), ['last_error' => 'postmark down']);

        (new SendDispatchedEmail($dispatch->id))->failed(new EmailSendFailed('Email dispatch 1 failed'));

        $this->assertSame('failed', $dispatch->refresh()->status);
        $this->assertSame('postmark down', $dispatch->last_error);
    }

    public function test_failed_marks_row(): void
    {
        $dispatch = $this->dispatchFor(EmailKind::ResultFailed, $this->makeJob(16));

        (new SendDispatchedEmail($dispatch->id))->failed(new \RuntimeException('gave up'));

        $this->assertSame('failed', $dispatch->refresh()->status);
        $this->assertSame('gave up', $dispatch->last_error);
    }

    public function test_blank_installer_email_fails_permanently(): void
    {
        $job = $this->makeJob(16);
        DB::table('users')->where('id', $job->installer->user_id)->update(['email' => '']);
        $dispatch = $this->dispatchFor(EmailKind::ResultFailed, $job);

        $this->run_($dispatch);

        $this->assertSame('failed', $dispatch->refresh()->status);
        $this->assertCount(0, $this->sent());
    }

    public function test_notice_skipped_after_remediation(): void
    {
        $job = $this->makeJob(16);
        $this->logRemediation($job);
        $dispatch = $this->dispatchFor(EmailKind::FirstNotice, $job);

        $this->run_($dispatch);

        $this->assertSame('sent', $dispatch->refresh()->status);
        $this->assertSame('skipped: remediation logged', $dispatch->last_error);
        $this->assertCount(0, $this->sent());
    }

    private function dispatchFor(EmailKind $kind, Job $job, array $attrs = []): EmailDispatch
    {
        $dataId = ['result_failed' => 3, 'result_passed' => 6, 'first_notice' => 4, 'second_notice' => 5][$kind->value];
        $this->makeTemplate($dataId, str_contains($kind->value, 'notice') ? 'nc' : null);

        return EmailDispatch::findOrFail(DB::table('email_dispatches')->insertGetId($attrs + [
            'job_id' => $job->id,
            'kind' => $kind->value,
            'dedupe_key' => $kind->value.':'.$job->id,
            'status' => 'pending',
            'available_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]));
    }

    private function run_(EmailDispatch $dispatch): void
    {
        (new SendDispatchedEmail($dispatch->id))->handle(app(RemediationEmailComposer::class), app(MailService::class));
    }

    private function sent()
    {
        return app('mailer')->getSymfonyTransport()->messages();
    }
}
