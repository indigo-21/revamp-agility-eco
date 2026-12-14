<?php

namespace Tests\Support;

/** The app's statements, copied from SurveyorsApp/util/db, formatted the way the app formats them. */
trait BuildsSyncStatements
{
    protected const SQL_BOOKING = 'INSERT INTO
            bookings ( job_number, booking_outcome, user_id, property_inspector_id, booking_date, booking_notes, created_at, updated_at )
            VALUES
            ( ?, ?, ?, ?, ?, ?, ?, ? )';

    protected const SQL_SCHEDULE_JOB = 'UPDATE jobs
            SET job_status_id = ?,
                last_update = ?,
                schedule_date = ?
            WHERE job_number LIKE ? 
            AND job_status_id IN (1, 2, 25)';

    protected const SQL_JOB_STATUS = 'UPDATE jobs
            SET job_status_id = ?,
            last_update = ?
            WHERE job_number LIKE ?
            AND job_status_id IN (1, 2, 25)';

    protected const SQL_CLOSE_JOB = 'UPDATE jobs
            SET job_status_id = ?,
                last_update = ?,
                close_date = ?
            WHERE job_number LIKE ?
            AND job_status_id IN (1, 2, 25)';

    protected const SQL_NO_SHOW = 'UPDATE jobs
            SET job_status_id = ?,
                last_update = ?,
                max_noshow = max_noshow + 1
            WHERE job_number LIKE ?
            AND job_status_id IN (1, 2, 25)';

    protected const SQL_SURVEY_DONE = 'UPDATE jobs
            SET job_status_id = ?,
                invoice_status_id = ?,
                last_update = ?,
                close_date = ?,
                job_remediation_type = ?,
                rework_deadline = ?,
                completed_survey_date = ?
            WHERE id LIKE ?';

    protected const SQL_SURVEY = 'INSERT INTO
            completed_jobs ( 
            id, 
            job_id, 
            time, 
            geostamp, 
            pass_fail, 
            comments, 
            remediation, 
            appeal, 
            survey_question_set_id, 
            survey_question_id, 
            installer_first_access, 
            installer_first_access_completed_job, 
            created_at, 
            updated_at)
            VALUES
            ( ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)';

    protected const SQL_PHOTO = 'INSERT INTO
            completed_job_photos (id, completed_job_id, filename, file_path, status, created_at, updated_at, deleted_at)
            VALUES
            (?, ?, ?, ?, ?, ?, ?, ?)';

    protected const SQL_PHOTO_STATUS = 'UPDATE completed_job_photos SET status = ? WHERE id = ?';

    protected const SQL_QUEUED_SMS = 'INSERT INTO
            queued_sms ( job_id, is_sent, created_at, updated_at )
            VALUES
            ( ?, ?, ?, ? )';

    /** The PHP twin of formatSqlQueryWithParams in SurveyorsApp/util/database.js. */
    protected function appSql(string $template, array $params): string
    {
        $index = 0;

        return preg_replace_callback('/\?/', function () use ($params, &$index) {
            $value = $params[$index++] ?? null;

            return match (true) {
                $value === null => 'NULL',
                is_int($value), is_float($value) => (string) $value,
                default => "'".str_replace("'", "''", (string) $value)."'",
            };
        }, $template);
    }
}
