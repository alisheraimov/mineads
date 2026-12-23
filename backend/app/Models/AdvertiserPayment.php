<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AdvertiserPayment extends Model
{
    use HasFactory;

    protected $guarded = [];

    protected $hidden = ['receipt_path', 'review_history'];

    protected function casts(): array
    {
        return [
            'submitted_amount_micros' => 'integer',
            'received_amount_micros' => 'integer',
            'reviewed_at' => 'datetime',
            'review_history' => 'array',
        ];
    }

    public function advertiserAccount(): BelongsTo
    {
        return $this->belongsTo(AdvertiserAccount::class);
    }
}
