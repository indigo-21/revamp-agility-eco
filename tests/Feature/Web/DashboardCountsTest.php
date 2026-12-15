<?php

namespace Tests\Feature\Web;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\BuildsDomain;
use Tests\Support\GrantsNavigation;
use Tests\TestCase;

class DashboardCountsTest extends TestCase
{
    use BuildsDomain, GrantsNavigation, RefreshDatabase;

    private function seedJobs(): void
    {
        // status id => how many jobs
        foreach ([1 => 2, 5 => 1, 6 => 2, 22 => 1, 16 => 3, 3 => 2, 4 => 1, 30 => 1, 2 => 4] as $status => $count) {
            foreach (range(1, $count) as $_) {
                $this->makeJob($status);
            }
        }
    }

    public function test_dashboard_counts_are_unchanged(): void
    {
        $this->seedJobs();
        $user = $this->makeUser();
        $this->grant($user, 'dashboard');

        $view = $this->actingAs($user)->get('/dashboard')->assertOk();

        $this->assertSame(2, $view->viewData('jobBooked'));
        $this->assertSame(4, $view->viewData('jobPending'));           // 5, 6, 6, 22
        $this->assertSame(3, $view->viewData('jobFailed'));
        $this->assertSame(7, $view->viewData('inspectionCompleted'));  // 3,3,4,30 + 16 x3
        $this->assertEqualsWithDelta(3 / 17 * 100, $view->viewData('jobFailPercent'), 0.0001);
    }

    public function test_the_five_counts_come_from_one_query(): void
    {
        $this->seedJobs();
        $user = $this->makeUser();
        $this->grant($user, 'dashboard');

        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->actingAs($user)->get('/dashboard')->assertOk();
        DB::disableQueryLog();

        $counts = array_filter(DB::getQueryLog(), fn ($q) => str_contains($q['query'], 'count(*) as aggregate') && str_contains($q['query'], 'from `jobs`'));
        $this->assertCount(0, $counts, 'jobs are counted with plain COUNT queries one by one');
    }
}
