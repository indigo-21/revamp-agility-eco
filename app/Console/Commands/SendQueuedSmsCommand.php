<?php

namespace App\Console\Commands;

use App\Enums\EmailKind;
use App\Jobs\SendDispatchedEmail;
use App\Models\QueuedSms;
use App\Services\EmailDispatcher;
use App\Services\RemediationEmailComposer;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class SendQueuedSmsCommand extends Command
{
    private const GIVE_UP_AFTER_DAYS = 30;

    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'app:send-queued-sms-command';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Queue the result emails for surveyed jobs';

    /** @var array<string, bool> */
    private array $hasTemplate = [];

    /**
     * Execute the console command.
     */
    public function handle(EmailDispatcher $dispatcher, RemediationEmailComposer $composer)
    {
        QueuedSms::query()
            ->where('is_sent', 0)
            ->whereNull('deleted_at')
            ->with('job')
            ->chunkById(200, function ($rows) use ($dispatcher, $composer) {
                foreach ($rows as $row) {
                    $this->handOff($row, $dispatcher, $composer);
                }
            });

        $dispatcher->sweep();
    }

    private function handOff(QueuedSms $row, EmailDispatcher $dispatcher, RemediationEmailComposer $composer): void
    {
        $job = $row->job;

        if ($job === null) {
            $this->markHandled($row, 'job deleted or missing');

            return;
        }

        $kind = match ((int) $job->job_status_id) {
            16 => EmailKind::ResultFailed,
            3 => EmailKind::ResultPassed,
            default => null,
        };

        if ($kind === null) {
            if ($row->created_at?->lt(now()->subDays(self::GIVE_UP_AFTER_DAYS))) {
                $this->markHandled($row, 'job never reached a result status');
            }

            return;
        }

        // No template yet: leave the row so it goes out once one is added.
        $this->hasTemplate[$kind->value] ??= $composer->templateFor($kind, $job) !== null;

        if (! $this->hasTemplate[$kind->value]) {
            return;
        }

        // A replayed app insert repeats created_at; a later inspection does not.
        $stamp = $row->created_at?->format('YmdHis') ?? "row{$row->id}";

        $dispatchId = DB::transaction(function () use ($row, $job, $kind, $stamp, $dispatcher) {
            $id = $dispatcher->record($job->id, $kind, "{$kind->value}:{$job->id}:{$stamp}");
            $row->forceFill(['is_sent' => 1])->save();

            return $id;
        }, 3);

        if ($dispatchId !== null) {
            SendDispatchedEmail::dispatch($dispatchId);
        }
    }

    private function markHandled(QueuedSms $row, string $reason): void
    {
        $row->forceFill(['is_sent' => 1])->save();

        Log::warning('Queued email dropped', ['queued_sms_id' => $row->id, 'job_id' => $row->job_id, 'reason' => $reason]);
    }
}
