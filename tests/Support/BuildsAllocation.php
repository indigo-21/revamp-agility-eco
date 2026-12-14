<?php

namespace Tests\Support;

use App\Models\PropertyInspector;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

trait BuildsAllocation
{
    use BuildsDomain;

    private const STATUSES = [3, 6, 7, 8, 9, 10, 11, 12, 18, 20, 22, 25];

    private ?array $world = null;

    /** Lookup rows every allocation needs: one of each thing a CSV row refers to. */
    protected function allocationWorld(): array
    {
        if ($this->world !== null) {
            return $this->world;
        }

        foreach (self::STATUSES as $status) {
            $this->row('job_statuses', ['id' => $status, 'description' => "Status {$status}"]);
        }

        $jobType = $this->lookup('job_types', ['type' => 'Retrofit']);
        $measure = $this->row('measures', [
            'measure_cat' => 'LOFT', 'cert_required' => 0, 'cert_description' => 'x',
            'cert_remediation_advice' => 'x', 'measure_min_qual' => 'x', 'measure_duration' => 1,
        ]);

        $client = $this->row('clients', [
            'user_id' => $this->makeUser()->id,
            'client_type_id' => $this->lookup('client_types', ['name' => 'Energy']),
            'client_abbrevation' => 'AES',
        ]);
        $scheme = $this->lookup('charging_schemes', ['name' => 'Standard']);
        $this->row('client_key_details', ['client_id' => $client, 'is_active' => 1, 'charging_scheme_id' => $scheme]);
        $this->row('client_sla_metrics', ['client_id' => $client, 'job_deadline' => '28']);

        $questionSet = $this->lookup('survey_question_sets', ['question_set' => 'Set'], ['question_revision' => '1', 'question_set_file' => 'set.csv']);

        return $this->world = [
            'job_type' => $jobType,
            'measure' => $measure,
            'client' => $client,
            'scheme' => $this->row('schemes', ['short_name' => 'S', 'long_name' => 'Scheme', 'survey_question_set_id' => $questionSet, 'description' => 'x']),
            'installer' => $this->row('installers', ['user_id' => $this->makeUser()->id]),
            'postcode' => $this->row('outward_postcodes', ['name' => 'AB']),
        ];
    }

    protected function makeAllocatableInspector(array $overrides = []): PropertyInspector
    {
        $world = $this->allocationWorld();
        $user = $this->makeInspector();
        $id = (int) DB::table('property_inspectors')->where('user_id', $user->id)->value('id');

        DB::table('property_inspectors')->where('id', $id)->update($overrides + ['hours_spent' => 8, 'work_sat' => 1, 'work_sun' => 1]);
        $this->row('property_inspector_postcodes', ['property_inspector_id' => $id, 'outward_postcode_id' => $world['postcode']]);
        $this->row('property_inspector_job_types', ['property_inspector_id' => $id, 'job_type_id' => $world['job_type'], 'rating' => 5]);
        $this->row('property_inspector_measures', [
            'property_inspector_id' => $id, 'measure_id' => $world['measure'], 'fee_value' => 1,
            'fee_currency' => 'GBP', 'expiry' => now()->addYear(), 'cert' => 'x',
        ]);

        return PropertyInspector::findOrFail($id);
    }

    protected function makeAllocationRequest(array $overrides = []): object
    {
        $world = $this->allocationWorld();

        return (object) array_merge([
            'cert_no' => 'CERT-'.Str::random(8),
            'client_id' => $world['client'],
            'job_type_id' => $world['job_type'],
            'installer_id' => $world['installer'],
            'scheme_id' => $world['scheme'],
            'customer_name' => 'Cus Tomer',
            // Without the leading 0, as spreadsheets deliver it: the contact check rejects 07...
            'customer_primary_tel' => '7123456789',
            'customer_secondary_tel' => null,
            'customer_email' => null,
            'house_flat_prefix' => '1',
            'address1' => 'High Street',
            'address2' => null,
            'address3' => null,
            'city' => 'Town',
            'county' => null,
            'postcode' => 'AB1 2CD',
            'lodged_by_tmln' => null,
            'lodged_by_name' => null,
            'sub_installer_tmln' => null,
            'csv_filename' => null,
            'job_csv_filename' => null,
            'measures' => [['job_suffix' => '01', 'umr' => 'UMR-'.Str::random(8), 'measure_cat' => 'LOFT', 'info' => null]],
        ], $overrides);
    }

    /** Existing work already assigned to an inspector. */
    protected function giveJobs(PropertyInspector $inspector, int $statusId, int $count): void
    {
        foreach (range(1, $count) as $i) {
            $this->makeJob($statusId, 'NC', ['property_inspector_id' => $inspector->id, 'cert_no' => 'OLD-'.Str::random(8), 'job_number' => 'AES'.str_pad((string) random_int(1, 999999), 10, '0', STR_PAD_LEFT).'-'.Str::random(4)]);
        }
    }
}
