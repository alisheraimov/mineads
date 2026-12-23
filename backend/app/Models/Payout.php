<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Payout extends Model
{
    use HasFactory;

    protected $guarded = [];

    protected $hidden = ['destination_encrypted'];

    public function payoutMethod(): BelongsTo
    {
        return $this->belongsTo(PublisherPayoutMethod::class);
    }

    public function publisherAccount(): BelongsTo
    {
        return $this->belongsTo(PublisherAccount::class);
    }

    public function revision(): string
    {
        $fields = ['id', 'status', 'updated_at', 'payout_method_id', 'destination_encrypted', 'external_reference', 'paid_at', 'reason', 'internal_note'];

        return hash('sha256', serialize(array_map(fn ($field) => $this->getRawOriginal($field), $fields)));
    }

    protected function casts(): array
    {
        return [
            'destination_encrypted' => 'encrypted:array',
            'period_start' => 'datetime',
            'period_end' => 'datetime',
            'paid_at' => 'datetime',
        ];
    }
}
