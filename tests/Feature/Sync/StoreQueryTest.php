<?php

namespace Tests\Feature\Sync;

use App\Models\Job;
use App\Models\TempSyncLogs;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Monolog\Handler\TestHandler;
use Tests\Support\BuildsDomain;
use Tests\Support\BuildsSyncStatements;
use Tests\TestCase;

class StoreQueryTest extends TestCase
{
    use BuildsDomain, BuildsSyncStatements, RefreshDatabase;

    private User $inspector;

    private Job $job;

    protected function setUp(): void
    {
        parent::setUp();

        foreach ([1, 25] as $status) {
            $this->row('job_statuses', ['id' => $status, 'description' => "Status {$status}"]);
        }
        $this->inspector = $this->makeInspector();
        $piId = (int) DB::table('property_inspectors')->where('user_id', $this->inspector->id)->value('id');
        $this->job = $this->makeJob(25, 'NC', ['property_inspector_id' => $piId, 'job_number' => 'AES001-01', 'max_noshow' => 0]);
        $this->actingAs($this->inspector, 'sanctum');
    }

    public function test_change_is_applied_at_once_and_the_text_is_not_kept(): void
    {
        $this->send($this->noShow())->assertOk();

        $this->assertSame(1, (int) $this->job->fresh()->max_noshow);
        $this->assertDatabaseHas('temp_sync_logs', ['user_id' => $this->inspector->id, 'status' => 'applied', 'sql_query' => '']);
    }

    public function test_repeat_within_a_day_changes_nothing(): void
    {
        $this->send($this->noShow())->assertOk();
        $this->send($this->noShow())->assertOk();
        $this->assertSame(1, (int) $this->job->fresh()->max_noshow);

        $this->travel(25)->hours();
        $this->send($this->noShow())->assertOk();
        $this->assertSame(2, (int) $this->job->fresh()->max_noshow);
    }

    public function test_anything_else_is_held_and_never_run(): void
    {
        config(['logging.channels.security' => ['driver' => 'monolog', 'handler' => TestHandler::class]]);
        Log::forgetChannel('security');

        $this->send('DROP TABLE users')->assertOk();

        $this->assertTrue(Schema::hasTable('users'));
        $this->assertDatabaseHas('temp_sync_logs', ['status' => 'held', 'sql_query' => 'DROP TABLE users']);
        $record = Log::channel('security')->getLogger()->getHandlers()[0]->getRecords()[0];
        $this->assertSame($this->inspector->id, $record->context['user_id']);
        $this->assertStringNotContainsString('DROP', json_encode($record->context));
    }

    public function test_database_error_asks_the_phone_to_retry_and_records_nothing(): void
    {
        // booking_notes is NOT NULL.
        $sql = $this->appSql(self::SQL_BOOKING, ['AES001', 'Booked', $this->inspector->id, $this->job->property_inspector_id, '2026-01-01 10:00:00', null, '2026-01-01 10:00:00', '2026-01-01 10:00:00']);

        $this->send($sql)->assertStatus(500);

        $this->assertSame(0, DB::table('temp_sync_logs')->count());
    }

    public function test_photo_ahead_of_its_survey_is_retried(): void
    {
        $sql = $this->appSql(self::SQL_PHOTO, [(string) Str::uuid(), (string) Str::uuid(), 'a.jpg', 'f', 0, 'x', 'x', null]);

        $this->send($sql)->assertStatus(503);

        $this->assertSame(0, DB::table('temp_sync_logs')->count());
    }

    public function test_photos_of_a_held_survey_are_held_too(): void
    {
        $survey = (string) Str::uuid();
        $photo = (string) Str::uuid();
        $this->send($this->appSql(self::SQL_SURVEY, [$survey, 0, '10:00:00', '0,0', 'Compliant', 'ok', 0, 0, 1, 1, null, null, 'x', 'x']))->assertOk();

        $this->send($this->appSql(self::SQL_PHOTO, [$photo, $survey, 'a.jpg', 'f', 0, 'x', 'x', null]))->assertOk();
        $this->send($this->appSql(self::SQL_PHOTO_STATUS, [1, $photo]))->assertOk();

        $this->assertSame(['held', 'held', 'held'], DB::table('temp_sync_logs')->pluck('status')->all());
    }

    public function test_overlapping_request_from_the_same_user_waits(): void
    {
        config(['sync.lock_wait_seconds' => 0]);
        Cache::lock('sync:'.$this->inspector->id, 30)->get();

        $this->send($this->noShow())->assertStatus(503);

        $this->assertSame(0, (int) $this->job->fresh()->max_noshow);
    }

    public function test_only_inspectors_may_sync(): void
    {
        $this->actingAs($this->makeUser(), 'sanctum');

        $this->send($this->noShow())->assertStatus(403);
    }

    public function test_phones_are_not_sent_other_peoples_statements(): void
    {
        $this->send('DROP TABLE users');

        $this->postJson('/api/fetch-data', ['table' => 'temp_sync_logs', 'property_inspector_id' => 1])
            ->assertOk()
            ->assertExactJson([]);
    }

    public function test_old_applied_records_are_pruned_and_held_ones_stay(): void
    {
        $this->send($this->noShow());
        $this->send('DROP TABLE users');
        $this->travel(31)->days();
        $this->send($this->appSql(self::SQL_JOB_STATUS, [1, 'x', '%AES001%']));

        $this->artisan('model:prune', ['--model' => TempSyncLogs::class]);

        $this->assertSame(['applied', 'held'], DB::table('temp_sync_logs')->pluck('status')->sort()->values()->all());
    }

    public function test_no_statement_is_executed_from_text(): void
    {
        $offenders = [];
        foreach (File::allFiles(app_path()) as $file) {
            if (preg_match('/DB::(statement|unprepared)\s*\(/', $file->getContents())) {
                $offenders[] = $file->getRelativePathname();
            }
        }

        $this->assertSame([], $offenders);
    }

    private function noShow(): string
    {
        return $this->appSql(self::SQL_NO_SHOW, ['1', '2026-01-01 10:00:00', '%AES001%']);
    }

    private function send(string $query): TestResponse
    {
        return $this->postJson('/api/store-query', ['query' => $query]);
    }
}
