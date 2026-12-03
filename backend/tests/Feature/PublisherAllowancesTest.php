<?php

namespace Tests\Feature;

use App\Jobs\ValidateRawImpressionEvent;
use App\Models\AdCreative;
use App\Models\AdDelivery;
use App\Models\AdvertiserLedgerEntry;
use App\Models\Campaign;
use App\Models\Payout;
use App\Models\PublisherAccount;
use App\Models\PublisherLedgerEntry;
use App\Models\PublisherTrustTier;
use App\Models\RateTier;
use App\Models\RawImpressionEvent;
use App\Models\Server;
use App\Models\ServerApiToken;
use App\Models\ServerHeartbeat;
use App\Models\User;
use App\Services\AdminFinanceService;
use App\Services\ImpressionValidationService;
use App\Services\PublisherAbuseService;
use App\Services\PublisherAllowanceService;
use App\Services\PublisherPayoutService;
use Database\Seeders\AdminPermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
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

    private function delivery(?PublisherAccount $publisher = null, int $count = 4): AdDelivery
    {
        $server = Server::factory()->create($publisher ? ['publisher_account_id' => $publisher->id] : []);
        $campaign = Campaign::factory()->create(['status' => 'active', 'starts_at' => now()->subDay(), 'ends_at' => now()->addDay()]);
        $creative = AdCreative::factory()->create(['campaign_id' => $campaign->id, 'status' => 'approved']);
        AdvertiserLedgerEntry::factory()->create(['advertiser_account_id' => $campaign->advertiser_account_id, 'campaign_id' => null, 'type' => 'deposit', 'amount_micros' => 1000000000]);
        ServerHeartbeat::factory()->create(['server_id' => $server->id, 'received_at' => now(), 'online_players' => max(10, $count)]);

        return AdDelivery::factory()->create(['server_id' => $server->id, 'campaign_id' => $campaign->id, 'creative_id' => $creative->id, 'requested_player_count' => $count, 'requested_at' => now(), 'expires_at' => now()->addMinutes(5), 'impression_token_hash' => hash('sha256', 'report-token-'.$server->id), 'cpm_micros' => 2000000]);
    }

    private function reserve(AdDelivery $d): ?int
    {
        return DB::transaction(fn () => app(PublisherAllowanceService::class)->reserve(PublisherAccount::lockForUpdate()->findOrFail($d->server->publisher_account_id), $d));
    }

    private function report(AdDelivery $d, array $hashes): TestResponse
    {
        $token = 'server-'.$d->server_id;
        ServerApiToken::firstOrCreate(['token_hash' => hash('sha256', $token)], ['server_id' => $d->server_id, 'name' => 'test']);

        return $this->postJson('/api/plugin/v1/impressions', ['ad_delivery_id' => $d->id, 'impression_token' => 'report-token-'.$d->server_id, 'displayed_at' => $d->requested_at->toISOString(), 'players' => array_map(fn ($hash) => ['player_hash' => $hash], $hashes)], ['Authorization' => 'Bearer '.$token]);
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
        RateTier::factory()->create(['is_default' => true, 'cpm_micros' => 2000000]);
        $token = 'request-token';
        ServerApiToken::create(['server_id' => $d->server_id, 'name' => 'test', 'token_hash' => hash('sha256', $token)]);
        $headers = ['Authorization' => 'Bearer '.$token];
        $payload = ['placement' => 'chat', 'audiences' => [['audience_id' => 'a', 'language' => 'en', 'eligible_player_count' => 2]]];
        $this->postJson('/api/plugin/v1/ads/request', $payload, $headers)->assertOk()->assertJsonPath('decisions.0.decision', 'serve');
        $this->postJson('/api/plugin/v1/ads/request', $payload, $headers)->assertOk()->assertJsonPath('decisions.0.decision', 'no_fill')->assertJsonPath('decisions.0.reason', 'publisher_allowance_exhausted');
        $this->assertDatabaseCount('publisher_delivery_reservations', 1);
        $this->assertNull($d->server->publisherAccount->fresh()->serving_paused_at);
    }

    public function test_shared_caps_apply_across_servers_and_expiry_releases_only_unused_capacity(): void
    {
        PublisherTrustTier::where('is_default', true)->update(['hourly_impressions' => 5, 'daily_impressions' => 5]);
        $d = $this->delivery(count: 4);
        $p = $d->server->publisherAccount;
        $this->assertNotNull($this->reserve($d));
        $this->report($d, ['a', 'b', 'b'])->assertOk()->assertJsonPath('accepted', 2)->assertJsonPath('duplicates', 1);
        $this->report($d, ['a', 'b'])->assertOk()->assertJsonPath('accepted', 0)->assertJsonPath('duplicates', 2);
        $this->assertNull($this->reserve($this->delivery($p, 2)));
        $this->travel(5)->minutes();
        $summary = app(PublisherAllowanceService::class)->summary($p);
        $this->assertSame(2, $summary['usage']['hour']['used']);
        $this->assertSame(0, $summary['usage']['hour']['reserved']);
        $this->assertSame(4000, $summary['financial']['outstanding']);
        $this->report($d, ['c'])->assertUnprocessable();
        $this->assertNotNull($this->reserve($this->delivery($p, 3)));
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

    public function test_abuse_pause_requires_distinct_deliveries_and_hold_survives_serving_resume(): void
    {
        $d = $this->delivery(count: 1);
        $p = $d->server->publisherAccount;
        $this->reserve($d);
        for ($i = 0; $i < 3; $i++) {
            $this->report($d, ['a', 'b'])->assertUnprocessable();
        }
        $this->assertNull($p->fresh()->serving_paused_at);
        foreach (range(1, 2) as $i) {
            $other = $this->delivery($p, 1);
            $this->reserve($other);
            $this->report($other, ['a', 'b'])->assertUnprocessable();
        }
        $this->assertNotNull($p->fresh()->review_hold_at);
        $this->report($d, ['a'])->assertOk()->assertJsonPath('status', 'held');
        $raw = RawImpressionEvent::first();
        app(ImpressionValidationService::class)->validate($raw->id);
        $this->assertDatabaseCount('validated_impressions', 0);
        $this->actingAs($this->admin(), 'sanctum');
        $this->trustAction($p, 'resume')->assertOk();
        $this->assertNull($p->fresh()->serving_paused_at);
        $this->assertNotNull($p->fresh()->review_hold_at);
        $this->trustAction($p, 'clear')->assertOk();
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
        $this->assertNull($p->fresh()->review_hold_at);
        RawImpressionEvent::factory()->create(['ad_delivery_id' => $d->id, 'server_id' => $d->server_id, 'player_session_id' => null, 'publisher_account_id' => $p->id, 'validation_status' => 'invalid', 'invalid_reason' => 'received_before_display', 'validated_at' => now()]);
        DB::transaction(fn () => app(PublisherAbuseService::class)->evaluate(PublisherAccount::lockForUpdate()->find($p->id)));
        $this->assertNotNull($p->fresh()->review_hold_at);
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
        $p->update(['automatic_promotion' => true, 'review_hold_at' => now()]);
        $this->artisan('publishers:promote')->assertSuccessful();
        $this->assertSame(1, $p->fresh()->publisher_trust_tier_id);
    }

    public function test_maintenance_rejects_held_reports_once_and_recovers_pending_dispatch(): void
    {
        $d = $this->delivery(count: 2);
        $p = $d->server->publisherAccount;
        $this->reserve($d);
        $this->report($d, ['a']);
        $p->update(['review_hold_at' => now(), 'pause_evidence' => ['reject_held' => true]]);
        $this->travel(6)->minutes();
        $this->artisan('publishers:maintain-allowances')->assertSuccessful();
        $this->artisan('publishers:maintain-allowances')->assertSuccessful();
        $this->assertSame('publisher_abuse_confirmed', RawImpressionEvent::first()->invalid_reason);
        $this->assertSame(0, $p->fresh()->outstanding_charge_micros);
        $p->update(['review_hold_at' => null, 'pause_evidence' => null]);
        $next = $this->delivery($p, 1);
        $this->reserve($next);
        $this->report($next, ['b']);
        Queue::fake();
        $this->travel(5)->minutes();
        $this->artisan('publishers:maintain-allowances')->assertSuccessful();
        Queue::assertPushed(ValidateRawImpressionEvent::class);
    }

    public function test_review_hold_blocks_settlement_and_prepared_payout_actions(): void
    {
        $this->travelTo(now()->setDate(2026, 12, 5));
        $p = PublisherAccount::factory()->create(['review_hold_at' => now()]);
        $entry = PublisherLedgerEntry::factory()->create(['publisher_account_id' => $p->id, 'server_id' => null, 'type' => 'pending_earning', 'amount_micros' => 60000000, 'created_at' => now()->subMonths(2)]);
        $finance = app(AdminFinanceService::class);
        $heldRow = $finance->ledgerRows($finance->ledgerQuery('publisher', ['held' => true]), 'publisher')->first();
        $this->assertTrue($finance->ledgerRow($heldRow)['held']);
        app(PublisherPayoutService::class)->prepare();
        $this->assertSame('pending_earning', $entry->fresh()->type);
        $this->assertDatabaseCount('payouts', 0);
        $p->update(['review_hold_at' => null]);
        app(PublisherPayoutService::class)->prepare();
        $payout = Payout::firstOrFail();
        $p->update(['review_hold_at' => now()]);
        $this->actingAs($this->admin(), 'sanctum')->postJson('/api/admin/finance/payouts/'.$payout->id.'/actions', ['version' => 1, 'action' => 'paid', 'payment_method' => 'bank_transfer', 'external_reference' => 'test', 'paid_at' => now()->format('Y-m-d\TH:i:s\Z')])->assertStatus(409);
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
        $this->trustAction($p, 'resume')->assertOk();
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
