<?php

namespace App\Http\Controllers;

use App\Models\Client;
use App\Models\Job;
use App\Support\JobListColumns;
use App\Support\StableDataTable;
use Illuminate\Http\Request;

class AccountReconciliationController extends Controller
{
    /**
     * Display a listing of the resource.
     */
    public function index(Request $request)
    {
        $jobs = Job::whereNotNull('invoice_status_id');

        if ($request->filled('invoice_status_id')) {

            if ($request->invoice_status_id == 1) {
                $jobs->where('invoice_status_id', 2);
            } else if ($request->invoice_status_id == 2) {
                $jobs->where('invoice_status_id', 1);
            }
        }

        if ($request->filled('client_name')) {
            $jobs->where('client_id', (int) $request->client_name);
        }

        if ($request->ajax()) {
            $table = new StableDataTable($jobs->with([
                'jobStatus',
                'client.user',
                'jobMeasure',
                'propertyInspector.user',
                'property',
                'invoiceStatus',
            ]));

            return JobListColumns::apply($table)
                // Only these columns, and those with their own handler, may be searched or sorted.
                ->whitelist(['job_number', 'cert_no', 'close_date'])
                ->addColumn('job_status', fn ($job) => JobListColumns::statusBadge($job))
                ->addColumn('client', fn ($job) => JobListColumns::fullName($job->client?->user))
                ->addColumn('umr', fn ($job) => $job->jobMeasure?->umr)
                ->addColumn('inspector', fn ($job) => JobListColumns::fullName($job->propertyInspector?->user))
                ->addColumn('address', fn ($job) => $job->property?->address1.', '.$job->property?->postcode)
                ->addColumn('invoice_status', fn ($job) => $job->invoiceStatus?->name ?? 'N/A')
                ->rawColumns(['job_status'])
                ->only(['id', 'job_number', 'job_status', 'client', 'cert_no', 'umr', 'inspector', 'address', 'close_date', 'invoice_status'])
                ->toJson();
        }

        return view('pages.account-reconciliation.index')
            ->with('jobCount', $jobs->count())
            ->with('clients', Client::with('user')->get());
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
        $job = Job::findOrFail($id);

        $job->invoice_status_id = 2;

        $job->save();

        return response()->json([
            'status' => true,
            'message' => 'Job invoice status updated successfully.',
        ]);
    }

    /**
     * Remove the specified resource from storage.
     */
    public function destroy(string $id)
    {
        //
    }
}
