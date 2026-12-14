<?php

namespace App\Console\Commands;

use App\Enums\EmailKind;
use App\Jobs\SendDispatchedEmail;
use App\Models\Job;
use App\Services\EmailDispatcher;
use App\Services\RemediationEmailComposer;
use Illuminate\Console\Command;

/**
 * Records a remediation notice for each job whose earliest completion was
 * exactly N days ago and has no remediation logged.
 */
abstract class NoticeEmailCommand extends Command
{
    private const COMPLETED_STATUS = 16;

    abstract protected function kind(): EmailKind;

    /**
     * @return array<string, int> remediation type => days after completion
     */
    abstract protected function daysAfter(): array;

    public function handle(EmailDispatcher $dispatcher, RemediationEmailComposer $composer): void
    {
        $kind = $this->kind();
        $days = $this->daysAfter();
        $hasTemplate = [];
        $recorded = 0;

        Job::query()
            ->select(['id', 'job_remediation_type'])
            ->where('job_status_id', self::COMPLETED_STATUS)
            ->whereIn('job_remediation_type', array_keys($days))
            ->whereDoesntHave('remediation')
            ->with(['completedJobs' => fn ($query) => $query->select(['id', 'job_id', 'created_at'])->orderBy('created_at')])
            ->chunkById(200, function ($jobs) use ($kind, $days, $dispatcher, $composer, &$hasTemplate, &$recorded) {
                foreach ($jobs as $job) {
                    $type = $job->job_remediation_type;
                    $completedAt = $job->completedJobs->first()?->created_at;

                    // The database matches types case-insensitively; this does not.
                    if ($completedAt === null || ! isset($days[$type]) || ! $completedAt->copy()->addDays($days[$type])->isToday()) {
                        continue;
                    }

                    $hasTemplate[$type] ??= $composer->templateFor($kind, $job) !== null;

                    if (! $hasTemplate[$type]) {
                        continue;
                    }

                    $dispatchId = $dispatcher->record($job->id, $kind, "{$kind->value}:{$job->id}");

                    if ($dispatchId !== null) {
                        SendDispatchedEmail::dispatch($dispatchId);
                        $recorded++;
                    }
                }
            });

        $this->info("Queued {$recorded} {$kind->value} emails.");
    }
}
