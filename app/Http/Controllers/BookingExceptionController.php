<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\Job;
use App\Support\JobListColumns;
use Carbon\Carbon;
use App\Support\StableDataTable;
use Illuminate\Http\Request;

class BookingExceptionController extends Controller
{
    /**
     * Display a listing of the resource.
     */
    public function index(Request $request)
    {
        if (! $request->ajax()) {
            return view('pages.exception.booking.index');
        }

        $jobs = Job::with('propertyInspector.user')
            ->where('first_visit_by', '<=', now())
            ->where('first_visit_by', '!=', null)
            ->whereIn('job_status_id', [2, 7, 8, 9, 10, 11, 25]);

        return JobListColumns::apply(new StableDataTable($jobs))
            // Only these columns, and those with their own handler, may be searched or sorted.
            ->whitelist(['job_number', 'first_visit_by', 'last_update'])
            ->addColumn('inspector', fn ($job) => JobListColumns::fullName($job->propertyInspector?->user))
            ->addColumn('elapsed', fn ($job) => Carbon::parse($job->first_visit_by)->diffForHumans())
            // Longest elapsed first is the oldest date first.
            ->orderColumn('elapsed', fn ($query, $order) => $query->orderBy('first_visit_by', $order === 'asc' ? 'desc' : 'asc'))
            ->only(['job_number', 'inspector', 'first_visit_by', 'last_update', 'elapsed'])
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
