<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\MassPrunable;
use Illuminate\Database\Eloquent\Model;

/** One row per change received from the app: applied, or held for someone to look at. */
class TempSyncLogs extends Model
{
    use MassPrunable;

    protected $fillable = ['user_id', 'hash', 'status', 'reason', 'sql_query'];

    public function prunable(): Builder
    {
        return static::where('status', 'applied')->where('created_at', '<', now()->subDays(30));
    }
}
