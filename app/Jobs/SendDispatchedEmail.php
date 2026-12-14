<?php

namespace App\Jobs;

use App\Exceptions\EmailSendFailed;
use App\Exceptions\MissingEmailData;
use App\Models\EmailDispatch;
use App\Models\Job;
use App\Services\MailService;
use App\Services\RemediationEmailComposer;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Sends one email_dispatches row. Safe to run twice: the row is claimed with a
 * conditional update. Delivery is at least once if the process dies between the
 * provider accepting the mail and the row being marked sent.
 */
class SendDispatchedEmail implements ShouldQueue
{
    use Queueable;

    public const STALE_CLAIM_MINUTES = 10;

    public int $tries = 5;

    public int $timeout = 60;

    public function __construct(public int $dispatchId) {}

    /**
     * @return array<int, int>
     */
    public function backoff(): array
    {
        return [60, 300, 900, 3600];
    }

    public function handle(RemediationEmailComposer $composer, MailService $mail): void
    {
        if (! $this->claim()) {
            return;
        }

        $dispatch = EmailDispatch::findOrFail($this->dispatchId);

        // Anything that goes wrong after the claim must release the row,
        // otherwise it stays claimed and never counts towards failing.
        try {
            $this->deliver($dispatch, $composer, $mail);
        } catch (\Throwable $e) {
            $this->release($dispatch, $e);

            // No previous exception: the worker would log its message.
            throw new EmailSendFailed("Email dispatch {$dispatch->id} failed: ".$e::class);
        }
    }

    private function deliver(EmailDispatch $dispatch, RemediationEmailComposer $composer, MailService $mail): void
    {
        $job = Job::find($dispatch->job_id);

        if ($job === null) {
            $this->markFailed($dispatch, 'Missing: job');

            return;
        }

        if ($dispatch->kind->isNotice() && $job->remediation()->exists()) {
            $dispatch->update(['status' => 'sent', 'last_error' => 'skipped: remediation logged']);

            return;
        }

        try {
            $email = $composer->compose($dispatch->kind, $job);
        } catch (MissingEmailData $e) {
            $this->markFailed($dispatch, $e->getMessage());

            return;
        }

        $mail->sendEmail($email->subject, $email->template, $email->to, $email->data, true);

        $dispatch->update(['status' => 'sent', 'sent_at' => now(), 'last_error' => null]);
    }

    private function release(EmailDispatch $dispatch, \Throwable $e): void
    {
        $attempts = $dispatch->attempts + 1;
        $backoff = $this->backoff();

        $dispatch->update([
            'status' => 'pending',
            'attempts' => $attempts,
            'available_at' => now()->addSeconds($backoff[min($attempts, count($backoff)) - 1]),
            'last_error' => Str::limit($e->getMessage(), 500),
        ]);
    }

    public function failed(\Throwable $e): void
    {
        $dispatch = EmailDispatch::find($this->dispatchId);

        if ($dispatch !== null && $dispatch->status !== 'sent') {
            // The stored error is more useful than the sanitised wrapper.
            $error = $e instanceof EmailSendFailed && filled($dispatch->last_error) ? $dispatch->last_error : $e->getMessage();

            $this->markFailed($dispatch, $error);
        }
    }

    private function claim(): bool
    {
        return EmailDispatch::whereKey($this->dispatchId)
            ->where(function ($query) {
                $query->where('status', 'pending')
                    ->orWhere(function ($stale) {
                        $stale->where('status', 'sending')
                            ->where('claimed_at', '<', now()->subMinutes(self::STALE_CLAIM_MINUTES));
                    });
            })
            ->update(['status' => 'sending', 'claimed_at' => now()]) === 1;
    }

    private function markFailed(EmailDispatch $dispatch, string $error): void
    {
        $dispatch->update(['status' => 'failed', 'last_error' => Str::limit($error, 500)]);

        // The error text can contain an address, so it stays in the table only.
        Log::error('Email dispatch failed', [
            'dispatch_id' => $dispatch->id,
            'job_id' => $dispatch->job_id,
            'kind' => $dispatch->kind->value,
            'attempts' => $dispatch->attempts,
        ]);
    }
}
