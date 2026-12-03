<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class PublisherTrustTier extends Model
{
    use HasFactory;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['is_default' => 'boolean', 'is_active' => 'boolean', 'hourly_impressions' => 'integer', 'daily_impressions' => 'integer', 'daily_charge_micros' => 'integer', 'minimum_days' => 'integer', 'minimum_valid_impressions' => 'integer', 'maximum_invalid_percent' => 'float'];
    }
}
