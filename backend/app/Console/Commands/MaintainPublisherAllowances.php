<?php

namespace App\Console\Commands;

use App\Jobs\ValidateRawImpressionEvent;
use App\Models\PublisherAccount;
use App\Models\RawImpressionEvent;
use App\Services\PublisherAllowanceService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class MaintainPublisherAllowances extends Command
{
    protected $signature = 'publishers:maintain-allowances';

    protected $description = 'Expire unused reservations and recover pending impression validation';

    public function handle(PublisherAllowanceService $allowances): int
    {
        DB::table('publisher_delivery_reservations')->whereNull('expired_at')->where('expires_at', '<=', now())->select('publisher_account_id')->distinct()->orderBy('publisher_account_id')->chunkById(100, function ($rows) use ($allowances): void {
            foreach ($rows as $row) {
                DB::transaction(function () use ($row, $allowances): void {
                    $p = PublisherAccount::lockForUpdate()->find($row->publisher_account_id);
                    if ($p) {
                        $allowances->expire($p);
                    }
                }, 3);
            }
        }, 'publisher_account_id');
        RawImpressionEvent::whereNotNull('publisher_account_id')->where(function ($q): void {
            $q->where(function ($q): void {
                $q->where('validation_status', 'pending')->whereIn('publisher_account_id', PublisherAccount::select('id')->where('status', 'active')->whereNull('serving_paused_at')->whereNull('review_hold_at'));
            })->orWhere(function ($q): void {
                $q->whereIn('validation_status', ['pending', 'review'])->whereIn('publisher_account_id', PublisherAccount::select('id')->where('pause_evidence->reject_held', true));
            });
        })->orderBy('id')->chunkById(200, function ($rows) use ($allowances): void {
            foreach ($rows as $row) {
                DB::transaction(function () use ($row, $allowances): void {
                    $p = PublisherAccount::lockForUpdate()->find($row->publisher_account_id);
                    $raw = RawImpressionEvent::lockForUpdate()->find($row->id);
                    if (! $p || ! $raw || ! in_array($raw->validation_status, ['pending', 'review'], true)) {
                        return;
                    }
                    if (($p->pause_evidence['reject_held'] ?? false) && ($raw->publisher_held || $p->review_hold_at)) {
                        $raw->update(['validation_status' => 'invalid', 'invalid_reason' => 'publisher_abuse_confirmed', 'validated_at' => now(), 'publisher_held' => false]);
                        $allowances->settle($p, $raw, false);

                        return;
                    }
                    if ($raw->validation_status === 'pending' && ! $p->review_hold_at && ! $p->serving_paused_at && $p->status === 'active') {
                        ValidateRawImpressionEvent::dispatch($raw->id)->afterCommit();
                    }
                }, 3);
            }
        });

        return self::SUCCESS;
    }
}
