<?php

namespace Tests\Feature\Allocation;

use App\Exceptions\AllocationBusy;
use App\Models\Job;
use App\Models\Property;
use App\Services\JobService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\Support\BuildsAllocation;
use Tests\TestCase;

class AllocationLockTest extends TestCase
{
    use BuildsAllocation, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->makeAllocatableInspector();
    }

    public function test_store_waits_for_the_lock(): void
    {
        config(['allocation.lock_wait_seconds' => 0]);
        Cache::lock('job-allocation', 60)->get();

        $this->assertThrowsBusy(fn () => (new JobService)->store($this->makeAllocationRequest()));
        $this->assertSame(0, DB::table('jobs')->count());
    }

    public function test_update_waits_for_the_lock(): void
    {
        $request = $this->makeAllocationRequest();
        (new JobService)->store($request);
        $job = Job::firstOrFail();
        config(['allocation.lock_wait_seconds' => 0]);
        Cache::lock('job-allocation', 60)->get();

        $this->assertThrowsBusy(fn () => (new JobService)->update($job, $request->measures[0]));
    }

    public function test_failure_part_way_saves_nothing(): void
    {
        Property::creating(fn () => throw new \RuntimeException('disk full'));

        $this->assertStoreFails($this->makeAllocationRequest());
        $this->assertNothingSaved();
    }

    public function test_two_measures_save_together(): void
    {
        $request = $this->makeAllocationRequest();
        $request->measures[] = ['job_suffix' => '02', 'umr' => 'SECOND', 'measure_cat' => 'LOFT', 'info' => null];
        $seen = 0;
        Property::creating(function () use (&$seen) {
            if (++$seen === 2) {
                throw new \RuntimeException('second measure failed');
            }
        });

        $this->assertStoreFails($request);
        $this->assertNothingSaved();
    }

    public function test_lock_is_released_after_success_and_failure(): void
    {
        (new JobService)->store($this->makeAllocationRequest());
        $this->assertLockFree();

        Property::creating(fn () => throw new \RuntimeException('nope'));
        $this->assertStoreFails($this->makeAllocationRequest());
        $this->assertLockFree();
    }

    public function test_job_numbers_differ(): void
    {
        (new JobService)->store($this->makeAllocationRequest());
        (new JobService)->store($this->makeAllocationRequest());

        $this->assertCount(2, DB::table('jobs')->pluck('job_number')->unique());
    }

    private function assertThrowsBusy(\Closure $work): void
    {
        try {
            $work();
            $this->fail('Expected AllocationBusy.');
        } catch (AllocationBusy $e) {
            $this->assertSame('Allocation is busy, try again.', $e->getMessage());
        }
    }

    private function assertStoreFails(object $request): void
    {
        try {
            (new JobService)->store($request);
            $this->fail('Expected the save to fail.');
        } catch (\RuntimeException $e) {
        }
    }

    private function assertNothingSaved(): void
    {
        foreach (['jobs', 'customers', 'properties', 'job_measures'] as $table) {
            $this->assertSame(0, DB::table($table)->count(), $table);
        }
    }

    private function assertLockFree(): void
    {
        $lock = Cache::lock('job-allocation', 1);
        $this->assertTrue((bool) $lock->get());
        $lock->release();
    }
}
