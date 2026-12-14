<?php

namespace App\Support;

use App\Models\Booking;
use Illuminate\Support\Collection;

class BookedDates
{
    /**
     * Sets latest_booked_date on each job: the booking date of the newest
     * "Booked" booking whose job number contains the job's group. One query
     * for the whole batch.
     */
    public static function attach(Collection $jobs): Collection
    {
        $groups = $jobs->map(fn ($job) => self::group($job))->filter()->unique()->values();

        $bookings = $groups->isEmpty() ? collect() : Booking::query()
            ->where('booking_outcome', 'Booked')
            ->where(function ($query) use ($groups) {
                foreach ($groups as $group) {
                    $query->orWhere('job_number', 'like', "%{$group}%");
                }
            })
            ->latest()
            ->get(['job_number', 'booking_date', 'created_at']);

        foreach ($jobs as $job) {
            $group = self::group($job);

            $job->setAttribute('latest_booked_date', $group === null ? null : $bookings->first(
                fn ($booking) => stripos((string) $booking->job_number, $group) !== false
            )?->booking_date);
        }

        return $jobs;
    }

    /** The job number without its "-01" style suffix. */
    private static function group($job): ?string
    {
        $number = (string) $job->job_number;

        return strlen($number) > 3 ? substr($number, 0, -3) : null;
    }
}
