<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\Job;
use App\Support\JobListColumns;
use App\Support\StableDataTable;
use Illuminate\Http\Request;

class RemoveJobExceptionController extends Controller
{
    /**
     * Display a listing of the resource.
     */
    public function index(Request $request)
    {
        if (! $request->ajax()) {
            return view('pages.exception.remove-job.index');
        }

        $jobs = Job::with('jobStatus')->whereIn('job_status_id', [28, 15, 27, 36]);

        return JobListColumns::apply(new StableDataTable($jobs))
            // Only these columns, and those with their own handler, may be searched or sorted.
            ->whitelist(['job_number', 'last_update'])
            ->addColumn('job_status', fn ($job) => JobListColumns::statusBadge($job))
            ->rawColumns(['job_status'])
            ->only(['job_number', 'job_status', 'last_update'])
            ->toJson();
    }

    /**
     * Show the form for creating a new resource.
     */
    public function create()
    {
        //
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(Request $request)
    {
        //
    }

    /**
     * Display the specified resource.
     */
    public function show(string $id)
    {
        //
    }

    /**
     * Show the form for editing the specified resource.
     */
    public function edit(string $id)
    {
        //
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(Request $request, string $id)
    {
        //
    }

    /**
     * Remove the specified resource from storage.
     */
    public function destroy(string $id)
    {
        //
    }
}
