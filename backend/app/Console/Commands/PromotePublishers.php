<?php

namespace App\Console\Commands;

use App\Models\PublisherAccount;
use App\Models\PublisherTrustTier;
use App\Models\RawImpressionEvent;
use App\Services\PublisherAbuseService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class PromotePublishers extends Command
{
    protected $signature = 'publishers:promote';

    protected $description = 'Promote qualifying publishers by one trust tier';

    public function handle(PublisherAbuseService $audit): int
    {
        PublisherAccount::where('automatic_promotion', true)->where('status', 'active')->whereNull('serving_paused_at')->whereNull('review_hold_at')->whereNotNull('tier_entered_at')->chunkById(100, function ($publishers) use ($audit): void {
            foreach ($publishers as $publisher) {
                DB::transaction(function () use ($publisher, $audit): void {
                    $p = PublisherAccount::lockForUpdate()->findOrFail($publisher->id);
                    if (! $p->automatic_promotion || $p->status !== 'active' || $p->serving_paused_at || $p->review_hold_at || $p->user?->status !== 'active') {
                        return;
                    }
                    $current = PublisherTrustTier::find($p->publisher_trust_tier_id);
                    $next = $current ? PublisherTrustTier::where('is_active', true)->where('position', '>', $current->position)->orderBy('position')->first() : null;
                    if (! $next || now()->lt($p->tier_entered_at->copy()->addDays($next->minimum_days))) {
                        return;
                    }
                    $q = RawImpressionEvent::where('publisher_account_id', $p->id)->where('received_at', '>', $p->tier_entered_at)->where(function ($query): void {
                        $query->where('validation_status', 'valid')->orWhere(function ($query): void {
                            $query->where('validation_status', 'invalid')->whereIn('invalid_reason', config('publisher-trust.suspicious_reasons'));
                        });
                    });
                    $valid = (clone $q)->where('validation_status', 'valid')->count();
                    $total = (clone $q)->count();
                    $invalid = (clone $q)->where('validation_status', 'invalid')->whereIn('invalid_reason', config('publisher-trust.suspicious_reasons'))->count();
                    if ($valid < max(1, $next->minimum_valid_impressions) || ! $total || $invalid * 100 >= $total * $next->maximum_invalid_percent) {
                        return;
                    }
                    $p->update(['publisher_trust_tier_id' => $next->id, 'tier_entered_at' => now(), 'trust_version' => $p->trust_version + 1]);
                    $audit->record($p, 'publisher_auto_promoted', ['from' => $current->id, 'to' => $next->id, 'valid' => $valid, 'evaluated' => $total, 'suspicious_invalid' => $invalid]);
                }, 3);
            }
        });

        return self::SUCCESS;
    }
}
