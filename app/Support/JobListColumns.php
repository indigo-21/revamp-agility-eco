<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;
use Yajra\DataTables\EloquentDataTable;

/**
 * Search and sort for job-list columns that come from related records.
 */
class JobListColumns
{
    public static function statusBadge($job): string
    {
        return '<span class="right badge badge-'.e($job->jobStatus?->color_scheme).'">'
            .e($job->jobStatus?->description ?? 'N/A').'</span>';
    }

    public static function fullName($user): string
    {
        return trim(($user?->firstname ?? '').' '.($user?->lastname ?? ''));
    }

    public static function apply(EloquentDataTable $table): EloquentDataTable
    {
        $search = [
            'job_status' => ['jobStatus', 'description'],
            'client' => ['client.user', "concat_ws(' ', firstname, lastname)"],
            'inspector' => ['propertyInspector.user', "concat_ws(' ', firstname, lastname)"],
            'umr' => ['jobMeasure', 'umr'],
            'address' => ['property', "concat_ws(', ', address1, postcode)"],
            'invoice_status' => ['invoiceStatus', 'name'],
        ];

        foreach ($search as $column => [$relation, $expression]) {
            $table->filterColumn($column, fn ($query, $keyword) => $query->whereHas(
                $relation,
                fn ($related) => $related->whereRaw("{$expression} like ?", ["%{$keyword}%"]),
            ));
        }

        $sort = [
            'job_status' => DB::table('job_statuses')->select('description')
                ->whereColumn('job_statuses.id', 'jobs.job_status_id'),
            'client' => DB::table('clients')->join('users', 'users.id', '=', 'clients.user_id')
                ->selectRaw("concat_ws(' ', users.firstname, users.lastname)")
                ->whereColumn('clients.id', 'jobs.client_id'),
            'inspector' => DB::table('property_inspectors')->join('users', 'users.id', '=', 'property_inspectors.user_id')
                ->selectRaw("concat_ws(' ', users.firstname, users.lastname)")
                ->whereColumn('property_inspectors.id', 'jobs.property_inspector_id'),
            'umr' => DB::table('job_measures')->select('umr')->whereColumn('job_measures.job_id', 'jobs.id'),
            'address' => DB::table('properties')->select('address1')->whereColumn('properties.job_id', 'jobs.id'),
            'invoice_status' => DB::table('invoice_statuses')->select('name')
                ->whereColumn('invoice_statuses.id', 'jobs.invoice_status_id'),
        ];

        foreach ($sort as $column => $subquery) {
            $table->orderColumn($column, fn ($query, $order) => $query->orderBy((clone $subquery)->limit(1), $order));
        }

        return $table;
    }
}
