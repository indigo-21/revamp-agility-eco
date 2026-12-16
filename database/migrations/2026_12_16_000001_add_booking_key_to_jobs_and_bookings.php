<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A job matches its bookings by "booking_key": the job number without its
 * "-01" suffix, last 10 characters. The database computes it, so uploads and
 * app sync need no change and there is nothing to backfill.
 * Virtual (not stored): no table rebuild, only the index is built.
 * Works on MySQL 8 and MariaDB 10.2+.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('jobs', 'booking_key')) {
            DB::statement('ALTER TABLE jobs ADD COLUMN booking_key VARCHAR(10) GENERATED ALWAYS AS (RIGHT(LEFT(job_number, CHAR_LENGTH(job_number) - 3), 10)) VIRTUAL, ADD INDEX jobs_booking_key_idx (booking_key)');
        }

        if (! Schema::hasColumn('bookings', 'booking_key')) {
            DB::statement("ALTER TABLE bookings ADD COLUMN booking_key VARCHAR(10) GENERATED ALWAYS AS (RIGHT(IF(job_number REGEXP '-[0-9]{2}\$', LEFT(job_number, CHAR_LENGTH(job_number) - 3), job_number), 10)) VIRTUAL, ADD INDEX bookings_booking_key_outcome_idx (booking_key, booking_outcome, booking_date)");
        }
    }

    public function down(): void
    {
        foreach (['jobs' => 'jobs_booking_key_idx', 'bookings' => 'bookings_booking_key_outcome_idx'] as $table => $index) {
            if (Schema::hasColumn($table, 'booking_key')) {
                DB::statement("ALTER TABLE {$table} DROP INDEX {$index}, DROP COLUMN booking_key");
            }
        }
    }
};
