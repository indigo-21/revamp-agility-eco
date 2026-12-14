<?php

namespace Tests\Feature\Web;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\BuildsDomain;
use Tests\Support\GrantsNavigation;
use Tests\TestCase;

class ExceptionPagesTest extends TestCase
{
    use BuildsDomain, GrantsNavigation, RefreshDatabase;

    private function expiredInspector(string $firstname): array
    {
        $user = $this->makeInspector(['firstname' => $firstname, 'lastname' => 'Surveyor']);
        $inspectorId = (int) DB::table('property_inspectors')->where('user_id', $user->id)->value('id');
        DB::table('property_inspectors')->where('id', $inspectorId)->update(['photo_expiry' => now()->subDay()]);

        DB::table('property_inspector_qualifications')->insert([
            'property_inspector_id' => $inspectorId,
            'name' => "Qualification of {$firstname}",
            'issue_date' => now()->subYear(),
            'expiry_date' => now()->subDay(),
            'certificate' => 'cert.pdf',
        ]);

        $measureId = DB::table('measures')->insertGetId([
            'measure_cat' => "Measure of {$firstname}", 'cert_required' => 1, 'cert_description' => 'x',
            'cert_remediation_advice' => 'x', 'measure_min_qual' => 'x', 'measure_duration' => 60,
        ]);
        DB::table('property_inspector_measures')->insert([
            'property_inspector_id' => $inspectorId,
            'measure_id' => $measureId,
            'fee_value' => 1,
            'fee_currency' => 'GBP',
            'expiry' => now()->subDay(),
            'cert' => 'cert.pdf',
        ]);

        return [$user->id, $inspectorId];
    }

    public function test_document_exception_shows_rows_whose_user_or_inspector_was_removed(): void
    {
        [$removedUser] = $this->expiredInspector('Gone');
        [, $removedInspector] = $this->expiredInspector('Left');
        DB::table('users')->where('id', $removedUser)->update(['deleted_at' => now()]);
        DB::table('property_inspectors')->where('id', $removedInspector)->update(['deleted_at' => now()]);

        $user = $this->makeUser();
        $this->grant($user, 'document-exception');

        $this->actingAs($user)->get('/document-exception')
            ->assertOk()
            ->assertSee('N/A')
            ->assertSee('Qualification of Gone')
            ->assertSee('Qualification of Left')
            ->assertSee('Measure of Gone');
    }

    public function test_property_inspector_exception_query_count_does_not_grow_with_groups(): void
    {
        $user = $this->makeUser();
        $this->grant($user, 'property-inspector-exception');

        $count = function () use ($user): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->actingAs($user->fresh())->get('/property-inspector-exception')->assertOk();
            DB::disableQueryLog();

            return count(DB::getQueryLog());
        };

        $this->makeJob(22, 'NC', ['job_number' => 'AES0001-01']);
        $this->makeJob(22, 'NC', ['job_number' => 'AES0002-01']);
        $withTwo = $count();

        foreach (range(3, 8) as $n) {
            $this->makeJob(22, 'NC', ['job_number' => "AES000{$n}-01"]);
        }

        $this->assertSame($withTwo, $count());
    }
}
