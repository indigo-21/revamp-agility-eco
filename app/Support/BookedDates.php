<?php

namespace App\Support;

use App\Models\Booking;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class BookedDates
{
    /**
     * Sets latest_booked_date on each job: the booking date of the newest
     * "Booked" booking of the same job (same booking_key). One indexed query
     * for the whole batch.
     */
    public static function attach(Collection $jobs): Collection
    {
        $keys = $jobs->map(fn ($job) => self::key($job))->filter()->unique()->values();

        $bookings = $keys->isEmpty() ? collect() : Booking::query()
            ->where('booking_outcome', 'Booked')
            ->whereIn('booking_key', $keys)
            ->latest()
            ->get(['booking_key', 'booking_date', 'created_at'])
            ->groupBy(fn ($booking) => strtolower((string) $booking->booking_key));

        foreach ($jobs as $job) {
            $key = self::key($job);

            $job->setAttribute('latest_booked_date', $key === null ? null : $bookings->get(strtolower($key))?->first()?->booking_date);
        }

        return $jobs;
    }

    /** For "order by booked date": the newest Booked booking date of the job in the outer query. */
    public static function newestForOrdering(): Builder
    {
        return DB::table('bookings')
            ->selectRaw('MAX(booking_date)')
            ->where('booking_outcome', 'Booked')
            ->whereColumn('bookings.booking_key', 'jobs.booking_key');
    }

    /** Same value the database keeps in jobs.booking_key: job number without "-01", last 10 characters. */
    private static function key($job): ?string
    {
        $number = (string) $job->job_number;

        return strlen($number) > 3 ? substr(substr($number, 0, -3), -10) : null;
    }
}
