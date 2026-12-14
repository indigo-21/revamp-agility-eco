<?php

namespace Tests\Feature\Web;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Support\BuildsDomain;
use Tests\Support\GrantsNavigation;
use Tests\TestCase;

class ServerListTest extends TestCase
{
    use BuildsDomain, GrantsNavigation, RefreshDatabase;

    private const ACCOUNT = ['job_number', 'job_status', 'client', 'cert_no', 'umr', 'inspector', 'address', 'close_date', 'invoice_status', 'action'];

    private const BOOKING = ['job_number', 'inspector', 'first_visit_by', 'last_update', 'elapsed'];

    private const REMOVE = ['job_number', 'job_status', 'last_update'];

    private function table(string $page, array $columns, array $extra = []): TestResponse
    {
        $user = $this->makeUser();
        $this->grant($user, $page);

        // Yajra keeps the first request it saw; each real request is its own process.
        app()->forgetInstance('datatables.request');

        return $this->actingAs($user)
            ->get("/{$page}?".$this->tableQuery($columns, $extra), ['X-Requested-With' => 'XMLHttpRequest', 'Accept' => 'application/json']);
    }

    private function search(string $term): array
    {
        return ['search' => ['value' => $term, 'regex' => 'false']];
    }

    private function inspectorId(string $firstname): int
    {
        $user = $this->makeInspector(['firstname' => $firstname, 'lastname' => 'Surveyor']);

        return (int) DB::table('property_inspectors')->where('user_id', $user->id)->value('id');
    }

    private function invoiceStatuses(): void
    {
        DB::table('invoice_statuses')->insertOrIgnore([['id' => 1, 'name' => 'Needs Creating'], ['id' => 2, 'name' => 'Created']]);
    }

    private function accountJob(int $n, array $overrides = []): void
    {
        $this->invoiceStatuses();
        $this->makeJob(1, 'NC', $overrides + ['job_number' => sprintf('AES%04d-01', $n), 'invoice_status_id' => 1]);
    }

    private function numbers(TestResponse $response): array
    {
        return array_column($response->assertOk()->json('data'), 'job_number');
    }

    public function test_account_reconciliation_sends_one_page_of_all_matching_jobs(): void
    {
        foreach (range(1, 12) as $n) {
            $this->accountJob($n);
        }
        $this->makeJob(1);

        $response = $this->table('account-reconciliation', self::ACCOUNT);

        $this->assertCount(10, $this->numbers($response));
        $this->assertSame(12, $response->json('recordsTotal'));
    }

    public function test_export_request_returns_every_matching_row(): void
    {
        foreach (range(1, 12) as $n) {
            $this->accountJob($n);
        }

        $this->assertCount(12, $this->numbers($this->table('account-reconciliation', self::ACCOUNT, ['length' => -1])));
    }

    public function test_account_reconciliation_keeps_its_filters(): void
    {
        $this->accountJob(1);
        $this->accountJob(2, ['invoice_status_id' => 2]);
        $clientId = DB::table('jobs')->where('job_number', 'AES0002-01')->value('client_id');

        $this->assertSame(['AES0002-01'], $this->numbers($this->table('account-reconciliation', self::ACCOUNT, ['invoice_status_id' => 1])));
        $this->assertSame(['AES0001-01'], $this->numbers($this->table('account-reconciliation', self::ACCOUNT, ['invoice_status_id' => 2])));
        $this->assertSame(['AES0002-01'], $this->numbers($this->table('account-reconciliation', self::ACCOUNT, ['client_name' => $clientId])));
    }

    public function test_account_reconciliation_searches_the_shown_text(): void
    {
        $this->accountJob(1, ['property_inspector_id' => $this->inspectorId('Zara')]);
        $this->accountJob(2);
        DB::table('properties')->where('job_id', DB::table('jobs')->where('job_number', 'AES0002-01')->value('id'))->update(['address1' => 'Mill Lane']);

        foreach (['Zara Surveyor' => 'AES0001-01', 'Mill Lane' => 'AES0002-01', 'AES0001' => 'AES0001-01'] as $term => $expected) {
            $this->assertSame([$expected], $this->numbers($this->table('account-reconciliation', self::ACCOUNT, $this->search($term))), $term);
        }
        $this->assertSame([], $this->numbers($this->table('account-reconciliation', self::ACCOUNT, $this->search('nothing-here'))));
    }

    public function test_account_reconciliation_sorts_by_a_related_column(): void
    {
        $this->accountJob(1, ['property_inspector_id' => $this->inspectorId('Zara')]);
        $this->accountJob(2, ['property_inspector_id' => $this->inspectorId('Adam')]);

        $response = $this->table('account-reconciliation', self::ACCOUNT, ['order' => [['column' => 5, 'dir' => 'asc']]]);

        $this->assertSame(['AES0002-01', 'AES0001-01'], $this->numbers($response));
    }

    public function test_account_reconciliation_page_shows_the_count_without_loading_rows(): void
    {
        $this->accountJob(1);
        $this->accountJob(2);
        $user = $this->makeUser();
        $this->grant($user, 'account-reconciliation');

        $this->actingAs($user)->get('/account-reconciliation')
            ->assertOk()
            ->assertSee('<h3>2</h3>', false)
            ->assertDontSee('AES0001-01');
    }

    public function test_query_count_does_not_grow_with_rows(): void
    {
        $user = $this->makeUser();
        $this->grant($user, 'account-reconciliation');
        $url = '/account-reconciliation?'.$this->tableQuery(self::ACCOUNT);

        $count = function () use ($user, $url): int {
            app()->forgetInstance('datatables.request');
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->actingAs($user->fresh())->get($url, ['X-Requested-With' => 'XMLHttpRequest'])->assertOk();
            DB::disableQueryLog();

            return count(DB::getQueryLog());
        };

        $this->accountJob(1);
        $this->accountJob(2);
        $withTwo = $count();

        foreach (range(3, 8) as $n) {
            $this->accountJob($n);
        }

        $this->assertSame($withTwo, $count());
    }

    public function test_booking_exception_lists_overdue_jobs_only_and_searches_the_inspector(): void
    {
        $this->makeJob(2, 'NC', ['job_number' => 'AES0001-01', 'first_visit_by' => now()->subDays(3), 'property_inspector_id' => $this->inspectorId('Zara')]);
        $this->makeJob(2, 'NC', ['job_number' => 'AES0002-01', 'first_visit_by' => now()->subDays(9)]);
        $this->makeJob(2, 'NC', ['job_number' => 'AES0003-01', 'first_visit_by' => now()->addDays(3)]);

        $response = $this->table('booking-exception', self::BOOKING);
        $this->assertSame(['AES0001-01', 'AES0002-01'], $this->numbers($response));
        $this->assertSame('3 days ago', $response->json('data.0.elapsed'));

        $this->assertSame(['AES0001-01'], $this->numbers($this->table('booking-exception', self::BOOKING, $this->search('Zara'))));
    }

    public function test_remove_job_exception_lists_its_statuses_only(): void
    {
        $this->makeJob(28, 'NC', ['job_number' => 'AES0001-01']);
        $this->makeJob(1, 'NC', ['job_number' => 'AES0002-01']);

        $response = $this->table('remove-job-exception', self::REMOVE);

        $this->assertSame(['AES0001-01'], $this->numbers($response));
        $this->assertStringContainsString('Status 28', $response->json('data.0.job_status'));
    }

    public function test_the_browser_cannot_search_or_sort_by_other_tables_columns(): void
    {
        $this->accountJob(1, ['property_inspector_id' => $this->inspectorId('Zara')]);
        $this->accountJob(2, ['property_inspector_id' => $this->inspectorId('Adam')]);
        $this->makeJob(28, 'NC', ['job_number' => 'AES0003-01', 'property_inspector_id' => $this->inspectorId('Yara'), 'first_visit_by' => now()->subDay()]);

        $pages = [
            'account-reconciliation' => [self::ACCOUNT, 'client.user.password'],
            'booking-exception' => [self::BOOKING, 'propertyInspector.user.email'],
            'remove-job-exception' => [self::REMOVE, 'client.user.password'],
        ];

        foreach ($pages as $page => [$columns, $secret]) {
            $term = str_ends_with($secret, 'password') ? '$2y$' : '@example.test';
            $response = $this->table($page, [...$columns, $secret], $this->search($term));

            $this->assertSame([], $this->numbers($response), "{$page} searched {$secret}");
        }

        // A sort on a column that is not allowed is ignored, leaving job id order.
        $response = $this->table('account-reconciliation', [...self::ACCOUNT, 'client.user.password'], [
            'order' => [['column' => count(self::ACCOUNT), 'dir' => 'desc']],
        ]);
        $this->assertSame(['AES0001-01', 'AES0002-01'], $this->numbers($response));
    }

    public function test_rows_with_equal_sort_values_keep_one_order_across_pages(): void
    {
        $this->accountJob(1);

        DB::enableQueryLog();
        $this->table('account-reconciliation', self::ACCOUNT, ['order' => [['column' => 8, 'dir' => 'asc']]])->assertOk();
        DB::disableQueryLog();

        $sql = collect(DB::getQueryLog())->pluck('query')->first(fn ($q) => str_contains($q, 'from `jobs`') && str_contains($q, 'order by'));
        $this->assertStringContainsString('`jobs`.`id` asc limit', $sql);
    }
}
