<?php

namespace App\Services;

use App\Enums\EmailKind;
use App\Jobs\SendDispatchedEmail;
use App\Models\EmailDispatch;
use Illuminate\Support\Facades\DB;

class EmailDispatcher
{
    private const SWEEP_AFTER_MINUTES = 15;

    /**
     * Records an email once. Returns the new row id, or null if the key already
     * exists. The caller queues the job after its transaction commits.
     */
    public function record(int $jobId, EmailKind $kind, string $dedupeKey): ?int
    {
        $inserted = DB::table('email_dispatches')->insertOrIgnore([
            'job_id' => $jobId,
            'kind' => $kind->value,
            'dedupe_key' => $dedupeKey,
            'status' => 'pending',
            'available_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $inserted === 1 ? (int) EmailDispatch::where('dedupe_key', $dedupeKey)->value('id') : null;
    }

    /**
     * Re-queues rows whose queue job was lost: overdue pending rows, and rows a
     * dead worker left claimed. Touching available_at stops the next run from
     * queuing the same row again.
     */
    public function sweep(): int
    {
        $count = 0;
        $stale = now()->subMinutes(SendDispatchedEmail::STALE_CLAIM_MINUTES);

        EmailDispatch::query()
            ->select('id')
            ->where(function ($query) use ($stale) {
                $query->where(function ($pending) {
                    $pending->where('status', 'pending')
                        ->where('available_at', '<', now()->subMinutes(self::SWEEP_AFTER_MINUTES));
                })->orWhere(function ($sending) use ($stale) {
                    $sending->where('status', 'sending')
                        ->where('claimed_at', '<', $stale)
                        ->where('available_at', '<', $stale);
                });
            })
            ->chunkById(200, function ($rows) use (&$count) {
                foreach ($rows as $row) {
                    EmailDispatch::whereKey($row->id)->update(['available_at' => now()]);
                    SendDispatchedEmail::dispatch($row->id);
                    $count++;
                }
            });

        return $count;
    }
}
