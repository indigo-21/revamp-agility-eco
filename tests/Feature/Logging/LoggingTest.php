<?php

namespace Tests\Feature\Logging;

use App\Models\Job;
use App\Providers\LoggingServiceProvider;
use Illuminate\Console\Events\ScheduledTaskFailed;
use Illuminate\Console\Events\ScheduledTaskFinished;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Queue\Job as QueueJob;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Monolog\Handler\TestHandler;
use Monolog\LogRecord;
use Tests\Support\BuildsDomain;
use Tests\TestCase;

class LoggingTest extends TestCase
{
    use BuildsDomain, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['slow_queries', 'jobs', 'security', 'capture'] as $channel) {
            config(["logging.channels.{$channel}" => ['driver' => 'monolog', 'handler' => TestHandler::class]]);
            Log::forgetChannel($channel);
        }
        config(['logging.default' => 'capture']);
    }

    public function test_response_carries_request_id(): void
    {
        $this->assertTrue(Str::isUuid($this->get('/up')->headers->get('X-Request-Id')));

        $junk = $this->get('/up', ['X-Request-Id' => "junk\nforged"])->headers->get('X-Request-Id');
        $this->assertTrue(Str::isUuid($junk));

        $own = (string) Str::uuid();
        $this->assertSame($own, $this->get('/up', ['X-Request-Id' => $own])->headers->get('X-Request-Id'));
    }

    public function test_slow_query_is_logged_without_bindings(): void
    {
        config(['observability.slow_query_ms' => 0]);

        DB::select('select ? as secret', ['07123456789']);
        DB::select("select 'jane@example.test' as raw_literal");

        $records = $this->records('slow_queries');
        $this->assertSame(['sql', 'ms', 'route', 'user_id'], array_keys($records[0]->context));
        $this->assertNull($records[0]->context['route']);
        $this->assertNull($records[0]->context['user_id']);
        $this->assertStringNotContainsString('07123456789', json_encode($records));
        $this->assertStringNotContainsString('jane@example.test', json_encode($records));
    }

    public function test_fast_query_is_not_logged(): void
    {
        DB::select('select 1');

        $this->assertSame([], $this->records('slow_queries'));
    }

    public function test_request_with_much_database_time_is_reported(): void
    {
        config(['observability.slow_request_db_ms' => 0]);
        $this->app->register(LoggingServiceProvider::class, true);

        DB::select('select 1');

        $this->assertContains('Slow database time', array_map(fn ($r) => $r->message, $this->records('slow_queries')));
    }

    public function test_failed_logins_go_to_security_without_the_email(): void
    {
        $inspector = $this->makeInspector();

        $this->postJson('/api/login-api', ['email' => 'nobody@example.test', 'password' => 'x'])->assertStatus(422);
        $this->postJson('/api/login-api', ['email' => $inspector->email, 'password' => 'wrong'])->assertStatus(422);

        $records = $this->records('security');
        $this->assertCount(2, $records);
        $this->assertSame($inspector->id, $records[1]->context['user_id']);
        $this->assertArrayHasKey('ip', $records[1]->context);
        $this->assertStringNotContainsString('example', json_encode($records));
    }

    public function test_rejected_code_goes_to_security_without_the_code(): void
    {
        $inspector = $this->makeInspector();

        $this->actingAs($inspector, 'sanctum')->postJson('/api/verify-otp', ['otp' => '123456'])->assertStatus(422);

        $records = $this->records('security');
        $this->assertCount(1, $records);
        $this->assertSame($inspector->id, $records[0]->context['user_id']);
        $this->assertStringNotContainsString('123456', json_encode($records[0]->context));
    }

    public function test_throttled_request_goes_to_security_once(): void
    {
        $inspector = $this->makeInspector();
        $this->actingAs($inspector, 'sanctum');

        foreach (range(1, 11) as $i) {
            $response = $this->postJson('/api/verify-otp', ['otp' => '123456']);
        }
        $response->assertStatus(429);

        $throttled = array_filter($this->records('security'), fn ($r) => $r->message === 'Rate limit hit');
        $this->assertCount(1, $throttled);
        $this->assertSame($inspector->id, array_values($throttled)[0]->context['user_id']);
    }

    public function test_failed_queue_job_goes_to_jobs(): void
    {
        $job = $this->createMock(QueueJob::class);
        $job->method('resolveName')->willReturn('App\\Jobs\\JobAllocationProcess');

        event(new JobFailed('database', $job, new \RuntimeException('jane@example.test')));

        $record = $this->records('jobs')[0];
        $this->assertSame('App\\Jobs\\JobAllocationProcess', $record->context['job']);
        $this->assertSame(\RuntimeException::class, $record->context['exception']);
        $this->assertStringNotContainsString('jane@', json_encode($record->context));
    }

    public function test_failed_scheduled_command_goes_to_jobs(): void
    {
        $task = app(Schedule::class)->command('app:send-queued-sms-command');

        event(new ScheduledTaskFailed($task, new \RuntimeException('boom')));

        $this->assertStringContainsString('app:send-queued-sms-command', $this->records('jobs')[0]->context['command']);
    }

    public function test_non_zero_exit_of_a_scheduled_command_goes_to_jobs(): void
    {
        $task = app(Schedule::class)->command('app:send-queued-sms-command');
        $task->exitCode = 0;
        event(new ScheduledTaskFinished($task, 1.0));
        $this->assertSame([], $this->records('jobs'));

        $task->exitCode = 1;
        event(new ScheduledTaskFinished($task, 1.0));

        $this->assertStringContainsString('app:send-queued-sms-command', $this->records('jobs')[0]->context['command']);
    }

    public function test_daily_logs_are_group_writable(): void
    {
        foreach (['daily', 'slow_queries', 'jobs', 'security'] as $channel) {
            $config = require base_path('config/logging.php');
            $this->assertSame(0664, $config['channels'][$channel]['permission'] ?? null, $channel);
        }
    }

    public function test_lazy_load_is_logged_once_not_thrown(): void
    {
        $this->makeJob(25);
        $this->makeJob(25, 'NC', ['cert_no' => 'OTHER', 'job_number' => 'OTHER-1']);

        Job::all()->each(fn (Job $job) => $job->property);

        $lazy = array_filter($this->records('capture'), fn ($r) => $r->message === 'Lazy loading');
        $this->assertCount(1, $lazy);
    }

    public function test_log_lines_carry_the_request_id(): void
    {
        $inspector = $this->makeInspector();

        $response = $this->actingAs($inspector, 'sanctum')->postJson('/api/verify-otp', ['otp' => '123456']);

        $this->assertSame($response->headers->get('X-Request-Id'), $this->records('security')[0]->extra['request_id']);
    }

    public function test_export_does_not_log_the_request(): void
    {
        $this->assertStringNotContainsString('Jobs CSV export params', file_get_contents(app_path('Http/Controllers/JobController.php')));
    }

    /** @return array<int, LogRecord> */
    private function records(string $channel): array
    {
        return Log::channel($channel)->getLogger()->getHandlers()[0]->getRecords();
    }
}
