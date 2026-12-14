<?php

namespace Tests\Feature\Allocation;

use App\Models\Job;
use App\Services\JobService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\BuildsAllocation;
use Tests\TestCase;

class InspectorSelectionTest extends TestCase
{
    use BuildsAllocation, RefreshDatabase;

    protected function tearDown(): void
    {
        Model::preventLazyLoading(false);
        parent::tearDown();
    }

    public function test_qualified_free_inspector_is_allocated(): void
    {
        $inspector = $this->makeAllocatableInspector();

        $this->assertAllocation($this->allocate(), 25, $inspector->id);
    }

    public function test_wrong_job_type_leaves_job_unallocated(): void
    {
        $this->makeAllocatableInspector();
        $other = $this->lookup('job_types', ['type' => 'Other']);

        $this->assertAllocation($this->allocate(['job_type_id' => $other]), 22, null);
    }

    public function test_wrong_measure_leaves_job_unallocated(): void
    {
        $this->makeAllocatableInspector();
        DB::table('property_inspector_measures')->delete();

        $this->assertAllocation($this->allocate(), 22, null);
    }

    public function test_full_inspector_leaves_job_unallocated(): void
    {
        $inspector = $this->makeAllocatableInspector(['hours_spent' => 1]);
        $this->giveJobs($inspector, 25, 15);

        $this->assertAllocation($this->allocate(), 22, null);
    }

    public function test_unbooked_jobs_reduce_capacity(): void
    {
        // The loaded inspector has fewer jobs overall, so only capacity rules them out.
        $loaded = $this->makeAllocatableInspector(['hours_spent' => 1]);
        $free = $this->makeAllocatableInspector();
        $this->giveJobs($loaded, 25, 15);
        $this->giveJobs($free, 3, 20);

        $this->assertAllocation($this->allocate(), 25, $free->id);
    }

    public function test_inspector_without_hours_is_not_allocated(): void
    {
        $this->makeAllocatableInspector(['hours_spent' => null]);

        $this->assertAllocation($this->allocate(), 22, null);
    }

    public function test_unknown_measure_category_is_status_8(): void
    {
        $this->makeAllocatableInspector();
        $measures = [['job_suffix' => '01', 'umr' => 'U1', 'measure_cat' => 'NOPE', 'info' => null]];

        $this->assertAllocation($this->allocate(['measures' => $measures]), 8, null);
    }

    public function test_query_count_does_not_grow_with_job_history(): void
    {
        $inspectors = [$this->makeAllocatableInspector(), $this->makeAllocatableInspector()];
        foreach ($inspectors as $inspector) {
            $this->giveJobs($inspector, 3, 1);
        }
        $few = $this->queriesForOneAllocation();

        foreach ($inspectors as $inspector) {
            $this->giveJobs($inspector, 3, 20);
        }
        $many = $this->queriesForOneAllocation();

        $this->assertSame($few, $many);
        $this->assertLessThan(40, $many);
    }

    private function queriesForOneAllocation(): int
    {
        $request = $this->makeAllocationRequest();
        Model::preventLazyLoading();
        DB::flushQueryLog();
        DB::enableQueryLog();
        (new JobService)->store($request);
        DB::disableQueryLog();
        Model::preventLazyLoading(false);

        return count(DB::getQueryLog());
    }

    private function allocate(array $overrides = []): Job
    {
        $request = $this->makeAllocationRequest($overrides);
        (new JobService)->store($request);

        return Job::where('cert_no', $request->cert_no)->firstOrFail();
    }

    private function assertAllocation(Job $job, int $status, ?int $inspectorId): void
    {
        $this->assertSame([$status, $inspectorId], [(int) $job->job_status_id, $job->property_inspector_id === null ? null : (int) $job->property_inspector_id]);
    }
}
