<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;

class Job extends Model
{
    use HasFactory, SoftDeletes;

    /**
     * If the logged-in user is a Firm Admin/Firm Agent AND their access level has
     * `firm_data_only` enabled, restrict jobs to those whose allocated PI has
     * `property_inspectors.pi_employer` matching the user's `organisation`.
     */
    public function scopeFirmDataOnly(Builder $query, ?User $user = null): Builder
    {
        $user = $user ?: auth()->user();

        if (! $user || ! $user->relationLoaded('accountLevel') && ! $user->accountLevel) {
            return $query;
        }

        $accountLevelName = $user->accountLevel?->name;
        $isFirmRole = in_array($accountLevelName, ['Firm Admin', 'Firm Agent'], true);

        if (! $isFirmRole) {
            return $query;
        }

        if (! (bool) ($user->accountLevel?->firm_data_only ?? false)) {
            return $query;
        }

        $organisation = trim((string) ($user->organisation ?? ''));
        if ($organisation === '') {
            return $query->whereRaw('1 = 0');
        }

        return $query->whereHas('propertyInspector', function ($q) use ($organisation) {
            $q->where('pi_employer', $organisation);
        });
    }

    public function property(): HasOne
    {
        return $this->hasOne(Property::class);
    }

    public function customer(): HasOne
    {
        return $this->hasOne(Customer::class);
    }

    public function jobMeasure(): HasOne
    {
        return $this->hasOne(JobMeasure::class);
    }

    public function installer(): BelongsTo
    {
        return $this->belongsTo(Installer::class);
    }

    public function jobType(): BelongsTo
    {
        return $this->belongsTo(JobType::class);
    }

    public function scheme(): BelongsTo
    {
        return $this->belongsTo(Scheme::class);
    }

    public function jobStatus(): BelongsTo
    {
        return $this->belongsTo(JobStatus::class);
    }

    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class);
    }

    public function propertyInspector(): BelongsTo
    {
        return $this->belongsTo(PropertyInspector::class);
    }

    public function completedJobs(): HasMany
    {
        return $this->hasMany(CompletedJob::class);
    }

    public function remediation(): HasMany
    {
        return $this->hasMany(Remediation::class);
    }

    public function groupRemediation(): HasMany
    {
        return $this->hasMany(Remediation::class)
            ->groupBy('created_at');
    }

    public function invoiceStatus(): BelongsTo
    {
        return $this->belongsTo(InvoiceStatus::class);
    }

    public function getRelatedBookingsAttribute()
    {
        $baseJobNumber = preg_replace('/-\d+$/', '', $this->job_number);

        return Booking::where('job_number', $baseJobNumber)->get();
    }
}
