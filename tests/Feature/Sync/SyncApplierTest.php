<?php

namespace Tests\Feature\Sync;

use App\Models\Job;
use App\Models\User;
use App\Services\Sync\NotReady;
use App\Services\Sync\StatementParser;
use App\Services\Sync\SyncApplier;
use App\Services\Sync\UnsupportedStatement;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\BuildsDomain;
use Tests\Support\BuildsSyncStatements;
use Tests\TestCase;

class SyncApplierTest extends TestCase
{
    use BuildsDomain, BuildsSyncStatements, RefreshDatabase;

    private const AT = '2026-01-02 10:00:00';

    private User $inspector;

    private int $piId;

    private Job $job;

    private int $setId;

    private int $questionId;

    protected function setUp(): void
    {
        parent::setUp();

        foreach ([1, 2, 3, 15, 16, 22, 23, 25] as $status) {
            $this->row('job_statuses', ['id' => $status, 'description' => "Status {$status}"]);
        }
        $this->row('invoice_statuses', ['id' => 2, 'name' => 'Pending']);
        $this->setId = $this->lookup('survey_question_sets', ['question_set' => 'Set'], ['question_revision' => '1', 'question_set_file' => 'set.csv']);
        $this->questionId = $this->lookup('survey_questions', ['survey_question_set_id' => $this->setId]);

        $this->inspector = $this->makeInspector();
        $this->piId = (int) DB::table('property_inspectors')->where('user_id', $this->inspector->id)->value('id');
        $this->job = $this->makeJob(25, 'NC', ['property_inspector_id' => $this->piId, 'job_number' => 'AES001-01', 'max_noshow' => 0]);
    }

    public function test_booking_and_every_job_update(): void
    {
        $this->apply(self::SQL_BOOKING, ['AES001', 'Booked', $this->inspector->id, $this->piId, self::AT, "it's", self::AT, self::AT]);
        $this->assertSame("it's", DB::table('bookings')->value('booking_notes'));

        $this->apply(self::SQL_SCHEDULE_JOB, [2, self::AT, '2026-02-01 09:00:00', '%AES001%']);
        $this->assertJob(['job_status_id' => 2, 'schedule_date' => '2026-02-01 09:00:00']);

        $this->apply(self::SQL_JOB_STATUS, [1, self::AT, '%AES001%']);
        $this->assertJob(['job_status_id' => 1, 'last_update' => self::AT]);

        $this->apply(self::SQL_NO_SHOW, ['1', self::AT, '%AES001%']);
        $this->assertJob(['max_noshow' => 1]);

        $this->apply(self::SQL_CLOSE_JOB, ['15', self::AT, self::AT, '%AES001%']);
        $this->assertJob(['job_status_id' => 15, 'close_date' => self::AT]);
    }

    public function test_completed_survey_photo_and_sms(): void
    {
        $survey = (string) Str::uuid();
        $photo = (string) Str::uuid();

        $this->apply(self::SQL_SURVEY, $this->surveyParams($survey, $this->job->id));
        $this->apply(self::SQL_PHOTO, [$photo, $survey, 'a.jpg', 'file:///a.jpg', 0, self::AT, self::AT, null]);
        $this->apply(self::SQL_PHOTO_STATUS, [1, $photo]);
        $this->apply(self::SQL_QUEUED_SMS, [$this->job->id, 0, self::AT, self::AT]);
        $this->apply(self::SQL_SURVEY_DONE, [16, 2, self::AT, null, 'NC', '2026-03-01 00:00:00', self::AT, $this->job->id]);

        $this->assertSame(1, (int) DB::table('completed_job_photos')->where('id', $photo)->value('status'));
        $this->assertSame(1, DB::table('queued_sms')->count());
        $this->assertJob(['job_status_id' => 16, 'job_remediation_type' => 'NC', 'close_date' => null]);
    }

    public function test_the_same_survey_and_photo_twice_is_harmless(): void
    {
        $survey = (string) Str::uuid();
        $photo = (string) Str::uuid();

        foreach ([1, 2] as $time) {
            $this->apply(self::SQL_SURVEY, $this->surveyParams($survey, $this->job->id));
            $this->apply(self::SQL_PHOTO, [$photo, $survey, 'a.jpg', 'f', 0, self::AT, self::AT, null]);
        }

        $this->assertSame([1, 1], [DB::table('completed_jobs')->count(), DB::table('completed_job_photos')->count()]);
    }

    public function test_another_inspectors_job_is_untouched(): void
    {
        $other = $this->makeInspector();
        $otherPi = (int) DB::table('property_inspectors')->where('user_id', $other->id)->value('id');
        $theirs = $this->makeJob(25, 'NC', ['property_inspector_id' => $otherPi, 'job_number' => 'AES002-01', 'max_noshow' => 0]);
        $survey = (string) Str::uuid();
        $photo = (string) Str::uuid();
        $this->apply(self::SQL_SURVEY, $this->surveyParams($survey, $theirs->id), $other);
        $this->apply(self::SQL_PHOTO, [$photo, $survey, 'a.jpg', 'f', 0, self::AT, self::AT, null], $other);

        $attempts = [
            [self::SQL_BOOKING, ['AES002', 'Booked', $this->inspector->id, $this->piId, self::AT, 'x', self::AT, self::AT]],
            [self::SQL_SCHEDULE_JOB, [2, self::AT, self::AT, '%AES002%']],
            [self::SQL_SURVEY_DONE, [3, 2, self::AT, self::AT, '', self::AT, self::AT, $theirs->id]],
            [self::SQL_SURVEY, $this->surveyParams((string) Str::uuid(), $theirs->id)],
            [self::SQL_SURVEY, $this->surveyParams($survey, $this->job->id)],
            [self::SQL_PHOTO, [(string) Str::uuid(), $survey, 'b.jpg', 'f', 0, self::AT, self::AT, null]],
            [self::SQL_PHOTO_STATUS, [1, $photo]],
            [self::SQL_QUEUED_SMS, [$theirs->id, 0, self::AT, self::AT]],
        ];

        foreach ($attempts as [$template, $params]) {
            $this->assertRejected($this->appSql($template, $params));
        }

        $this->assertSame(25, (int) $theirs->fresh()->job_status_id);
        $this->assertSame([0, 0, 1, 1], [
            DB::table('bookings')->count(), DB::table('queued_sms')->count(),
            DB::table('completed_jobs')->count(), DB::table('completed_job_photos')->count(),
        ]);
        $this->assertSame(0, (int) DB::table('completed_job_photos')->value('status'));
    }

    public function test_impersonation_and_values_the_app_cannot_send_are_rejected(): void
    {
        $booking = fn ($user, $pi) => $this->appSql(self::SQL_BOOKING, ['AES001', 'Booked', $user, $pi, self::AT, 'x', self::AT, self::AT]);
        $this->assertRejected($booking($this->inspector->id + 100, $this->piId));
        $this->assertRejected($booking($this->inspector->id, $this->piId + 100));

        $this->assertRejected('UPDATE users SET account_level_id = 1 WHERE id = '.$this->inspector->id);
        $this->assertRejected("INSERT INTO users (email) VALUES ('a@b.test')");
        $this->assertRejected("UPDATE jobs SET property_inspector_id = 1 WHERE job_number LIKE '%AES001%'");
        $this->assertRejected($this->appSql(self::SQL_JOB_STATUS, [22, self::AT, '%AES001%']));
        $this->assertRejected($this->appSql(self::SQL_SURVEY_DONE, [1, 2, self::AT, null, '', self::AT, self::AT, $this->job->id]));
        $this->assertRejected($this->appSql(self::SQL_SURVEY_DONE, [3, 2, self::AT, null, '', self::AT, self::AT, $this->job->id.'abc']));
        $this->assertRejected($this->appSql(self::SQL_QUEUED_SMS, [$this->job->id, 1, self::AT, self::AT]));
        $this->assertRejected($this->appSql(self::SQL_JOB_STATUS, [1, self::AT, '%%']));
        $this->assertJob(['job_status_id' => 25]);
    }

    public function test_only_the_exact_job_number_changes(): void
    {
        $longer = $this->makeJob(25, 'NC', ['property_inspector_id' => $this->piId, 'job_number' => 'AES0012-01']);

        $this->apply(self::SQL_JOB_STATUS, [1, self::AT, '%AES001%']);

        $this->assertSame(25, (int) $longer->fresh()->job_status_id);
    }

    public function test_a_change_reaches_every_measure_in_the_group(): void
    {
        $second = $this->makeJob(25, 'NC', ['property_inspector_id' => $this->piId, 'job_number' => 'AES001-02', 'max_noshow' => 0]);
        $closed = $this->makeJob(3, 'NC', ['property_inspector_id' => $this->piId, 'job_number' => 'AES001-03', 'max_noshow' => 0]);
        $someoneElses = $this->makeJob(25, 'NC', ['job_number' => 'AES001-04', 'max_noshow' => 0]);

        $this->apply(self::SQL_NO_SHOW, ['1', self::AT, '%AES001%']);

        $this->assertJob(['max_noshow' => 1, 'job_status_id' => 1]);
        $this->assertSame([1, 1], [(int) $second->fresh()->max_noshow, (int) $second->fresh()->job_status_id]);
        $this->assertSame(0, (int) $closed->fresh()->max_noshow);
        $this->assertSame(0, (int) $someoneElses->fresh()->max_noshow);
    }

    public function test_a_full_job_number_still_means_that_job_only(): void
    {
        $second = $this->makeJob(25, 'NC', ['property_inspector_id' => $this->piId, 'job_number' => 'AES001-02']);

        $this->apply(self::SQL_JOB_STATUS, [1, self::AT, '%AES001-01%']);

        $this->assertJob(['job_status_id' => 1]);
        $this->assertSame(25, (int) $second->fresh()->job_status_id);
    }

    public function test_wildcards_in_a_job_number_match_nothing(): void
    {
        $this->assertRejected($this->appSql(self::SQL_JOB_STATUS, [1, self::AT, '%AES_01%']));
        $this->assertRejected($this->appSql(self::SQL_JOB_STATUS, [1, self::AT, '%A%1%']));
    }

    public function test_survey_result_from_an_older_app_without_an_invoice_status(): void
    {
        $this->applySql("UPDATE jobs SET job_status_id = '3', last_update = 'x', job_remediation_type = '', rework_deadline = '".self::AT."' WHERE id LIKE '{$this->job->id}'");

        $this->assertJob(['job_status_id' => 3, 'invoice_status_id' => null]);
    }

    public function test_old_app_update_still_skips_closed_jobs(): void
    {
        $this->job->forceFill(['job_status_id' => 3])->save();

        $this->applySql("UPDATE jobs SET job_status_id = '1', last_update = 'x' WHERE job_number LIKE '%AES001%'");

        $this->assertJob(['job_status_id' => 3]);
    }

    public function test_photo_before_its_survey_is_not_ready(): void
    {
        $this->expectException(NotReady::class);

        $this->apply(self::SQL_PHOTO, [(string) Str::uuid(), (string) Str::uuid(), 'a.jpg', 'f', 0, self::AT, self::AT, null]);
    }

    private function surveyParams(string $id, int $jobId): array
    {
        return [$id, $jobId, '10:00:00', '0,0', 'Compliant', 'ok', 0, 0, $this->setId, $this->questionId, null, null, self::AT, self::AT];
    }

    private function apply(string $template, array $params, ?User $user = null): void
    {
        $this->applySql($this->appSql($template, $params), $user);
    }

    private function applySql(string $sql, ?User $user = null): void
    {
        (new SyncApplier)->apply((new StatementParser)->parse($sql), $user ?? $this->inspector);
    }

    private function assertRejected(string $sql): void
    {
        try {
            $this->applySql($sql);
            $this->fail('Applied: '.$sql);
        } catch (UnsupportedStatement) {
            $this->addToAssertionCount(1);
        }
    }

    private function assertJob(array $expected): void
    {
        $job = (array) DB::table('jobs')->where('id', $this->job->id)->first();

        $this->assertEquals($expected, array_intersect_key($job, $expected));
    }
}
