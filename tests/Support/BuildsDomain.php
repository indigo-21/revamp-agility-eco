<?php

namespace Tests\Support;

use App\Models\Job;
use App\Models\MessageTemplate;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

trait BuildsDomain
{
    private function row(string $table, array $values): int
    {
        return (int) DB::table($table)->insertGetId($values + ['created_at' => now(), 'updated_at' => now()]);
    }

    private function lookup(string $table, array $match, array $extra = []): int
    {
        return (int) (DB::table($table)->where($match)->value('id') ?? $this->row($table, $match + $extra));
    }

    protected function makeUser(array $attrs = []): User
    {
        $id = $this->row('users', $attrs + [
            'firstname' => 'Test',
            'lastname' => 'User',
            'email' => Str::random(12).'@example.test',
            'mobile' => '07000000000',
            'password' => Hash::make('password'),
            'account_level_id' => $this->lookup('account_levels', ['name' => 'Admin']),
            'user_type_id' => $this->lookup('user_types', ['name' => 'Admin']),
        ]);

        return User::findOrFail($id);
    }

    protected function makeInspector(array $userAttrs = []): User
    {
        // AuthController::login only accepts user_type_id 4.
        if (! DB::table('user_types')->where('id', 4)->exists()) {
            $this->row('user_types', ['id' => 4, 'name' => 'Property Inspector']);
        }

        $user = $this->makeUser($userAttrs + ['user_type_id' => 4]);

        $this->row('property_inspectors', [
            'user_id' => $user->id,
            'is_active' => 1,
            'charging_scheme_id' => $this->lookup('charging_schemes', ['name' => 'Standard']),
        ]);

        return $user;
    }

    protected function makeJob(int $statusId, ?string $remediationType = 'NC', array $overrides = []): Job
    {
        if (! DB::table('job_statuses')->where('id', $statusId)->exists()) {
            $this->row('job_statuses', ['id' => $statusId, 'description' => "Status {$statusId}"]);
        }

        $clientId = $this->row('clients', [
            'user_id' => $this->makeUser(['firstname' => 'Carol', 'lastname' => 'Client'])->id,
            'client_type_id' => $this->lookup('client_types', ['name' => 'Energy']),
        ]);

        $installerId = $this->row('installers', [
            'user_id' => $this->makeUser(['firstname' => 'Ian', 'lastname' => 'Installer'])->id,
        ]);

        $jobId = $this->row('jobs', $overrides + [
            'job_number' => 'JOB-'.Str::random(10),
            'cert_no' => 'CERT-1',
            'job_type_id' => $this->lookup('job_types', ['type' => 'Retrofit']),
            'job_status_id' => $statusId,
            'client_id' => $clientId,
            'installer_id' => $installerId,
            'job_remediation_type' => $remediationType,
            'last_update' => now(),
            'deadline' => now()->addMonth(),
            'first_visit_by' => now()->addWeek(),
        ]);

        $this->row('properties', ['job_id' => $jobId, 'house_flat_prefix' => '1', 'address1' => 'High Street', 'postcode' => 'AB1 2CD']);
        $this->row('job_measures', ['job_id' => $jobId, 'umr' => 'UMR-1']);

        return Job::findOrFail($jobId);
    }

    protected function makeTemplate(int $dataId, ?string $remediationType = null): MessageTemplate
    {
        $id = $this->row('message_templates', [
            'name' => "Template {$dataId}",
            'subject' => "Subject {$dataId}",
            'content' => 'Hello _INSTALLER_NAME_, cert _CERT_NO_. _LINK_',
            'type' => 'email',
            'data_id' => $dataId,
            'is_active' => 1,
            'remediation_type' => $remediationType,
        ]);

        return MessageTemplate::findOrFail($id);
    }

    protected function completeJob(Job $job, Carbon $at): void
    {
        $setId = $this->lookup('survey_question_sets', ['question_set' => 'Set'], ['question_revision' => '1', 'question_set_file' => 'set.csv']);
        $questionId = $this->lookup('survey_questions', ['survey_question_set_id' => $setId]);

        DB::table('completed_jobs')->insert([
            'id' => (string) Str::uuid(),
            'job_id' => $job->id,
            'time' => '10:00:00',
            'geostamp' => '0,0',
            'pass_fail' => 'Non-Compliant',
            'comments' => 'x',
            'survey_question_set_id' => $setId,
            'survey_question_id' => $questionId,
            'created_at' => $at,
            'updated_at' => $at,
        ]);
    }

    protected function logRemediation(Job $job): void
    {
        if (! DB::table('completed_jobs')->where('job_id', $job->id)->exists()) {
            $this->completeJob($job, now());
        }

        $this->row('remediations', [
            'job_id' => $job->id,
            'completed_job_id' => DB::table('completed_jobs')->where('job_id', $job->id)->value('id'),
            'comment' => 'fixed',
            'role' => 'Installer',
            'user_id' => $this->makeUser()->id,
        ]);
    }

    protected function queueResultRow(Job $job, ?Carbon $at = null): int
    {
        return (int) DB::table('queued_sms')->insertGetId([
            'job_id' => $job->id,
            'is_sent' => 0,
            'created_at' => $at ?? now(),
            'updated_at' => $at ?? now(),
        ]);
    }
}
