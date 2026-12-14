<?php

namespace App\Services\Sync;

use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Applies one parsed statement for one inspector. Only the columns listed here
 * can be written, and only on that inspector's jobs.
 */
class SyncApplier
{
    private const BOOKING_COLUMNS = ['job_number', 'booking_outcome', 'user_id', 'property_inspector_id', 'booking_date', 'booking_notes', 'created_at', 'updated_at'];

    private const SURVEY_COLUMNS = ['id', 'job_id', 'time', 'geostamp', 'pass_fail', 'comments', 'remediation', 'appeal', 'survey_question_set_id', 'survey_question_id', 'installer_first_access', 'installer_first_access_completed_job', 'created_at', 'updated_at'];

    private const PHOTO_COLUMNS = ['id', 'completed_job_id', 'filename', 'file_path', 'status', 'created_at', 'updated_at', 'deleted_at'];

    private const SMS_COLUMNS = ['job_id', 'is_sent', 'created_at', 'updated_at'];

    /** Booking, rebook, no-show and close, found by job number. */
    private const VISIT_COLUMNS = ['job_status_id', 'last_update', 'schedule_date', 'close_date'];

    private const VISIT_STATUSES = ['1', '2', '15', '23'];

    private const OPEN_STATUSES = [1, 2, 25];

    /** Survey finished, found by id. */
    private const RESULT_COLUMNS = ['job_status_id', 'invoice_status_id', 'last_update', 'close_date', 'job_remediation_type', 'rework_deadline', 'completed_survey_date'];

    private const RESULT_STATUSES = ['3', '16'];

    private int $inspectorId;

    private int $userId;

    public function apply(ParsedStatement $statement, User $user): void
    {
        $this->userId = $user->id;
        $this->inspectorId = (int) ($user->propertyInspector?->id ?? $this->reject('not an inspector'));

        match ([$statement->operation, $statement->table]) {
            ['insert', 'bookings'] => $this->booking($statement->values),
            ['insert', 'completed_jobs'] => $this->survey($statement->values),
            ['insert', 'completed_job_photos'] => $this->photo($statement->values),
            ['insert', 'queued_sms'] => $this->queuedSms($statement->values),
            ['update', 'jobs'] => $this->job($statement),
            ['update', 'completed_job_photos'] => $this->photoStatus($statement),
            default => $this->reject('table not accepted'),
        };
    }

    private function booking(array $values): void
    {
        $this->columns($values, self::BOOKING_COLUMNS, ['job_number', 'user_id', 'property_inspector_id']);

        if ((string) $values['user_id'] !== (string) $this->userId || (string) $values['property_inspector_id'] !== (string) $this->inspectorId) {
            $this->reject('booking made in another name');
        }

        $this->ownGroup((string) $values['job_number']);

        DB::table('bookings')->insert($values);
    }

    private function survey(array $values): void
    {
        $this->columns($values, self::SURVEY_COLUMNS, ['id', 'job_id']);
        $this->ownJob('id', $this->number($values['job_id']));

        $existing = DB::table('completed_jobs')->where('id', (string) $values['id'])->value('job_id');

        if ($existing === null) {
            DB::table('completed_jobs')->insert($values);
        } elseif ((string) $existing !== (string) $values['job_id']) {
            $this->reject('survey id already used');
        }
    }

    private function photo(array $values): void
    {
        $this->columns($values, self::PHOTO_COLUMNS, ['id', 'completed_job_id']);
        $this->ownSurvey((string) $values['completed_job_id']);

        $existing = DB::table('completed_job_photos')->where('id', (string) $values['id'])->value('completed_job_id');

        if ($existing === null) {
            DB::table('completed_job_photos')->insert($values);
        } elseif ($existing !== (string) $values['completed_job_id']) {
            $this->reject('photo id already used');
        }
    }

    private function photoStatus(ParsedStatement $statement): void
    {
        $this->columns($statement->values, ['status'], ['status']);

        if ($statement->keyColumn !== 'id' || $statement->increments !== [] || $statement->openOnly) {
            $this->reject('unexpected photo update');
        }

        $survey = DB::table('completed_job_photos')->where('id', (string) $statement->key)->value('completed_job_id')
            ?? throw new NotReady('photo not received yet', (string) $statement->key);
        $this->ownSurvey($survey);

        DB::table('completed_job_photos')->where('id', (string) $statement->key)->update($statement->values);
    }

    private function queuedSms(array $values): void
    {
        $this->columns($values, self::SMS_COLUMNS, ['job_id', 'is_sent']);

        if ((string) $values['is_sent'] !== '0') {
            $this->reject('message marked as sent');
        }

        $this->ownJob('id', $this->number($values['job_id']));

        DB::table('queued_sms')->insert($values);
    }

    private function job(ParsedStatement $statement): void
    {
        match ($statement->keyColumn) {
            'job_number' => $this->visit($statement),
            'id' => $this->result($statement),
            default => $this->reject('unexpected job key'),
        };
    }

    private function visit(ParsedStatement $statement): void
    {
        $this->columns($statement->values, self::VISIT_COLUMNS, ['job_status_id']);

        if (array_diff($statement->increments, ['max_noshow']) !== []
            || ! in_array((string) $statement->values['job_status_id'], self::VISIT_STATUSES, true)) {
            $this->reject('change not accepted for a visit');
        }

        // The app wraps the number in % for LIKE.
        $ids = $this->ownGroup(trim((string) $statement->key, '%'));

        // Older app versions leave the condition out; closed jobs stay closed.
        $query = DB::table('jobs')->whereIn('id', $ids)->whereIn('job_status_id', self::OPEN_STATUSES);

        $statement->increments === []
            ? $query->update($statement->values)
            : $query->incrementEach(['max_noshow' => 1], $statement->values);
    }

    private function result(ParsedStatement $statement): void
    {
        // Early app versions send no invoice status.
        $this->columns($statement->values, self::RESULT_COLUMNS, ['job_status_id']);

        if ($statement->increments !== [] || $statement->openOnly
            || ! in_array((string) $statement->values['job_status_id'], self::RESULT_STATUSES, true)
            || (string) ($statement->values['invoice_status_id'] ?? '2') !== '2') {
            $this->reject('change not accepted for a survey result');
        }

        $id = $this->ownJob('id', $this->number($statement->key));

        DB::table('jobs')->where('id', $id)->update($statement->values);
    }

    private function ownSurvey(string $surveyId): void
    {
        $jobId = DB::table('completed_jobs')->where('id', $surveyId)->value('job_id')
            ?? throw new NotReady('survey not received yet', $surveyId);

        $this->ownJob('id', (string) $jobId);
    }

    /**
     * The app knows a property's jobs by their shared number: AES0000000001
     * covers AES0000000001-01, -02 and so on.
     *
     * @return list<int> the sender's jobs among them
     */
    private function ownGroup(string $number): array
    {
        $ids = $number === '' ? [] : DB::table('jobs')
            ->where('property_inspector_id', $this->inspectorId)
            ->where(fn ($query) => $query
                ->where('job_number', $number)
                ->orWhere('job_number', 'like', addcslashes($number, '%_\\').'-%'))
            ->pluck('id')
            ->all();

        return $ids !== [] ? $ids : $this->reject('not one of your jobs');
    }

    private function ownJob(string $column, string $value): int
    {
        $id = $value === '' ? null : DB::table('jobs')
            ->where($column, $value)
            ->where('property_inspector_id', $this->inspectorId)
            ->value('id');

        return (int) ($id ?? $this->reject('not one of your jobs'));
    }

    /** MySQL would read "41abc" as 41, so ids must be plain digits. */
    private function number(mixed $value): string
    {
        return ctype_digit((string) $value) ? (string) $value : $this->reject('id is not a number');
    }

    private function columns(array $values, array $allowed, array $required): void
    {
        if (array_diff(array_keys($values), $allowed) !== [] || array_diff($required, array_keys($values)) !== []) {
            $this->reject('columns not accepted');
        }
    }

    private function reject(string $reason): never
    {
        throw new UnsupportedStatement($reason);
    }
}
