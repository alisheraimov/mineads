<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class PublisherAccount extends Model
{
    use HasFactory;

    protected $guarded = [];

    protected static function booted(): void
    {
        static::creating(function (self $publisher): void {
            $publisher->publisher_trust_tier_id ??= PublisherTrustTier::where('is_default', true)->where('is_active', true)->value('id');
        });
    }

    protected function casts(): array
    {
        return ['tier_entered_at' => 'datetime', 'paused_at' => 'datetime', 'pause_evidence' => 'array', 'automatic_promotion' => 'boolean', 'outstanding_charge_micros' => 'integer', 'trust_version' => 'integer'];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function servers(): HasMany
    {
        return $this->hasMany(Server::class);
    }

    public function payoutMethod(): HasOne
    {
        return $this->hasOne(PublisherPayoutMethod::class);
    }
}
