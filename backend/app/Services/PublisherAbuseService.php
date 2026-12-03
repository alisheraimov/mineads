<?php

namespace App\Services;

use App\Models\AdminUserEvent;
use App\Models\PublisherAccount;
use App\Models\RawImpressionEvent;
use App\Models\User;
use Illuminate\Support\Facades\DB;

class PublisherAbuseService
{
    public function record(PublisherAccount $p, string $action, array $details, ?User $actor = null): void
    {
        AdminUserEvent::create(['user_id' => $p->user_id, 'actor_id' => $actor?->id, 'action' => $action, 'details' => $details]);
    }

    /** Caller holds the publisher lock. Distinct deliveries prevent repeated retries inflating evidence. */
    public function overreport(PublisherAccount $p, object $r): void
    {
        if (! $r->overreported_at) {
            DB::table('publisher_delivery_reservations')->where('id', $r->id)->update(['overreported_at' => now()]);
        }
        $count = DB::table('publisher_delivery_reservations')->where('publisher_account_id', $p->id)->where('overreported_at', '>=', now()->subMinutes(config('publisher-trust.overreport_minutes')))->count();
        if ($count >= config('publisher-trust.overreport_deliveries')) {
            $this->pause($p, 'reservation_overreporting', ['distinct_deliveries' => $count, 'minutes' => config('publisher-trust.overreport_minutes')]);
        }
    }

    public function evaluate(PublisherAccount $p): void
    {
        if ($p->review_hold_at) {
            return;
        }
        $q = RawImpressionEvent::where('publisher_account_id', $p->id)->where('validated_at', '>=', now()->subMinutes(config('publisher-trust.invalid_minutes')))->where(function ($query): void {
            $query->where('validation_status', 'valid')->orWhere(function ($query): void {
                $query->where('validation_status', 'invalid')->whereIn('invalid_reason', config('publisher-trust.suspicious_reasons'));
            });
        });
        $total = (clone $q)->count();
        if ($total < config('publisher-trust.invalid_minimum_sample')) {
            return;
        }
        $invalid = (clone $q)->where('validation_status', 'invalid')->whereIn('invalid_reason', config('publisher-trust.suspicious_reasons'))->count();
        if ($invalid * 100 >= $total * config('publisher-trust.invalid_pause_percent')) {
            $this->pause($p, 'suspicious_invalid_traffic', ['evaluated' => $total, 'suspicious_invalid' => $invalid, 'minutes' => config('publisher-trust.invalid_minutes')]);
        }
    }

    public function pause(PublisherAccount $p, string $reason, array $evidence): void
    {
        if ($p->review_hold_at) {
            return;
        }
        $p->update(['serving_paused_at' => now(), 'review_hold_at' => now(), 'pause_reason' => $reason, 'pause_evidence' => $evidence, 'trust_version' => $p->trust_version + 1]);
        RawImpressionEvent::where('publisher_account_id', $p->id)->where('validation_status', 'pending')->update(['validation_status' => 'review', 'publisher_held' => true, 'invalid_reason' => 'publisher_review_hold']);
        $this->record($p, 'publisher_abuse_paused', ['reason' => $reason, 'evidence' => $evidence]);
    }
}
