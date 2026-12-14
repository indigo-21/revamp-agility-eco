<?php

namespace App\Models;

use App\Enums\EmailKind;
use Illuminate\Database\Eloquent\Model;

class EmailDispatch extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'kind' => EmailKind::class,
            'available_at' => 'datetime',
            'claimed_at' => 'datetime',
            'sent_at' => 'datetime',
        ];
    }
}
