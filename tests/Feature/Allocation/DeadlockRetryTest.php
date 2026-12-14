<?php

namespace Tests\Feature\Allocation;

use App\Models\Property;
use App\Services\JobService;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\DB;
use Tests\Support\BuildsAllocation;
use Tests\TestCase;

class DeadlockRetryTest extends TestCase
{
    // No wrapping transaction: Laravel only retries the outermost one.
    use BuildsAllocation, DatabaseTruncation;

    protected function tearDown(): void
    {
        // These rows are committed, so the next test class starts from a fresh schema.
        RefreshDatabaseState::$migrated = false;
        parent::tearDown();
    }

    public function test_retry_after_a_deadlock_gives_the_same_result(): void
    {
        $this->makeAllocatableInspector();
        $failed = false;
        Property::creating(function () use (&$failed) {
            if (! $failed) {
                $failed = true;
                throw new \RuntimeException('Deadlock found when trying to get lock');
            }
        });

        (new JobService)->store($this->makeAllocationRequest());

        $this->assertSame([25], DB::table('jobs')->pluck('job_status_id')->map(fn ($id) => (int) $id)->all());
        $this->assertSame('07123456789', DB::table('customers')->value('customer_primary_tel'));
    }
}
