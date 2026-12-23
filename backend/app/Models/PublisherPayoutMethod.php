<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PublisherPayoutMethod extends Model
{
    use HasFactory;

    protected $guarded = [];

    protected $hidden = ['details_encrypted'];

    protected function casts(): array
    {
        return ['details_encrypted' => 'encrypted:array', 'verified_at' => 'datetime', 'version' => 'integer'];
    }

    public function publisherAccount(): BelongsTo
    {
        return $this->belongsTo(PublisherAccount::class);
    }
}
