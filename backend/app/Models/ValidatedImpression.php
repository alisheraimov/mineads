<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class ValidatedImpression extends Model
{
    use HasFactory;

    public $timestamps = false;

    protected $guarded = [];

    protected static function booted(): void
    {
        static::addGlobalScope('unreversed', fn (Builder $query) => $query->whereNull($query->qualifyColumn('reversal_event_id')));
    }

    protected function casts(): array
    {
        return [
            'validated_at' => 'datetime',
        ];
    }
}
