<?php

namespace App\Services;

use App\Models\AdDelivery;
use App\Models\PublisherAccount;
use App\Models\PublisherTrustTier;
use App\Models\RawImpressionEvent;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

class PublisherAllowanceService
{
    /** Caller holds the publisher lock. */
    public function windows(PublisherAccount $publisher): array
    {
        $now = now('UTC');
        $result = [];
        foreach (['hour', 'day'] as $kind) {
            $start = $kind === 'hour' ? $now->copy()->startOfHour() : $now->copy()->startOfDay();
            $end = $kind === 'hour' ? $start->copy()->addHour() : $start->copy()->addDay();
            DB::table('publisher_usage_windows')->insertOrIgnore(['publisher_account_id' => $publisher->id, 'kind' => $kind, 'starts_at' => $start, 'ends_at' => $end]);
            $result[$kind] = DB::table('publisher_usage_windows')->where('publisher_account_id', $publisher->id)->where('kind', $kind)->where('starts_at', $start)->first();
        }

        return $result;
    }

    /** Caller holds the publisher lock. Returns null when serving is blocked. */
    public function reserve(PublisherAccount $publisher, AdDelivery $delivery): ?int
    {
        $this->expire($publisher);
        $tier = PublisherTrustTier::find($publisher->publisher_trust_tier_id);
        if (! $tier || ! $tier->is_active || $publisher->status !== 'active' || $publisher->serving_paused_at) {
            return null;
        }
        $windows = $this->windows($publisher);
        $count = (int) $delivery->requested_player_count;
        $unit = app(CampaignBudgetService::class)->billableMicros($delivery->cpm_micros);
        $charge = $count * $unit;
        if ($count < 1 || $windows['hour']->reserved_impressions + $windows['hour']->consumed_impressions + $count > $tier->hourly_impressions
            || $windows['day']->reserved_impressions + $windows['day']->consumed_impressions + $count > $tier->daily_impressions
            || $windows['day']->billed_micros + $publisher->outstanding_charge_micros + $charge > $tier->daily_charge_micros) {
            return null;
        }
        $id = DB::table('publisher_delivery_reservations')->insertGetId(['publisher_account_id' => $publisher->id, 'ad_delivery_id' => $delivery->id, 'hour_window_id' => $windows['hour']->id, 'day_window_id' => $windows['day']->id, 'authorized_count' => $count, 'unit_charge_micros' => $unit, 'outstanding_micros' => $charge, 'expires_at' => $delivery->expires_at, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('publisher_usage_windows')->whereIn('id', [$windows['hour']->id, $windows['day']->id])->increment('reserved_impressions', $count);
        $publisher->increment('outstanding_charge_micros', $charge);

        return $id;
    }

    /** Caller holds publisher lock, before locking a server. Expiry never releases accepted reports. */
    public function expire(PublisherAccount $publisher): void
    {
        $reservations = DB::table('publisher_delivery_reservations')->where('publisher_account_id', $publisher->id)->whereNull('expired_at')->where('expires_at', '<=', now())->orderBy('id')->lockForUpdate()->get();
        foreach ($reservations as $r) {
            $unused = $r->authorized_count - $r->reported_count;
            $money = $unused * $r->unit_charge_micros;
            DB::table('publisher_usage_windows')->whereIn('id', [$r->hour_window_id, $r->day_window_id])->decrement('reserved_impressions', $unused);
            DB::table('publisher_delivery_reservations')->where('id', $r->id)->update(['expired_at' => now(), 'outstanding_micros' => $r->outstanding_micros - $money]);
            $publisher->decrement('outstanding_charge_micros', $money);
        }
    }

    /** Caller holds publisher and reservation locks. */
    public function consume(object $reservation, int $count): void
    {
        DB::table('publisher_delivery_reservations')->where('id', $reservation->id)->increment('reported_count', $count);
        DB::table('publisher_usage_windows')->whereIn('id', [$reservation->hour_window_id, $reservation->day_window_id])->update(['reserved_impressions' => DB::raw('reserved_impressions - '.(int) $count), 'consumed_impressions' => DB::raw('consumed_impressions + '.(int) $count)]);
    }

    /** Caller holds publisher lock and transitions a pending/review report exactly once. */
    public function settle(PublisherAccount $publisher, RawImpressionEvent $raw, bool $billed): void
    {
        $r = DB::table('publisher_delivery_reservations')->where('id', $raw->publisher_reservation_id)->lockForUpdate()->first();
        if (! $r) {
            return;
        }
        DB::table('publisher_delivery_reservations')->where('id', $r->id)->update(['settled_count' => $r->settled_count + 1, 'outstanding_micros' => $r->outstanding_micros - $r->unit_charge_micros]);
        $publisher->decrement('outstanding_charge_micros', $r->unit_charge_micros);
        if ($billed) {
            $windows = $this->windows($publisher);
            DB::table('publisher_usage_windows')->where('id', $windows['day']->id)->increment('billed_micros', $r->unit_charge_micros);
        }
    }

    public function summary(PublisherAccount $publisher): array
    {
        return DB::transaction(function () use ($publisher): array {
            $p = PublisherAccount::lockForUpdate()->findOrFail($publisher->id);
            $this->expire($p);
            $windows = $this->windows($p);
            $tier = PublisherTrustTier::find($p->publisher_trust_tier_id);
            $usage = [];
            foreach ($windows as $kind => $w) {
                $limit = $tier?->{$kind === 'hour' ? 'hourly_impressions' : 'daily_impressions'} ?? 0;
                $usage[$kind] = ['limit' => $limit, 'reserved' => (int) $w->reserved_impressions, 'used' => (int) $w->consumed_impressions, 'remaining' => max(0, $limit - $w->reserved_impressions - $w->consumed_impressions), 'resets_at' => CarbonImmutable::parse($w->ends_at, 'UTC')->toISOString()];
            }

            return ['tier' => $tier, 'tier_entered_at' => $p->tier_entered_at?->toISOString(), 'automatic_promotion' => $p->automatic_promotion, 'serving_paused_at' => $p->serving_paused_at?->toISOString(), 'review_hold_at' => $p->review_hold_at?->toISOString(), 'pause_reason' => $p->pause_reason, 'trust_version' => $p->trust_version, 'usage' => $usage, 'financial' => ['limit' => $tier?->daily_charge_micros ?? 0, 'billed_today' => (int) $windows['day']->billed_micros, 'outstanding' => (int) $p->outstanding_charge_micros, 'remaining' => max(0, ($tier?->daily_charge_micros ?? 0) - $windows['day']->billed_micros - $p->outstanding_charge_micros)]];
        }, 3);
    }
}
