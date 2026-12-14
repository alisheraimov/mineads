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
        RawImpressionEvent::where('validation_status', 'pending')
            ->whereIn('publisher_account_id', PublisherAccount::select('id')->whereRelation('user', 'status', 'active'))
            ->select('id')->eachById(function (RawImpressionEvent $raw): void {
                ValidateRawImpressionEvent::dispatch($raw->id)->afterCommit();
            }, 200);

        return self::SUCCESS;
    }
}
