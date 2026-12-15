<?php

namespace App\DataTables\Concerns;

use Yajra\DataTables\EloquentDataTable;

trait RestrictsColumns
{
    /**
     * The browser tells DataTables which column to search or sort by name. Without a whitelist it
     * can name any relation column (for example client.user.password) and read it by guessing.
     * Only the columns this list declares may be searched or sorted.
     */
    protected function restrictToDeclaredColumns(EloquentDataTable $table): EloquentDataTable
    {
        $names = [];

        foreach ($this->getColumns() as $column) {
            $attributes = $column->toArray();

            foreach (['name', 'data'] as $key) {
                if (! empty($attributes[$key])) {
                    $names[] = $attributes[$key];
                }
            }
        }

        return $table->whitelist(array_values(array_unique($names)));
    }
}
