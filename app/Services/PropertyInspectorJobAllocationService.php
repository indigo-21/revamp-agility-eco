<?php

namespace App\Services;

use App\Models\Booking;
use App\Models\Client;
use App\Models\ClientInstaller;
use App\Models\Job;
use App\Models\PropertyInspector;
use App\Models\SicknessHoliday;
use Carbon\Carbon;
use Illuminate\Support\Collection;

class PropertyInspectorJobAllocationService
{
    private const UNBOOKED_STATUS = 25;

    public $property_inspector;

    private static ?int $lastAllocatedPropertyInspectorId = null;
    private static ?string $lastAllocatedCertNo = null;

    /**
     * @return Collection|null a collection holding the chosen inspector, or null when nobody qualifies
     */
    public function PIAllocationProcess($request, $measure, $notFirmAvailable = false): ?Collection
    {
        // The same property keeps its inspector.
        $allocated = Job::with('propertyInspector')
            ->where('cert_no', $request->cert_no)
            ->first()
            ?->propertyInspector;

        if ($allocated) {
            $this->remember($allocated->id, $request);

            return $this->property_inspector = collect([$allocated]);
        }

        $postcode = self::getPostcode($request->postcode);

        $this->property_inspector = $this->candidates();

        // Postcode is the priority: only inspectors in the postcode pool proceed.
        // Each filter can empty the pool, which means nobody qualifies.
        self::postcodeLogic($postcode);
        self::jobTypeLogic($request);
        self::jobMeasureLogic($measure);
        // Client/installer constraints are temporarily disabled.
        // self::getClientInstallers($request, $measure, $notFirmAvailable);
        self::availabilityLogic($request, $measure);
        // Apply employment preference ordering (Employed -> Freelance -> Firm)
        self::employeePreferenceLogic($request);
        self::jobTypeRatingLogic($request);
        self::lowestNumberOfAllocatedLogic($request);

        if ($this->property_inspector->isEmpty()) {
            return null;
        }

        if ($this->property_inspector->count() > 1) {
            // get random property inspector from the pool.
            // If the previous job in this PHP process used a PI with a different cert_no,
            // prefer selecting a different PI while still keeping the same pipeline above.
            $candidate_pool = $this->property_inspector;

            if (
                self::$lastAllocatedPropertyInspectorId !== null
                && self::$lastAllocatedCertNo !== null
                && (string) $request->cert_no !== self::$lastAllocatedCertNo
            ) {
                $candidate_pool_without_previous = $candidate_pool
                    ->reject(fn($property_inspector) => $property_inspector->id === self::$lastAllocatedPropertyInspectorId)
                    ->values();

                if ($candidate_pool_without_previous->count() > 0) {
                    $candidate_pool = $candidate_pool_without_previous;
                }
            }

            self::allocateJob($candidate_pool->random());
        }

        $this->remember($this->property_inspector->first()->id, $request);

        return $this->property_inspector;
    }

    private function candidates(): Collection
    {
        // Everything the filters read is loaded here: this runs inside the
        // allocation lock, so queries must not grow with job history.
        return PropertyInspector::where('is_active', 1)
            // ->where('id_expiry', '>=', now())
            ->with([
                'propertyInspectorPostcodes.outwardPostcode',
                'propertyInspectorJobTypes',
                'propertyInspectorMeasures',
                'user',
            ])
            ->withCount(['job', 'job as unbooked_count' => fn($query) => $query->where('job_status_id', self::UNBOOKED_STATUS)])
            ->get()
            ->toBase();
    }

    private function remember(int $inspectorId, $request): void
    {
        self::$lastAllocatedPropertyInspectorId = $inspectorId;
        self::$lastAllocatedCertNo = (string) $request->cert_no;
    }

    public function getPostcode($request)
    {
        if (preg_match('/^([A-Za-z]+)[0-9]/', $request, $matches)) {
            return $matches[1];
        }
        return false;

    }

    public function getClientInstallers($request, $measure, $notFirmAvailable)
    {
        // getClientInstallers logic temporarily disabled per request.
        // This method left intentionally inert to avoid applying client/installer filtering.
        return;
    }

    public function postcodeLogic($postcode)
    {
        $this->property_inspector = $this->property_inspector->filter(function ($property_inspector) use ($postcode) {
            foreach ($property_inspector->propertyInspectorPostcodes as $inspector_postcode) {
                if ($inspector_postcode->outwardPostcode->name == $postcode) {
                    return true;
                }
            }
            return false;
        });
    }

    public function jobTypeLogic($request)
    {
        $property_inspector_pool = $this->property_inspector->filter(function ($property_inspector) use ($request) {
            foreach ($property_inspector->propertyInspectorJobTypes as $inspector_job_type) {
                if ($inspector_job_type->job_type_id == $request->job_type_id) {
                    return true;
                }
            }
            return false;
        });

        $this->property_inspector = $property_inspector_pool;
    }

    public function jobMeasureLogic($measure)
    {
        $measure_data = (new JobService)->getMeasure($measure);

        $property_inspector_pool = $this->property_inspector->filter(function ($property_inspector) use ($measure_data) {
            foreach ($property_inspector->propertyInspectorMeasures as $inspector_job_measure) {
                // if ($inspector_job_measure->measure_id == $measure_data->id && $inspector_job_measure->expiry >= now()) {
                if ($inspector_job_measure->measure_id == $measure_data->id ) {
                    return true;
                }
            }
            return false;
        });

        $this->property_inspector = $property_inspector_pool;
    }

    public function availabilityLogic($request, $measure)
    {
        $client = (new JobService)->getClient($request);
        $measure_data = (new JobService)->getMeasure($measure);

        $property_inspector_pool = $this->property_inspector->filter(function ($property_inspector) use ($request, $client, $measure_data) {
            // Prefer explicit job first-visit-by if provided on the request (numeric days).
            if (isset($request->first_visit_by) && is_numeric($request->first_visit_by)) {
                $days_available = (int) $request->first_visit_by;
            } else {
                $days_available = $client ? (int) $client->clientSlaMetric->job_deadline / 2 : 0;
            }
            // count available days from now to 7 days and reduce the count if the property inspector work_sun and work_sat is equals to 0
            for ($i = 1; $i < $days_available + 1; $i++) {
                $date = Carbon::now()->addDays($i);
                if ($property_inspector->work_sun == 0 && $date->isSunday()) {
                    $days_available--;
                }
                if ($property_inspector->work_sat == 0 && $date->isSaturday()) {
                    $days_available--;
                }
            }

            // apply the pi sick dates and booked_job dates

            $start_date = Carbon::now()->startOfDay()->toDateTimeString();
            $end_date = Carbon::now()->addDays($days_available)->endOfDay()->toDateTimeString();

            $booking_date = Job::where('job_status_id', 1)
                ->where('property_inspector_id', $property_inspector->id)
                ->whereBetween('schedule_date', [$start_date, $end_date])
                ->count();

            $days_available -= $booking_date;

            // $sicknessHolidays = SicknessHoliday::where('property_inspector_id', $property_inspector->id)
            //     ->whereBetween('start_date', [$start_date, $end_date])
            //     ->orWhereBetween('end_date', [$start_date, $end_date])
            //     ->count();

            // $days_available -= $sicknessHolidays;

            // apply the pi unbooked_jobs dates
            $total_available_days = $days_available * $property_inspector->hours_spent - $property_inspector->unbooked_count;

            // check if the total available days is greater than the measure duration and positive
            if ($total_available_days > 0 && $total_available_days >= $measure_data->measure_duration) {
                return true;
            } else {
                return false;
            }

        });

        $this->property_inspector = $property_inspector_pool;
    }

    public function jobTypeRatingLogic($request)
    {
        // filter the property inspector with the highest rating and remove the lowest rating, if the property inspectors have same rating store in the $this->property_inspector pool
        $highest_rating = $this->property_inspector->max(function ($property_inspector) use ($request) {
            foreach ($property_inspector->propertyInspectorJobTypes as $inspector_job_type) {
                if ($inspector_job_type->job_type_id == $request->job_type_id) {
                    return $inspector_job_type->rating ?? 0;
                }
            }
            return 0;
        });

        $property_inspector_pool = $this->property_inspector->filter(function ($property_inspector) use ($request, $highest_rating) {
            foreach ($property_inspector->propertyInspectorJobTypes as $inspector_job_type) {
                if ($inspector_job_type->job_type_id == $request->job_type_id && $inspector_job_type->rating == $highest_rating) {
                    return true;
                }
            }
            return false;
        });

        $this->property_inspector = $property_inspector_pool;
    }

    public function employeePreferenceLogic($request)
    {
        // Preference order: Employed (account_level_id 7), Freelance (8), Firm (6)
        $preferenceOrder = [7, 8, 6];

        foreach ($preferenceOrder as $levelId) {
            $property_inspector_pool = $this->property_inspector->filter(function ($property_inspector) use ($levelId) {
                return $property_inspector->user?->account_level_id == $levelId;
            });

            if ($property_inspector_pool->count() == 1) {
                self::allocateJob($property_inspector_pool->first());
                return;
            } else if ($property_inspector_pool->count() > 0) {
                $this->property_inspector = $property_inspector_pool;
                return;
            }
        }
        // If none matched, leave pool unchanged (could be empty)
    }

    public function lowestNumberOfAllocatedLogic($request)
    {

        $job_count = $this->property_inspector->mapWithKeys(fn($property_inspector) => [
            $property_inspector->id => $property_inspector->job_count
        ]);

        $lowest_job_count = $job_count->min();
        $property_inspector_pool = $this->property_inspector->filter(function ($property_inspector) use ($job_count, $lowest_job_count) {
            return $job_count[$property_inspector->id] == $lowest_job_count;
        });

        $this->property_inspector = $property_inspector_pool;
    }

    public function allocateJob($property_inspector)
    {
        // Ensure $this->property_inspector is always a collection
        $this->property_inspector = collect([$property_inspector]);
    }
}