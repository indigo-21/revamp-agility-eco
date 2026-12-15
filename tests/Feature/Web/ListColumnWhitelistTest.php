<?php

namespace Tests\Feature\Web;

use App\DataTables\ClientConfigurationJobsDataTable;
use App\DataTables\JobsDataTable;
use App\DataTables\MakeBookingsDataTable;
use App\DataTables\ManageBookingsDataTable;
use App\DataTables\NavigationAuditLogsDataTable;
use App\DataTables\RemediationsDataTable;
use App\DataTables\ReminderExceptionsDataTable;
use App\DataTables\UpdateSurveyDataTable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use ReflectionProperty;
use Tests\Support\BuildsDomain;
use Tests\Support\GrantsNavigation;
use Tests\TestCase;

class ListColumnWhitelistTest extends TestCase
{
    use BuildsDomain, GrantsNavigation, RefreshDatabase;

    public static function lists(): array
    {
        return [
            'Manage Jobs' => [JobsDataTable::class],
            'Make Bookings' => [MakeBookingsDataTable::class],
            'Manage Bookings' => [ManageBookingsDataTable::class],
            'Remediations' => [RemediationsDataTable::class],
            'Reminder Exceptions' => [ReminderExceptionsDataTable::class],
            'Update Survey' => [UpdateSurveyDataTable::class],
            'Client Configuration' => [ClientConfigurationJobsDataTable::class],
            'Navigation Audit Logs' => [NavigationAuditLogsDataTable::class],
        ];
    }

    /** @dataProvider lists */
    public function test_a_list_only_searches_and_sorts_on_its_own_columns(string $class): void
    {
        $this->actingAs($this->makeUser());
        $list = app($class);
        $table = $list->dataTable(app()->call([$list, 'query']));

        $definition = (new ReflectionProperty($table, 'columnDef'))->getValue($table);
        $whitelist = $definition['whitelist'] ?? '*';

        $this->assertIsArray($whitelist, "$class still lets the browser pick any column by name");

        foreach ($list->getColumns() as $column) {
            $attributes = $column->toArray();
            $this->assertContains($attributes['name'] ?? $attributes['data'], $whitelist);
        }

        $this->assertNotContains('client.user.password', $whitelist);
    }

    public function test_manage_jobs_ignores_a_hostile_column_name(): void
    {
        $user = $this->makeUser();
        $this->grant($user, 'job');
        $this->makeJob(1, 'NC', ['job_number' => 'AES0001-01']);
        $columns = ['id', 'job_number', 'client.user.password'];

        $request = function (string $term) use ($user, $columns) {
            app()->forgetInstance('datatables.request');

            return $this->actingAs($user)
                ->get('/job?'.$this->tableQuery($columns, ['columns' => array_map(fn ($c) => [
                    'data' => $c, 'name' => $c, 'searchable' => 'true', 'orderable' => 'true',
                    'search' => ['value' => $c === 'client.user.password' ? $term : '', 'regex' => 'false'],
                ], $columns)]), ['X-Requested-With' => 'XMLHttpRequest', 'Accept' => 'application/json']);
        };

        $this->assertSame(1, $request('$2y$NO-SUCH-HASH')->assertOk()->json('recordsFiltered'));
    }
}
