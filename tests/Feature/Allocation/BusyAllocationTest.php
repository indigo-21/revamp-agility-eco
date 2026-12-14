<?php

namespace Tests\Feature\Allocation;

use App\Exceptions\AllocationBusy;
use App\Http\Controllers\DataValidationExceptionController;
use App\Http\Controllers\JobController;
use App\Jobs\JobAllocationProcess;
use App\Services\JobService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Maatwebsite\Excel\Facades\Excel;
use Tests\Support\BuildsAllocation;
use Tests\TestCase;

class BusyAllocationTest extends TestCase
{
    use BuildsAllocation, RefreshDatabase;

    public function test_queue_job_retries_well_inside_retry_after(): void
    {
        $job = new JobAllocationProcess((object) []);

        $this->assertSame(60, $job->timeout);
        $this->assertSame([10, 30, 60], $job->backoff());
        $this->assertLessThan(config('queue.connections.database.retry_after'), $job->timeout);
    }

    public function test_queue_job_fails_so_it_retries_when_busy(): void
    {
        $job = new JobAllocationProcess($this->makeAllocationRequest());
        $this->holdLock();

        $this->expectException(AllocationBusy::class);
        $job->handle();
    }

    public function test_manual_create_says_busy(): void
    {
        $request = Request::create('/job', 'POST', (array) $this->makeAllocationRequest());
        $this->holdLock();

        $response = app(JobController::class)->store($request);

        $this->assertSame(423, $response->getStatusCode());
        $this->assertSame('Allocation is busy, try again.', $response->getData()->message);
    }

    public function test_small_upload_reports_how_many_rows_were_saved(): void
    {
        Storage::fake('public');
        Excel::shouldReceive('import')->andReturnUsing(function ($import) {
            $import->job_data = array_map(fn () => (object) [
                'cert_no' => 'C', 'umr' => 'U', 'scheme_id' => 'S', 'installer_id' => 'Nobody',
                'measure_cat' => 'LOFT', 'info' => null, 'customer_primary_tel' => '7123456789',
                'customer_secondary_tel' => null,
            ], range(1, 3));
        });
        $calls = 0;
        $this->partialMock(JobService::class)->shouldReceive('store')->andReturnUsing(function () use (&$calls) {
            if (++$calls === 3) {
                throw new AllocationBusy;
            }
        });
        $this->allocationWorld();

        $request = Request::create('/job/upload', 'POST', ['client_id' => 1, 'job_type_id' => 1]);
        $request->files->set('file', UploadedFile::fake()->create('jobs.xlsx', 1));
        $request->setLaravelSession(app('session.store'));
        $this->app->instance('request', $request);

        $response = app(JobController::class)->upload($request);

        $this->assertSame('Imported 2 of 3 jobs. Allocation is busy, try again.', $response->getSession()->get('error'));
    }

    public function test_job_page_shows_the_busy_upload_message(): void
    {
        $this->actingAs($this->makeUser());
        session()->flash('error', 'Imported 2 of 3 jobs. Allocation is busy, try again.');

        $page = view('pages.job.index')->with([
            'userPermission' => 3, 'navigations' => collect(), 'clients' => collect(), 'jobTypes' => collect(),
            'jobStatuses' => collect(), 'propertyInspectors' => collect(), 'installers' => collect(), 'schemes' => collect(),
            'outwardPostcodes' => collect(),
            'dataTable' => new class
            {
                public function __call($method, $arguments): string
                {
                    return '';
                }
            },
        ])->renderSections()['content'];

        $this->assertStringContainsString('Imported 2 of 3 jobs. Allocation is busy, try again.', $page);
    }

    public function test_job_form_script_shows_the_server_message(): void
    {
        $this->assertStringContainsString('responseJSON?.message', file_get_contents(public_path('assets/js/job-stepper.js')));
    }

    public function test_reimporting_an_exception_says_busy(): void
    {
        $this->makeAllocatableInspector();
        $data = $this->makeAllocationRequest(['installer_id' => 999999]);
        (new JobService)->store($data);
        $jobNumber = DB::table('jobs')->value('job_number');
        DB::table('exceptions')->insert([
            'cert_no' => $data->cert_no, 'umr' => $data->measures[0]['umr'], 'value' => 'Ian',
            'job_status_id' => 7,
        ]);
        DB::table('users')->where('id', DB::table('installers')->value('user_id'))->update(['firstname' => 'Ian']);
        $this->holdLock();

        $response = app(DataValidationExceptionController::class)
            ->store(Request::create('/x', 'POST', ['jobNumbers' => [$jobNumber]]));

        $this->assertSame(423, $response->getStatusCode());
        $this->assertSame(1, DB::table('exceptions')->count());
    }

    private function holdLock(): void
    {
        config(['allocation.lock_wait_seconds' => 0]);
        Cache::lock('job-allocation', 60)->get();
    }
}
