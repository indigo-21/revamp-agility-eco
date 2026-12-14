<?php

namespace App\Providers;

use Illuminate\Auth\Events\Failed;
use Illuminate\Auth\Events\Lockout;
use Illuminate\Console\Events\ScheduledTaskFailed;
use Illuminate\Console\Events\ScheduledTaskFinished;
use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\ServiceProvider;

class LoggingServiceProvider extends ServiceProvider
{
    /** @var array<string, true> */
    private array $reportedLazyLoads = [];

    public function boot(): void
    {
        $this->logSlowQueries();
        $this->logFailures();
        $this->logSecurityEvents();
        $this->logLazyLoading();
    }

    private function logSlowQueries(): void
    {
        DB::listen(function (QueryExecuted $query) {
            if ($query->time < config('observability.slow_query_ms')) {
                return;
            }

            Log::channel('slow_queries')->warning('Slow query', [
                'sql' => $this->withoutLiterals($query->sql),
                'ms' => $query->time,
                ...$this->origin(),
            ]);
        });

        DB::whenQueryingForLongerThan(config('observability.slow_request_db_ms'), function (Connection $connection) {
            Log::channel('slow_queries')->warning('Slow database time', [
                'ms' => $connection->totalQueryDuration(),
                ...$this->origin(),
            ]);
        });
    }

    private function logFailures(): void
    {
        // Class names only: exception messages can hold addresses and numbers.
        Event::listen(JobFailed::class, fn (JobFailed $event) => Log::channel('jobs')->error('Queue job failed', [
            'job' => $event->job->resolveName(),
            'exception' => $event->exception::class,
        ]));

        Event::listen(ScheduledTaskFailed::class, fn (ScheduledTaskFailed $event) => Log::channel('jobs')->error('Scheduled command failed', [
            'command' => $event->task->command,
            'exception' => $event->exception::class,
        ]));

        // A command that exits non-zero "finishes"; no failure event is fired for it.
        Event::listen(ScheduledTaskFinished::class, function (ScheduledTaskFinished $event) {
            if ((int) $event->task->exitCode !== 0) {
                Log::channel('jobs')->error('Scheduled command failed', [
                    'command' => $event->task->command,
                    'exit_code' => $event->task->exitCode,
                ]);
            }
        });
    }

    private function logSecurityEvents(): void
    {
        Event::listen(Failed::class, fn (Failed $event) => Log::channel('security')->warning('Login failed', [
            'user_id' => $event->user?->getAuthIdentifier(),
            'ip' => request()->ip(),
        ]));

        Event::listen(Lockout::class, fn (Lockout $event) => Log::channel('security')->warning('Login locked out', [
            'ip' => $event->request->ip(),
        ]));
    }

    private function logLazyLoading(): void
    {
        // Reported, never thrown: an N+1 must not break a page for a user.
        Model::preventLazyLoading();
        Model::handleLazyLoadingViolationUsing(function (Model $model, string $relation) {
            $key = $model::class.'::'.$relation;

            if (isset($this->reportedLazyLoads[$key])) {
                return;
            }

            $this->reportedLazyLoads[$key] = true;
            Log::warning('Lazy loading', ['relation' => $key, 'route' => $this->origin()['route']]);
        });
    }

    /** Raw statements carry their values inside the SQL, so strip quoted text. */
    private function withoutLiterals(string $sql): string
    {
        return preg_replace(['/\'(?:[^\'\\\\]++|\\\\.|\'\')*+\'/s', '/"(?:[^"\\\\]++|\\\\.|"")*+"/s'], "'?'", $sql)
            ?? '[unreadable sql]';
    }

    /** @return array{route: ?string, user_id: int|string|null} */
    private function origin(): array
    {
        return [
            'route' => request()->route()?->uri(),
            // hasUser() does not query, so the query listener cannot recurse.
            'user_id' => Auth::hasUser() ? Auth::id() : null,
        ];
    }
}
