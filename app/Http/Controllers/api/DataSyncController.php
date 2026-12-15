<?php

namespace App\Http\Controllers\api;

use App\Models\CompletedJob;
use App\Models\CompletedJobPhoto;
use App\Models\QueuedSms;
use App\Models\TempSyncLogs;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use App\Http\Controllers\Controller;
use App\Models\ClientInstaller;
use App\Models\ClientKeyDetail;
use App\Models\ClientMeasure;
use App\Models\ClientSlaMetric;
use App\Models\Customer;
use App\Models\Installer;
use App\Models\Job;
use App\Models\JobMeasure;
use App\Models\Property;
use App\Models\PropertyInspector;
use App\Models\PropertyInspectorJobType;
use App\Models\PropertyInspectorMeasure;
use App\Models\PropertyInspectorPostcode;
use App\Models\PropertyInspectorQualification;
use App\Models\UserType;
use App\Models\AccountLevel;
use App\Models\Booking;
use App\Models\ChargingScheme;
use App\Models\Client;
use App\Models\ClientJobType;
use App\Models\ClientType;
use App\Models\JobStatus;
use App\Models\JobType;
use App\Models\Measure;
use App\Models\OutwardPostcode;
use App\Models\Scheme;
use App\Models\SurveyQuestion;
use App\Models\SurveyQuestionSet;
use App\Models\User;

class DataSyncController extends Controller
{
    /** Computed by the database for server queries; never sent to phones. */
    private const SERVER_ONLY_COLUMNS = ['booking_key'];

    public function fetchData(Request $request)
    {
        $modelMap = [
            'account_levels' => AccountLevel::class,
            'user_types' => UserType::class,
            'users' => User::class,
            'client_types' => ClientType::class,
            'charging_schemes' => ChargingScheme::class,
            'clients' => Client::class,
            'job_types' => JobType::class,
            'client_job_types' => ClientJobType::class,
            'survey_question_sets' => SurveyQuestionSet::class,
            'schemes' => Scheme::class,
            'installers' => Installer::class,
            'measures' => Measure::class,
            'job_statuses' => JobStatus::class,
            'survey_questions' => SurveyQuestion::class,
            'outward_postcodes' => OutwardPostcode::class,
            'property_inspectors' => PropertyInspector::class,
            'property_inspector_postcodes' => PropertyInspectorPostcode::class,
            'property_inspector_qualifications' => PropertyInspectorQualification::class,
            'property_inspector_measures' => PropertyInspectorMeasure::class,
            'jobs' => Job::class,
            'job_measures' => JobMeasure::class,
            'customers' => Customer::class,
            'properties' => Property::class,
            'client_key_details' => ClientKeyDetail::class,
            'client_sla_metrics' => ClientSlaMetric::class,
            'client_measures' => ClientMeasure::class,
            'client_installers' => ClientInstaller::class,
            'property_inspector_job_types' => PropertyInspectorJobType::class,
            'bookings' => Booking::class,
            'temp_sync_logs' => TempSyncLogs::class,
            'completed_jobs' => CompletedJob::class,
            'completed_job_photos' => CompletedJobPhoto::class,
            'queued_sms' => QueuedSms::class,
        ];

        if (!array_key_exists($request->table, $modelMap)) {
            throw ValidationException::withMessages([
                'table' => ['The table you are trying to access does not exist.'],
            ]);
        }

        // Received changes stay on the server: phones would send them back again.
        if ($request->table === 'temp_sync_logs') {
            return response()->json([]);
        }

        $model = $modelMap[$request->table];
        $tableName = (new $model)->getTable();

        // Cache column listings per table to avoid repeated schema queries
        static $columnsCache = [];
        if (isset($columnsCache[$tableName])) {
            $columns = $columnsCache[$tableName];
        } else {
            // Server-only columns: the app builds its own table from the names it receives.
            $columns = array_values(array_diff(Schema::getColumnListing($tableName), self::SERVER_ONLY_COLUMNS));
            $columnsCache[$tableName] = $columns;
        }

        // Build the query
        $query = $model::select($columns);

        // Apply filtering based on property_inspector_id for jobs and related tables
        if ($request->has('property_inspector_id')) {
            $propertyInspectorId = $request->property_inspector_id;

            switch ($request->table) {
                case 'jobs':
                    // Filter jobs by property_inspector_id
                    $query->where('property_inspector_id', $propertyInspectorId);
                    break;

                case 'properties':
                    // Use whereExists correlated subquery for better performance
                    $query->whereExists(function ($sub) use ($propertyInspectorId) {
                        $sub->select(DB::raw(1))
                            ->from('jobs')
                            ->whereRaw('jobs.id = properties.job_id')
                            ->where('property_inspector_id', $propertyInspectorId);
                    });
                    break;

                case 'customers':
                    $query->whereExists(function ($sub) use ($propertyInspectorId) {
                        $sub->select(DB::raw(1))
                            ->from('jobs')
                            ->whereRaw('jobs.id = customers.job_id')
                            ->where('property_inspector_id', $propertyInspectorId);
                    });
                    break;

                case 'job_measures':
                    $query->whereExists(function ($sub) use ($propertyInspectorId) {
                        $sub->select(DB::raw(1))
                            ->from('jobs')
                            ->whereRaw('jobs.id = job_measures.job_id')
                            ->where('property_inspector_id', $propertyInspectorId);
                    });
                    break;

                case 'completed_jobs':
                    $query->whereExists(function ($sub) use ($propertyInspectorId) {
                        $sub->select(DB::raw(1))
                            ->from('jobs')
                            ->whereRaw('jobs.id = completed_jobs.job_id')
                            ->where('property_inspector_id', $propertyInspectorId);
                    });
                    break;

                case 'completed_job_photos':
                    // Join through completed_jobs to jobs via whereExists
                    $query->whereExists(function ($sub) use ($propertyInspectorId) {
                        $sub->select(DB::raw(1))
                            ->from('completed_jobs')
                            ->whereRaw('completed_jobs.id = completed_job_photos.completed_job_id')
                            ->whereExists(function ($sub2) use ($propertyInspectorId) {
                                $sub2->select(DB::raw(1))
                                    ->from('jobs')
                                    ->whereRaw('jobs.id = completed_jobs.job_id')
                                    ->where('property_inspector_id', $propertyInspectorId);
                            });
                    });
                    break;
            }
        }

        // Apply optional delta-sync and pagination parameters
        $lastSyncedAt = $request->input('last_synced_at');
        $limit = $request->input('limit');
        $offset = $request->input('offset');

        // If the table has an `updated_at` column and the client provided a last_synced_at,
        // return only rows updated after that timestamp.
        if ($lastSyncedAt && Schema::hasColumn($tableName, 'updated_at')) {
            try {
                $parsed = \Carbon\Carbon::parse($lastSyncedAt);
                $query->where('updated_at', '>', $parsed);
            } catch (\Exception $e) {
                // If parsing fails, ignore delta filter and return full set (caller should ensure format)
            }
        }

        // Apply pagination if provided to avoid returning extremely large result sets
        if ($limit) {
            $query->limit((int) $limit);
        }

        if ($offset) {
            $query->offset((int) $offset);
        }

        // If a limit is provided, fetch normally (respecting pagination)
        if ($limit) {
            $rows = $query->get()->map(function ($item) use ($columns, $tableName) {
                return $this->redact($tableName, collect($columns)->mapWithKeys(function ($col) use ($item) {
                    $value = $item->$col;

                    if ($value instanceof \Carbon\Carbon) {
                        $value = $value->format('Y-m-d H:i:s');
                    }

                    return [$col => $value];
                })->toArray());
            });

            return response()->json(array_values($rows->toArray()));
        }

        // For large unrestricted queries, stream the JSON response to reduce memory usage
        return response()->stream(function () use ($query, $columns, $tableName) {
            $first = true;
            echo '[';

            // Use cursor to stream results without loading entire result set into memory
            foreach ($query->cursor() as $item) {
                $row = [];
                foreach ($columns as $col) {
                    $value = $item->$col;
                    if ($value instanceof \Carbon\Carbon) {
                        $value = $value->format('Y-m-d H:i:s');
                    }
                    $row[$col] = $value;
                }

                if (! $first) {
                    echo ',';
                }
                echo json_encode($this->redact($tableName, $row));
                $first = false;
            }

            echo ']';
        }, 200, ['Content-Type' => 'application/json']);

        // $model = $modelMap[$request->table];

        // $data = $model::all();

        // return response()->json($data);
    }



    /**
     * Secrets never leave the server. Keys stay present because installed app
     * versions insert them into a local table where password is NOT NULL.
     */
    private function redact(string $table, array $row): array
    {
        if ($table !== 'users') {
            return $row;
        }

        return array_replace($row, ['password' => '', 'remember_token' => null, 'otp' => null]);
    }
}
