<?php

namespace Tests\Feature;

use App\Jobs\ValidateRawImpressionEvent;
use App\Models\AdCreative;
use App\Models\AdDelivery;
use App\Models\AdvertiserLedgerEntry;
use App\Models\Campaign;
use App\Models\CountryRate;
use App\Models\Payout;
use App\Models\PublisherAccount;
use App\Models\PublisherLedgerEntry;
use App\Models\PublisherTrustTier;
use App\Models\RawImpressionEvent;
use App\Models\Server;
use App\Models\ServerApiToken;
use App\Models\ServerHeartbeat;
use App\Models\User;
use App\Models\ValidatedImpression;
use App\Services\AdminFinanceService;
use App\Services\CampaignBudgetService;
use App\Services\ImpressionValidationService;
use App\Services\PayoutReservationService;
use App\Services\PublisherAbuseService;
use App\Services\PublisherAllowanceService;
use App\Services\PublisherPayoutService;
use Database\Seeders\AdminPermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PDOException;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class PublisherAllowancesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(now('UTC')->setDate(2026, 12, 3)->setTime(12, 0));
        Queue::fake();
    }

    private function delivery(?PublisherAccount $publisher = null, int $count = 4, ?Server $server = null): AdDelivery
    {
        $server ??= Server::factory()->create($publisher ? ['publisher_account_id' => $publisher->id] : []);
        $campaign = Campaign::factory()->create(['status' => 'active', 'starts_at' => now()->subDay(), 'ends_at' => now()->addDay()]);
        $creative = AdCreative::factory()->create(['campaign_id' => $campaign->id, 'status' => 'approved']);
        AdvertiserLedgerEntry::factory()->create(['advertiser_account_id' => $campaign->advertiser_account_id, 'campaign_id' => null, 'type' => 'deposit', 'amount_micros' => 1000000000]);
        ServerHeartbeat::factory()->create(['server_id' => $server->id, 'received_at' => now(), 'online_players' => max(10, $count)]);

        return AdDelivery::factory()->create(['server_id' => $server->id, 'campaign_id' => $campaign->id, 'creative_id' => $creative->id, 'requested_player_count' => $count, 'requested_at' => now(), 'expires_at' => now()->addMinutes(5), 'impression_token_hash' => hash('sha256', 'report-token-'.$campaign->id), 'cpm_micros' => 2000000]);
    }

    private function reserve(AdDelivery $d): ?int
    {
        return DB::transaction(fn () => app(PublisherAllowanceService::class)->reserve(PublisherAccount::lockForUpdate()->findOrFail($d->server->publisher_account_id), $d));
    }

    private function report(AdDelivery $d, array $hashes): TestResponse
    {
        return $this->reportBatch($d->server, [$this->reportItem($d, $hashes, (string) Str::uuid())]);
    }

    private function reportItem(AdDelivery $delivery, array $hashes, string $reportId): array
    {
        return [
            'report_id' => $reportId,
            'ad_delivery_id' => $delivery->id,
            'impression_token' => 'report-token-'.$delivery->campaign_id,
            'displayed_at' => $delivery->requested_at->toISOString(),
            'players' => array_map(fn ($hash) => ['player_hash' => $hash], $hashes),
        ];
    }

    private function reportBatch(Server $server, array $reports): TestResponse
    {
        $token = 'server-'.$server->id;
        ServerApiToken::firstOrCreate(['token_hash' => hash('sha256', $token)], ['server_id' => $server->id, 'name' => 'test']);

        return $this->postJson('/api/plugin/v1/impressions', ['deliveries' => $reports], ['Authorization' => 'Bearer '.$token]);
    }

    private function admin(string $role = 'admin-owner'): User
    {
        $this->seed(AdminPermissionSeeder::class);
        $user = User::factory()->create(['role' => 'admin']);
        $user->assignRole($role);

        return $user;
    }

    private function trustAction(PublisherAccount $p, string $action): TestResponse
    {
        return $this->postJson('/api/admin/publishers/'.$p->user_id.'/trust', ['action' => $action, 'version' => $p->fresh()->trust_version, 'reason' => 'Reviewed evidence']);
    }

    public function test_ad_request_endpoint_reserves_capacity_and_returns_no_fill_at_the_cap(): void
    {
        PublisherTrustTier::where('is_default', true)->update(['hourly_impressions' => 2, 'daily_impressions' => 2]);
        $d = $this->delivery(count: 1);
        $campaign = $d->campaign;
        $campaign->targets()->create(['country_code' => null, 'server_category' => null]);
        AdCreative::whereKey($d->creative_id)->update(['language' => 'en']);
        CountryRate::factory()->create(['country_code' => null, 'cpm_micros' => 2000000]);
        $token = 'request-token';
        ServerApiToken::create(['server_id' => $d->server_id, 'name' => 'test', 'token_hash' => hash('sha256', $token)]);
        $headers = ['Authorization' => 'Bearer '.$token];
        $payload = ['placement' => 'chat', 'audiences' => [['audience_id' => 'a', 'language' => 'en', 'eligible_player_count' => 2]]];
        $this->postJson('/api/plugin/v1/ads/request', $payload, $headers)->assertOk()->assertJsonPath('decisions.0.decision', 'serve');
        $this->postJson('/api/plugin/v1/ads/request', $payload, $headers)->assertOk()->assertJsonPath('decisions.0.decision', 'no_fill')->assertJsonPath('decisions.0.reason', 'publisher_allowance_exhausted');
        $this->assertDatabaseCount('publisher_delivery_reservations', 1);
        $this->assertNull($d->server->publisherAccount->fresh()->paused_at);
    }

    public function test_shared_caps_apply_across_servers_and_expiry_releases_only_unused_capacity(): void
    {
        PublisherTrustTier::where('is_default', true)->update(['hourly_impressions' => 5, 'daily_impressions' => 5]);
        $d = $this->delivery(count: 4);
        $p = $d->server->publisherAccount;
        $this->assertNotNull($this->reserve($d));
        $this->report($d, ['a', 'b', 'b'])->assertOk()->assertJsonPath('results.0.accepted', 2)->assertJsonPath('results.0.duplicates', 1);
        $this->report($d, ['a', 'b'])->assertOk()->assertJsonPath('results.0.accepted', 0)->assertJsonPath('results.0.duplicates', 2);
        $this->assertNull($this->reserve($this->delivery($p, 2)));
        $this->travel(5)->minutes();
        $summary = app(PublisherAllowanceService::class)->summary($p);
        $this->assertSame(2, $summary['usage']['hour']['used']);
        $this->assertSame(0, $summary['usage']['hour']['reserved']);
        $this->assertSame(4000, $summary['financial']['outstanding']);
        $this->report($d, ['c'])->assertOk()->assertJsonPath('results.0.code', 'token_expired');
        $this->assertNotNull($this->reserve($this->delivery($p, 3)));
    }

    public function test_impression_batch_processes_each_report_independently_in_request_order(): void
    {
        $first = $this->delivery(count: 1);
        $second = $this->delivery(count: 2, server: $first->server);
        $foreign = $this->delivery(count: 1);
        $this->reserve($first);
        $this->reserve($second);
        $this->reserve($foreign);

        $this->reportBatch($first->server, [
            $this->reportItem($first, ['a', 'b'], 'over-capacity'),
            $this->reportItem($second, ['a', 'a'], 'accepted-second'),
            ['report_id' => 'invalid'],
            $this->reportItem($foreign, ['a'], 'foreign-delivery'),
            $this->reportItem($first, ['c'], 'accepted-first'),
        ])->assertOk()
            ->assertJsonPath('results.0.code', 'reservation_exceeded')
            ->assertJsonPath('results.1.report_id', 'accepted-second')
            ->assertJsonPath('results.1.status', 'queued')
            ->assertJsonPath('results.1.accepted', 1)
            ->assertJsonPath('results.1.duplicates', 1)
            ->assertJsonPath('results.2.code', 'invalid_report')
            ->assertJsonPath('results.3.code', 'unknown_delivery')
            ->assertJsonPath('results.4.report_id', 'accepted-first')
            ->assertJsonPath('results.4.accepted', 1);

        $this->assertDatabaseCount('raw_impression_events', 2);
        $this->assertDatabaseCount('impression_report_receipts', 2);
        $this->assertDatabaseHas('publisher_delivery_reservations', ['ad_delivery_id' => $first->id, 'reported_count' => 1]);
        $this->assertDatabaseHas('publisher_delivery_reservations', ['ad_delivery_id' => $second->id, 'reported_count' => 1]);
    }

    public function test_identical_report_replays_its_receipt_after_expiry(): void
    {
        $delivery = $this->delivery();
        $this->reserve($delivery);
        $report = $this->reportItem($delivery, ['a'], 'report-a');
        $original = $this->reportBatch($delivery->server, [$report])->assertOk()->assertJsonPath('results.0.accepted', 1);

        $this->travel(6)->minutes();

        $this->reportBatch($delivery->server, [$report])->assertOk()->assertExactJson($original->json());
        $this->reportBatch($delivery->server, [
            $this->reportItem($delivery, ['b'], 'report-a'),
            $this->reportItem($delivery, ['b'], 'report-b'),
        ])->assertOk()
            ->assertJsonPath('results.0.code', 'report_id_conflict')
            ->assertJsonPath('results.1.code', 'token_expired');

        $this->assertDatabaseCount('raw_impression_events', 1);
        $this->assertDatabaseHas('publisher_delivery_reservations', ['ad_delivery_id' => $delivery->id, 'reported_count' => 1]);
    }

    public function test_impression_batch_can_be_retried_after_a_partial_server_failure(): void
    {
        $first = $this->delivery(count: 1);
        $second = $this->delivery(count: 1, server: $first->server);
        $this->reserve($first);
        $this->reserve($second);

        $busy = true;
        DB::connection()->beforeExecuting(function (string $sql, array $bindings) use (&$busy): void {
            if ($busy && str_starts_with($sql, 'insert into "impression_report_receipts"') && in_array('retry-me', $bindings, true)) {
                $busy = false;

                throw new class('canceling statement due to lock timeout') extends PDOException
                {
                    public function __construct(string $message)
                    {
                        parent::__construct($message);
                        $this->code = '55P03';
                    }
                };
            }
        });

        $batch = [$this->reportItem($first, ['a'], 'accept-me'), $this->reportItem($second, ['b'], 'retry-me')];
        $this->reportBatch($first->server, $batch)->assertInternalServerError();

        $this->assertDatabaseHas('raw_impression_events', ['ad_delivery_id' => $first->id]);
        $this->assertDatabaseMissing('raw_impression_events', ['ad_delivery_id' => $second->id]);
        $this->assertDatabaseHas('publisher_delivery_reservations', ['ad_delivery_id' => $second->id, 'reported_count' => 0]);

        $this->reportBatch($first->server, $batch)->assertOk()
            ->assertJsonPath('results.0.status', 'queued')
            ->assertJsonPath('results.0.accepted', 1)
            ->assertJsonPath('results.0.duplicates', 0)
            ->assertJsonPath('results.1.status', 'queued')
            ->assertJsonPath('results.1.accepted', 1);
        $this->assertDatabaseCount('raw_impression_events', 2);
    }

    #[TestWith(['user_inactive'])]
    #[TestWith(['paused'])]
    public function test_impression_report_rejects_ineligible_publishers_without_consuming_slots(string $restriction): void
    {
        $delivery = $this->delivery(count: 1);
        $this->reserve($delivery);
        $publisher = $delivery->server->publisherAccount;
        $outstanding = $publisher->outstanding_charge_micros;

        match ($restriction) {
            'user_inactive' => $publisher->user->update(['status' => 'suspended']),
            'paused' => $publisher->update(['paused_at' => now()]),
        };

        $this->report($delivery, ['a'])->assertOk()
            ->assertJsonPath('results.0.status', 'rejected')
            ->assertJsonPath('results.0.code', 'publisher_ineligible');

        $this->assertDatabaseCount('raw_impression_events', 0);
        $this->assertDatabaseCount('impression_report_receipts', 0);
        $this->assertDatabaseHas('publisher_delivery_reservations', ['ad_delivery_id' => $delivery->id, 'reported_count' => 0]);
        $this->assertSame($outstanding, $publisher->fresh()->outstanding_charge_micros);
    }

    public function test_impression_batch_rejects_duplicate_report_ids_and_excess_total_players(): void
    {
        $delivery = $this->delivery();
        $this->reserve($delivery);
        $report = $this->reportItem($delivery, ['a'], 'report-a');
        $this->reportBatch($delivery->server, [$report, $report])->assertUnprocessable();
        $this->reportBatch($delivery->server, [
            $report,
            $this->reportItem($delivery, array_fill(0, 500, 'a'), 'report-b'),
        ])->assertUnprocessable();

        $this->assertDatabaseCount('raw_impression_events', 0);
    }

    public function test_outstanding_financial_reservations_survive_midnight_and_billing_is_idempotent(): void
    {
        $this->travelTo(now()->setTime(23, 58));
        PublisherTrustTier::where('is_default', true)->update(['daily_charge_micros' => 8000]);
        $d = $this->delivery();
        $p = $d->server->publisherAccount;
        $this->reserve($d);
        $this->report($d, ['a'])->assertOk();
        $this->travel(6)->minutes();
        $this->assertNull($this->reserve($this->delivery($p, 4)));
        app(ImpressionValidationService::class)->validate(RawImpressionEvent::first()->id);
        app(ImpressionValidationService::class)->validate(RawImpressionEvent::first()->id);
        $summary = app(PublisherAllowanceService::class)->summary($p);
        $this->assertSame(2000, $summary['financial']['billed_today']);
        $this->assertSame(0, $summary['financial']['outstanding']);
        $this->assertDatabaseCount('validated_impressions', 1);
        $this->assertNull($this->reserve($this->delivery($p, 4)));
        $this->assertNotNull($this->reserve($this->delivery($p, 3)));
    }

    public function test_abuse_pause_requires_distinct_deliveries_and_accepted_reports_still_validate(): void
    {
        $d = $this->delivery(count: 2);
        $p = $d->server->publisherAccount;
        $this->reserve($d);
        $acceptedReport = $this->reportItem($d, ['a'], 'accepted-before-pause');
        $original = $this->reportBatch($d->server, [$acceptedReport])->assertOk()->assertJsonPath('results.0.status', 'queued');
        for ($i = 0; $i < 3; $i++) {
            $this->report($d, ['b', 'c'])->assertOk()->assertJsonPath('results.0.code', 'reservation_exceeded');
        }
        $this->assertNull($p->fresh()->paused_at);
        foreach (range(1, 2) as $i) {
            $other = $this->delivery($p, 1);
            $this->reserve($other);
            $this->report($other, ['a', 'b'])->assertOk()->assertJsonPath('results.0.code', 'reservation_exceeded');
        }
        $this->assertNotNull($p->fresh()->paused_at);
        $this->report($d, ['b'])->assertOk()->assertJsonPath('results.0.code', 'publisher_ineligible');
        $this->reportBatch($d->server, [$acceptedReport])->assertOk()->assertExactJson($original->json());
        $raw = RawImpressionEvent::first();
        app(ImpressionValidationService::class)->validate($raw->id);
        $this->assertDatabaseCount('validated_impressions', 1);
        $this->assertSame('valid', $raw->fresh()->validation_status);
        $this->actingAs($this->admin(), 'sanctum');
        $this->trustAction($p, 'resume')->assertOk();
        $this->assertNull($p->fresh()->paused_at);
        app(ImpressionValidationService::class)->validate($raw->id);
        $this->assertDatabaseCount('validated_impressions', 1);
    }

    public function test_invalid_reports_release_money_but_do_not_restore_impression_allowance(): void
    {
        $d = $this->delivery(count: 1);
        $p = $d->server->publisherAccount;
        $this->reserve($d);
        $this->report($d, ['a']);
        $raw = RawImpressionEvent::first();
        $raw->update(['displayed_at' => now()->subHour()]);
        app(ImpressionValidationService::class)->validate($raw->id);
        $s = app(PublisherAllowanceService::class)->summary($p);
        $this->assertSame('invalid', $raw->fresh()->validation_status);
        $this->assertSame(1, $s['usage']['day']['used']);
        $this->assertSame(0, $s['financial']['outstanding']);
    }

    public function test_invalid_rule_uses_minimum_sample_and_excludes_operational_failures(): void
    {
        $d = $this->delivery();
        $p = $d->server->publisherAccount;
        config(['publisher-trust.invalid_minimum_sample' => 2]);
        foreach (['displayed_before_delivery', 'insufficient_campaign_budget_or_balance', 'missing_recent_heartbeat'] as $reason) {
            RawImpressionEvent::factory()->create(['ad_delivery_id' => $d->id, 'server_id' => $d->server_id, 'player_session_id' => null, 'publisher_account_id' => $p->id, 'validation_status' => 'invalid', 'invalid_reason' => $reason, 'validated_at' => now()]);
        }
        DB::transaction(fn () => app(PublisherAbuseService::class)->evaluate(PublisherAccount::lockForUpdate()->find($p->id)));
        $this->assertNull($p->fresh()->paused_at);
        RawImpressionEvent::factory()->create(['ad_delivery_id' => $d->id, 'server_id' => $d->server_id, 'player_session_id' => null, 'publisher_account_id' => $p->id, 'validation_status' => 'invalid', 'invalid_reason' => 'received_before_display', 'validated_at' => now()]);
        DB::transaction(fn () => app(PublisherAbuseService::class)->evaluate(PublisherAccount::lockForUpdate()->find($p->id)));
        $this->assertNotNull($p->fresh()->paused_at);
    }

    public function test_promotion_requires_time_and_current_tier_activity_and_advances_only_once(): void
    {
        $p = PublisherAccount::factory()->create(['tier_entered_at' => now()->subDays(8)]);
        PublisherTrustTier::where('position', 1)->update(['minimum_valid_impressions' => 2]);
        PublisherTrustTier::where('position', 2)->update(['minimum_days' => 0, 'minimum_valid_impressions' => 1]);
        $d = $this->delivery($p);
        foreach (range(1, 2) as $i) {
            RawImpressionEvent::factory()->create(['ad_delivery_id' => $d->id, 'server_id' => $d->server_id, 'player_session_id' => null, 'publisher_account_id' => $p->id, 'received_at' => now(), 'validation_status' => 'valid', 'validated_at' => now()]);
        }
        $this->artisan('publishers:promote')->assertSuccessful();
        $this->assertSame(2, $p->fresh()->publisher_trust_tier_id);
        $this->artisan('publishers:promote')->assertSuccessful();
        $this->assertSame(2, $p->fresh()->publisher_trust_tier_id);
        $this->assertDatabaseHas('admin_user_events', ['user_id' => $p->user_id, 'action' => 'publisher_auto_promoted', 'actor_id' => null]);
    }

    public function test_paused_or_manually_restricted_publishers_cannot_promote(): void
    {
        $p = PublisherAccount::factory()->create(['tier_entered_at' => now()->subDays(30), 'automatic_promotion' => false]);
        PublisherTrustTier::where('position', 1)->update(['minimum_valid_impressions' => 0]);
        $this->artisan('publishers:promote')->assertSuccessful();
        $this->assertSame(1, $p->fresh()->publisher_trust_tier_id);
        $p->update(['automatic_promotion' => true, 'paused_at' => now()]);
        $this->artisan('publishers:promote')->assertSuccessful();
        $this->assertSame(1, $p->fresh()->publisher_trust_tier_id);
    }

    public function test_validation_retries_after_user_reactivation_without_a_publisher_pause(): void
    {
        $delivery = $this->delivery();
        $this->reserve($delivery);
        $this->report($delivery, ['a'])->assertOk();
        $raw = RawImpressionEvent::firstOrFail();
        $user = $delivery->server->publisherAccount->user;
        $user->update(['status' => 'suspended']);
        app(ImpressionValidationService::class)->validate($raw->id);
        $this->assertSame('pending', $raw->fresh()->validation_status);
        Queue::fake();
        $this->artisan('publishers:maintain-allowances')->assertSuccessful();
        Queue::assertNothingPushed();

        $user->update(['status' => 'active']);
        $this->artisan('publishers:maintain-allowances')->assertSuccessful();
        Queue::assertPushed(ValidateRawImpressionEvent::class);
        app(ImpressionValidationService::class)->validate($raw->id);
        $this->assertSame('valid', $raw->fresh()->validation_status);
    }

    public function test_reactivation_leaves_publisher_paused_until_resumed(): void
    {
        $this->actingAs($this->admin(), 'sanctum');
        $p = PublisherAccount::factory()->create();
        $this->trustAction($p, 'suspend')->assertUnprocessable();
        $this->trustAction($p, 'reactivate')->assertUnprocessable();
        $this->trustAction($p, 'pause')->assertOk()->assertJsonMissingPath('data.publisher_status');
        $this->postJson('/api/admin/users/'.$p->user_id.'/suspend', ['reason' => 'Review'])->assertOk();
        $this->postJson('/api/admin/users/'.$p->user_id.'/reactivate')->assertOk();
        $this->assertNotNull($p->fresh()->paused_at);
        $this->trustAction($p, 'resume')->assertOk()->assertJsonPath('data.paused_at', null);
        $this->trustAction($p, 'reject_held')->assertUnprocessable();
    }

    public function test_paused_publishers_recover_pending_validation_before_reversal(): void
    {
        $d = $this->delivery(count: 1);
        $p = $d->server->publisherAccount;
        $this->reserve($d);
        $this->report($d, ['a']);
        $this->actingAs($this->admin(), 'sanctum');
        $this->trustAction($p, 'pause')->assertOk()->assertJsonStructure(['data' => ['reversal' => ['blocked']]]);
        $this->assertNull($this->reserve($this->delivery($p, 1)));
        $url = '/api/admin/publishers/'.$p->user_id.'/trust';
        $this->postJson($url, ['version' => $p->fresh()->trust_version, 'action' => 'reverse', 'reason' => 'Abuse', 'token' => str_repeat('a', 64)])->assertConflict();
        Queue::fake();
        $this->travel(6)->minutes();
        $this->artisan('publishers:maintain-allowances')->assertSuccessful();
        Queue::assertPushed(ValidateRawImpressionEvent::class);
        app(ImpressionValidationService::class)->validate(RawImpressionEvent::firstOrFail()->id);
        $this->assertSame(0, $p->fresh()->outstanding_charge_micros);
    }

    public function test_reversal_offsets_unpaid_earnings_and_preserves_partially_paid_impressions(): void
    {
        $d = $this->delivery(count: 3);
        $p = $d->server->publisherAccount;
        $this->reserve($d);
        $this->report($d, ['a', 'b', 'c'])->assertOk();
        foreach (RawImpressionEvent::all() as $raw) {
            app(ImpressionValidationService::class)->validate($raw->id);
        }
        $entries = PublisherLedgerEntry::orderBy('id')->get();
        $entries[0]->update(['type' => 'payable', 'settled_at' => now()]);
        $entries[1]->update(['type' => 'payable', 'settled_at' => now()]);
        $paid = Payout::factory()->create(['publisher_account_id' => $p->id, 'status' => 'paid', 'amount_micros' => 500]);
        DB::table('payout_earnings')->insert(['payout_id' => $paid->id, 'publisher_ledger_entry_id' => $entries[0]->id, 'amount_micros' => 500]);
        $admin = $this->admin();
        $this->actingAs($admin, 'sanctum');
        $preview = $this->trustAction($p, 'pause')->assertOk()->assertJsonPath('data.reversal.paid_count', 1)
            ->assertJsonPath('data.reversal.impression_count', 2)->assertJsonPath('data.reversal.advertiser_refund_micros', 4000)
            ->assertJsonPath('data.reversal.publisher_deduction_micros', 2800)->assertJsonPath('data.reversal.platform_fee_micros', 1200)->json('data.reversal');
        $url = '/api/admin/publishers/'.$p->user_id.'/trust';
        $body = ['version' => $p->fresh()->trust_version, 'action' => 'reverse', 'reason' => 'Abuse', 'token' => $preview['token']];
        $this->actingAs($this->admin('ad-ops'), 'sanctum')->getJson($url)->assertJsonMissingPath('data.reversal');
        $this->postJson($url, $body)->assertForbidden();
        $this->actingAs($admin, 'sanctum');
        $this->postJson($url, [...$body, 'token' => str_repeat('0', 64)])->assertConflict();
        $this->postJson($url, $body)->assertOk()->assertJsonPath('data.reversal.impression_count', 0);
        $this->postJson($url, $body)->assertConflict();
        $this->assertNotNull($p->fresh()->paused_at);
        $event = DB::table('admin_user_events')->where('action', 'publisher_impressions_reversed')->sole();
        $this->assertSame($admin->id, $event->actor_id);
        $this->assertSame(2, DB::table('validated_impressions')->where('reversal_event_id', $event->id)->count());
        $this->assertSame(1, ValidatedImpression::count());
        $this->assertSame(-2000, AdvertiserLedgerEntry::where('type', 'spend')->sum('amount_micros'));
        $this->assertSame(0, PublisherLedgerEntry::where('type', 'pending_earning')->sum('amount_micros'));
        $this->assertSame(1400, PublisherLedgerEntry::where('type', 'payable')->sum('amount_micros'));
        $this->travel(1)->second();
        $finance = app(AdminFinanceService::class);
        $this->assertSame(600, $finance->overview([])['metrics']['revenue_micros']);
        $this->assertSame(1400, $finance->ledgerSummary($finance->ledgerQuery('publisher', []), 'publisher')['earned_micros']);
        $this->assertSame(2000, $finance->ledgerSummary($finance->ledgerQuery('advertiser', []), 'advertiser')['spend_micros']);
        $this->getJson('/api/admin/servers/'.$d->server_id.'/activity?validation=reversed')->assertOk()
            ->assertJsonCount(2, 'data.impressions')->assertJsonPath('data.metrics.valid', 1)->assertJsonPath('data.impressions.0.validation_status', 'reversed');
        $d->campaign->update(['total_budget_micros' => 4000, 'daily_budget_micros' => 4000]);
        $this->assertTrue(app(CampaignBudgetService::class)->canServe($d->campaign, 2000000, 1));
        $this->assertSame(3, app(PublisherAllowanceService::class)->summary($p)['usage']['day']['used']);
        $this->trustAction($p, 'resume')->assertOk();
        $new = PublisherLedgerEntry::factory()->create(['publisher_account_id' => $p->id, 'type' => 'payable', 'amount_micros' => 1000]);
        $next = Payout::factory()->create(['publisher_account_id' => $p->id, 'amount_micros' => 1900, 'status' => 'pending']);
        app(PayoutReservationService::class)->reserve($next, $p->fresh());
        $this->assertDatabaseHas('payout_earnings', ['payout_id' => $next->id, 'publisher_ledger_entry_id' => $new->id, 'amount_micros' => 1000]);
    }

    public function test_reversal_is_blocked_when_payout_allocations_or_ledger_links_are_missing(): void
    {
        $d = $this->delivery(count: 1);
        $p = $d->server->publisherAccount;
        $this->reserve($d);
        $this->report($d, ['a']);
        app(ImpressionValidationService::class)->validate(RawImpressionEvent::firstOrFail()->id);
        $this->actingAs($this->admin(), 'sanctum');
        $token = $this->trustAction($p, 'pause')->assertOk()->json('data.reversal.token');
        $body = ['action' => 'reverse', 'version' => $p->fresh()->trust_version, 'reason' => 'Confirmed abuse', 'token' => $token];
        $url = '/api/admin/publishers/'.$p->user_id.'/trust';
        $payout = Payout::factory()->create(['publisher_account_id' => $p->id, 'status' => 'processing']);
        $this->postJson($url, $body)->assertConflict();
        $payout->update(['status' => 'paid']);
        $this->postJson($url, $body)->assertConflict();
        $payout->update(['status' => 'cancelled']);
        PublisherLedgerEntry::query()->update(['reference_id' => null]);
        $this->postJson($url, $body)->assertConflict();
        $this->assertDatabaseMissing('admin_user_events', ['action' => 'publisher_impressions_reversed']);
        $this->assertDatabaseMissing('advertiser_ledger_entries', ['reference_type' => 'impression_reversal']);
    }

    public function test_pause_blocks_settlement_and_prepared_payout_actions(): void
    {
        $this->travelTo(now()->setDate(2026, 12, 5));
        $p = PublisherAccount::factory()->create(['paused_at' => now()]);
        $entry = PublisherLedgerEntry::factory()->create(['publisher_account_id' => $p->id, 'server_id' => null, 'type' => 'pending_earning', 'amount_micros' => 60000000, 'created_at' => now()->subMonths(2)]);
        $finance = app(AdminFinanceService::class);
        $heldRow = $finance->ledgerRows($finance->ledgerQuery('publisher', ['held' => true]), 'publisher')->first();
        $this->assertTrue($finance->ledgerRow($heldRow)['held']);
        app(PublisherPayoutService::class)->prepare();
        $this->assertSame('pending_earning', $entry->fresh()->type);
        $this->assertDatabaseCount('payouts', 0);
        $p->update(['paused_at' => null]);
        app(PublisherPayoutService::class)->prepare();
        $payout = Payout::firstOrFail();
        $p->update(['paused_at' => now()]);
        $this->actingAs($this->admin(), 'sanctum')->postJson('/api/admin/finance/payouts/'.$payout->id.'/actions', ['version' => 1, 'action' => 'paid', 'payment_method' => 'bank_transfer', 'external_reference' => 'test', 'paid_at' => now()->format('Y-m-d\TH:i:s\Z')])->assertStatus(409);
        $this->getJson('/api/admin/publishers/'.$p->user_id.'/trust')->assertJsonStructure(['data' => ['reversal' => ['blocked']]]);
        $this->postJson('/api/admin/finance/payouts/'.$payout->id.'/actions', ['version' => 1, 'action' => 'cancelled', 'reason' => 'Unsent'])->assertOk();
        $this->assertSame('cancelled', $payout->fresh()->status);
    }

    public function test_tier_management_preserves_default_and_assigned_tiers_and_checks_versions(): void
    {
        $this->actingAs($this->admin(), 'sanctum');
        $p = PublisherAccount::factory()->create();
        $tier = PublisherTrustTier::findOrFail(1);
        $payload = [...$tier->toArray(), 'reason' => 'Adjust limits'];
        $this->putJson('/api/admin/publisher-trust-tiers/1', [...$payload, 'is_active' => false])->assertUnprocessable();
        $this->putJson('/api/admin/publisher-trust-tiers/1', [...$payload, 'is_default' => false])->assertUnprocessable();
        $this->putJson('/api/admin/publisher-trust-tiers/1', [...$payload, 'hourly_impressions' => 100])->assertOk();
        $this->putJson('/api/admin/publisher-trust-tiers/1', $payload)->assertStatus(409);
        $this->postJson('/api/admin/publishers/'.$p->user_id.'/trust', ['action' => 'tier', 'version' => 1, 'tier_id' => 2, 'automatic_promotion' => false, 'reason' => 'Verified publisher'])->assertOk();
        $this->trustAction($p, 'resume')->assertConflict();
        $this->assertSame(2, $p->fresh()->publisher_trust_tier_id);
        $this->assertFalse($p->fresh()->automatic_promotion);
    }

    public function test_tier_permissions_and_financial_visibility_are_enforced(): void
    {
        $p = PublisherAccount::factory()->create();
        $this->getJson('/api/admin/publisher-trust-tiers')->assertUnauthorized();
        $this->actingAs($this->admin('support'), 'sanctum')->getJson('/api/admin/publishers/'.$p->user_id.'/trust')->assertForbidden();
        $this->actingAs($this->admin('ad-ops'), 'sanctum')->getJson('/api/admin/publishers/'.$p->user_id.'/trust')->assertOk()->assertJsonMissingPath('data.financial');
        $this->postJson('/api/admin/publisher-trust-tiers', [])->assertForbidden();
    }
}
