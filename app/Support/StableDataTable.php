<?php

namespace App\Support;

use Yajra\DataTables\EloquentDataTable;

/**
 * Adds the job id as the last sort key, so rows with equal values never move
 * between pages (which would repeat or drop rows in a paged CSV export).
 */
class StableDataTable extends EloquentDataTable
{
    public function ordering(): void
    {
        parent::ordering();

        $this->getQuery()->orderBy('jobs.id');
    }
}
