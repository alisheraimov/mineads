<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class CountryRate extends Model
{
    use HasFactory;

    protected $guarded = [];

    public static function forCountry(?string $country): ?self
    {
        return self::query()
            ->where('country_code', $country)
            ->orWhereNull('country_code')
            ->orderByRaw('country_code IS NULL')
            ->first();
    }
}
