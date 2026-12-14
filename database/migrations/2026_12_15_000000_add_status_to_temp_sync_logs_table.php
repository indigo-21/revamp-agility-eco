<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('temp_sync_logs', function (Blueprint $table) {
            $table->unsignedBigInteger('user_id')->nullable();
            $table->char('hash', 64)->nullable();
            $table->string('status', 20)->nullable();
            $table->string('reason')->nullable();
            $table->index(['user_id', 'hash']);
        });

        // Anything still waiting was never checked, so it is kept and not run.
        DB::table('temp_sync_logs')->update(['status' => 'held', 'reason' => 'pending at upgrade']);
    }

    public function down(): void
    {
        Schema::table('temp_sync_logs', function (Blueprint $table) {
            $table->dropIndex(['user_id', 'hash']);
            $table->dropColumn(['user_id', 'hash', 'status', 'reason']);
        });
    }
};
