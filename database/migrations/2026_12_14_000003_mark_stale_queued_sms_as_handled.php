<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Old unsent rows may have piled up behind a failing send. Switching on the
 * queued sender must not email them all at once.
 */
return new class extends Migration
{
    public function up(): void
    {
        $total = 0;

        DB::table('queued_sms')
            ->select('id')
            ->where('is_sent', 0)
            ->where('created_at', '<', now()->subDays(7))
            ->chunkById(500, function ($rows) use (&$total) {
                $ids = $rows->pluck('id')->all();
                DB::table('queued_sms')->whereIn('id', $ids)->update(['is_sent' => 1]);
                $total += count($ids);

                // The ids are the only way to undo this, so they are logged.
                Log::info('Stale queued emails marked handled', ['ids' => $ids]);
            });

        Log::info('Stale queued emails total', ['count' => $total]);
    }

    public function down(): void
    {
        // Not reversible automatically: see the ids in the log.
    }
};
