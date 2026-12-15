<?php

namespace Tests\Feature\Web;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Support\BuildsDomain;
use Tests\Support\GrantsNavigation;
use Tests\TestCase;

class JobListTest extends TestCase
{
    use BuildsDomain, GrantsNavigation, RefreshDatabase;

    private const COLUMNS = ['id', 'job_number', 'job_status_id', 'booked_date', 'postcode'];

    private function booking(string $jobNumber, string $outcome, string $date, int $age): void
    {
        DB::table('bookings')->insert([
            'job_number' => $jobNumber,
            'user_id' => $this->makeUser()->id,
            'property_inspector_id' => DB::table('property_inspectors')->value('id')
                ?? DB::table('property_inspectors')->where('user_id', $this->makeInspector()->id)->value('id'),
            'booking_outcome' => $outcome,
            'booking_date' => $date,
            'created_at' => now()->subDays($age),
            'updated_at' => now()->subDays($age),
        ]);
    }

    private function table(array $extra = []): TestResponse
    {
        $user = $this->makeUser();
        $this->grant($user, 'job');
        app()->forgetInstance('datatables.request');

        return $this->actingAs($user)
            ->get('/job?'.$this->tableQuery(self::COLUMNS, $extra), ['X-Requested-With' => 'XMLHttpRequest', 'Accept' => 'application/json'])
            ->assertOk();
    }

    private function csv(): string
    {
        $user = $this->makeUser();
        $this->grant($user, 'job');
        app()->forgetInstance('datatables.request');

        return $this->actingAs($user)->post('/job/export/csv', [])->assertOk()->streamedContent();
    }

    private function bookingQueries(callable $request): int
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $request();
        DB::disableQueryLog();

        return count(array_filter(DB::getQueryLog(), fn ($q) => str_contains($q['query'], 'from `bookings`')));
    }

    public function test_booked_date_is_the_newest_booking_of_the_job_group(): void
    {
        $this->makeJob(1, 'NC', ['job_number' => 'AES0001-01']);
        $this->makeJob(1, 'NC', ['job_number' => 'AES0002-01']);
        $this->booking('AES0001-02', 'Booked', '2026-01-05 09:00:00', 5);
        $this->booking('AES0001', 'Booked', '2026-02-05 09:00:00', 2);
        $this->booking('AES0001-01', 'No Show', '2026-03-05 09:00:00', 1);

        $rows = $this->table()->json('data');

        $this->assertSame(['2026-02-05 09:00:00', 'N/A'], array_column($rows, 'booked_date'));
        $this->assertStringContainsString('"2026-02-05 09:00:00"', $this->csv());
    }

    public function test_bookings_are_looked_up_once_for_the_table_and_the_export(): void
    {
        foreach (range(1, 8) as $n) {
            $this->makeJob(1, 'NC', ['job_number' => "AES000{$n}-01"]);
        }

        $this->assertSame(1, $this->bookingQueries(fn () => $this->table()));
        $this->assertSame(1, $this->bookingQueries(fn () => $this->csv()));
    }

    public function test_jobs_without_the_aes_prefix_still_find_their_booking(): void
    {
        $this->makeJob(1, 'NC', ['job_number' => '0000006711-01']);
        $this->booking('AES0000006711', 'Booked', '2026-02-05 09:00:00', 2);

        $this->assertSame(['2026-02-05 09:00:00'], array_column($this->table()->json('data'), 'booked_date'));
    }

    public function test_sorting_by_booked_date_orders_jobs_by_their_newest_booked_date(): void
    {
        foreach (['AES0000000001' => '2026-03-01 09:00:00', 'AES0000000002' => '2026-01-01 09:00:00', 'AES0000000003' => '2026-02-01 09:00:00'] as $number => $date) {
            $this->makeJob(1, 'NC', ['job_number' => "{$number}-01"]);
            $this->booking($number, 'Booked', $date, 1);
        }
        $this->makeJob(1, 'NC', ['job_number' => 'AES0000000004-01']);

        $asc = array_column($this->table(['order' => [['column' => 3, 'dir' => 'asc']]])->json('data'), 'booked_date');
        $desc = array_column($this->table(['order' => [['column' => 3, 'dir' => 'desc']]])->json('data'), 'booked_date');

        $this->assertSame(['N/A', '2026-01-01 09:00:00', '2026-02-01 09:00:00', '2026-03-01 09:00:00'], $asc);
        $this->assertSame(['2026-03-01 09:00:00', '2026-02-01 09:00:00', '2026-01-01 09:00:00', 'N/A'], $desc);
    }

    public function test_column_search_still_works(): void
    {
        $this->makeJob(1, 'NC', ['job_number' => 'AES0001-01']);

        $this->assertCount(1, $this->table(['search' => ['value' => 'AB1 2CD', 'regex' => 'false']])->json('data'));
        $this->assertCount(1, $this->table(['search' => ['value' => 'Status 1', 'regex' => 'false']])->json('data'));
    }
}
