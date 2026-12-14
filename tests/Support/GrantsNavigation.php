<?php

namespace Tests\Support;

use App\Models\User;
use Illuminate\Support\Facades\DB;

trait GrantsNavigation
{
    protected function grant(User $user, string $link, int $permission = 3): void
    {
        $navigationId = DB::table('navigations')->where('link', $link)->value('id')
            ?? DB::table('navigations')->insertGetId(['name' => $link, 'link' => $link]);

        DB::table('user_navigations')->updateOrInsert(
            ['account_level_id' => $user->account_level_id, 'navigation_id' => $navigationId],
            ['permission' => $permission],
        );
    }

    /** The query string DataTables sends for the given column keys. */
    protected function tableQuery(array $columns, array $extra = []): string
    {
        return http_build_query($extra + [
            'draw' => 1,
            'start' => 0,
            'length' => 10,
            'columns' => array_map(fn (string $column) => [
                'data' => $column,
                'name' => $column,
                'searchable' => $column === 'action' ? 'false' : 'true',
                'orderable' => $column === 'action' ? 'false' : 'true',
                'search' => ['value' => '', 'regex' => 'false'],
            ], $columns),
            'order' => [['column' => 0, 'dir' => 'asc']],
            'search' => ['value' => '', 'regex' => 'false'],
        ]);
    }
}
