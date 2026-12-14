<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('queued_sms', function (Blueprint $table) {
            $table->index(['is_sent', 'id']);
        });
    }

    public function down(): void
    {
        Schema::table('queued_sms', function (Blueprint $table) {
            $table->dropIndex(['is_sent', 'id']);
        });
    }
};
