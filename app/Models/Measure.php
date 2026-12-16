<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class Measure extends Model
{
    use HasFactory, SoftDeletes;

    protected $fillable = [
        'measure_cat',
        'cert_description',
        'cert_required',
        'measure_min_qual',
        'measure_duration',
        'cert_remediation_advice',
    ];

    public function client_measure()
    {
        return $this->hasMany(ClientMeasure::class);
    }
}
