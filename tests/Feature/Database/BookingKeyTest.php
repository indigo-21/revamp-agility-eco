<?php

namespace Tests\Feature\Database;

use App\Models\Job;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\BuildsDomain;
use Tests\TestCase;

class BookingKeyTest extends TestCase
{
    use BuildsDomain, RefreshDatabase;

    private function booking(string $jobNumber): int
    {
        $user = $this->makeInspector();

        return $this->row('bookings', [
            'job_number' => $jobNumber,
            'booking_outcome' => 'Booked',
            'user_id' => $user->id,
            'property_inspector_id' => DB::table('property_inspectors')->where('user_id', $user->id)->value('id'),
            'booking_date' => now(),
            'booking_notes' => '',
        ]);
    }

    public function test_the_database_derives_the_key_for_jobs_and_bookings(): void
    {
        $job = $this->makeJob(1, 'NC', ['job_number' => 'AES0000017758-02']);
        $odd = $this->makeJob(1, 'NC', ['job_number' => '0000006711-01']);
        $booking = $this->booking('AES0000017758');
        $oddBooking = $this->booking('AES0000006711');

        $this->assertSame('0000017758', DB::table('jobs')->where('id', $job->id)->value('booking_key'));
        $this->assertSame('0000017758', DB::table('bookings')->where('id', $booking)->value('booking_key'));
        $this->assertSame(
            DB::table('jobs')->where('id', $odd->id)->value('booking_key'),
            DB::table('bookings')->where('id', $oddBooking)->value('booking_key'),
            'the job without the AES prefix must still match its booking',
        );
    }

    public function test_a_changed_job_number_updates_the_key(): void
    {
        $job = $this->makeJob(1, 'NC', ['job_number' => 'AES0000000001-01']);
        Job::whereKey($job->id)->update(['job_number' => 'AES0000000002-01']);

        $this->assertSame('0000000002', DB::table('jobs')->where('id', $job->id)->value('booking_key'));
    }
}
