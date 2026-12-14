<?php

namespace App\Services;

use App\Models\AdminUserEvent;
use App\Models\PublisherAccount;
use App\Models\User;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

class ImpressionReversalService
{
    private function originals(PublisherAccount $publisher): Builder
    {
        return DB::table('validated_impressions as v')
            ->where('v.publisher_account_id', $publisher->id)
            ->whereRaw('v.billable_micros = v.publisher_earning_micros + v.platform_fee_micros')
            ->join('publisher_ledger_entries as e', function ($join) {
                $join->on('e.reference_id', '=', 'v.raw_impression_event_id')
                    ->on('e.publisher_account_id', '=', 'v.publisher_account_id')
                    ->on('e.server_id', '=', 'v.server_id')
                    ->on('e.amount_micros', '=', 'v.publisher_earning_micros')
                    ->where('e.reference_type', 'raw_impression_event')
                    ->whereIn('e.type', ['pending_earning', 'payable']);
            })
            ->join('advertiser_ledger_entries as a', function ($join) {
                $join->on('a.reference_id', '=', 'v.raw_impression_event_id')
                    ->on('a.advertiser_account_id', '=', 'v.advertiser_account_id')
                    ->on('a.campaign_id', '=', 'v.campaign_id')
                    ->whereRaw('a.amount_micros = -v.billable_micros')
                    ->where('a.reference_type', 'raw_impression_event')->where('a.type', 'spend');
            });
    }

    private function eligible(PublisherAccount $publisher): Builder
    {
        return $this->originals($publisher)->whereNull('v.reversal_event_id')
            ->whereNotExists(function (Builder $q) {
                $q->from('payout_earnings as pe')->join('payouts as p', 'p.id', '=', 'pe.payout_id')
                    ->whereColumn('pe.publisher_ledger_entry_id', 'e.id')->where('p.status', 'paid');
            });
    }

    /** @return array<string, int|string|null> */
    public function preview(PublisherAccount $publisher): array
    {
        $payouts = DB::table('payouts')->where('publisher_account_id', $publisher->id);
        if (DB::table('raw_impression_events')->where('publisher_account_id', $publisher->id)->where('validation_status', 'pending')->exists()) {
            return ['blocked' => 'Wait for pending validation to finish, then refresh.'];
        }
        if ((clone $payouts)->whereIn('status', ['pending', 'processing'])->exists()) {
            return ['blocked' => 'Resolve outstanding payouts in Finance first. Only cancel a payout if you know no money was sent.'];
        }
        if ($payouts->where('status', 'paid')->whereRaw('amount_micros <> (select coalesce(sum(pe.amount_micros), 0) from payout_earnings pe where pe.payout_id = payouts.id)')->exists()) {
            return ['blocked' => 'Paid earnings cannot be traced completely. Check payout allocations.'];
        }
        $total = DB::table('validated_impressions')->where('publisher_account_id', $publisher->id)->whereNull('reversal_event_id')->count();
        $matched = $this->originals($publisher)->whereNull('v.reversal_event_id')
            ->selectRaw('count(*) as entries, count(distinct v.id) as impressions')->first();
        if ((int) $matched->entries !== $total || (int) $matched->impressions !== $total) {
            return ['blocked' => 'Impressions and ledger entries do not match. Check the ledger before reversing.'];
        }
        $row = $this->eligible($publisher)->selectRaw('count(*) as impression_count,
            count(distinct v.advertiser_account_id) as advertiser_count,
            sum(v.billable_micros) as advertiser_refund_micros,
            sum(v.publisher_earning_micros) as publisher_deduction_micros,
            sum(v.platform_fee_micros) as platform_fee_micros')->first();
        $summary = array_map('intval', (array) $row);
        $summary['paid_count'] = $total - $summary['impression_count'];

        return [...$summary, 'token' => hash('sha256', json_encode([$publisher->id, $publisher->trust_version, $summary], JSON_THROW_ON_ERROR))];
    }

    /** Caller holds the publisher lock in the same transaction as validation and payout checks. */
    public function reverse(PublisherAccount $publisher, User $actor, string $reason, string $token): void
    {
        abort_unless($actor->adminCan('admin.finance.view') && $actor->adminCan('admin.finance.manage'), 403);
        abort_unless($publisher->paused_at, 409, 'Pause this publisher first.');
        $summary = $this->preview($publisher);
        abort_if(isset($summary['blocked']), 409, $summary['blocked'] ?? '');
        abort_unless($summary['impression_count'] && hash_equals($summary['token'], $token), 409, 'Reversal preview changed. Refresh before confirming.');
        unset($summary['token']);
        $event = AdminUserEvent::create(['user_id' => $publisher->user_id, 'actor_id' => $actor->id,
            'action' => 'publisher_impressions_reversed', 'details' => [...$summary, 'reason' => $reason]]);
        $count = DB::table('validated_impressions')->whereNull('reversal_event_id')
            ->whereIn('id', $this->eligible($publisher)->select('v.id'))->update(['reversal_event_id' => $event->id]);
        abort_unless($count === $summary['impression_count'], 409, 'Impressions changed. Refresh before confirming.');

        // Offset each original in its own accounting period. The audit event records execution time.
        $rows = $this->originals($publisher)->where('v.reversal_event_id', $event->id);
        $common = ['type', 'amount_micros', 'reference_type', 'reference_id', 'created_at', 'updated_at'];
        $refunds = DB::table('advertiser_ledger_entries')->insertUsing(['advertiser_account_id', 'campaign_id', ...$common],
            (clone $rows)->selectRaw("a.advertiser_account_id, a.campaign_id, a.type, -a.amount_micros, 'impression_reversal', v.reversal_event_id, a.created_at, CURRENT_TIMESTAMP"));
        $deductions = DB::table('publisher_ledger_entries')->insertUsing(['publisher_account_id', 'server_id', 'settled_at', ...$common],
            $rows->selectRaw("e.publisher_account_id, e.server_id, e.settled_at, e.type, -e.amount_micros, 'impression_reversal', v.reversal_event_id, e.created_at, CURRENT_TIMESTAMP"));
        abort_unless($refunds === $count && $deductions === $count, 409, 'Ledger entries changed during reversal.');
        $publisher->increment('trust_version');
    }
}
