<?php

namespace Tests\Feature;

use App\Models\AdCreative;
use App\Models\AdvertiserAccount;
use App\Models\Campaign;
use Faker\Generator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\ValidationException;
use LogicException;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class SeedAdsTest extends TestCase
{
    use RefreshDatabase;

    public function test_seeds_draft_campaigns_and_pending_creatives_without_using_faker(): void
    {
        $advertiser = AdvertiserAccount::factory()->create();
        $this->app->resolving(Generator::class, function (): never {
            throw new LogicException('Ad seeding must work without Faker.');
        });

        $this->artisan('ads:seed', ['--advertiser' => $advertiser->id])->assertSuccessful();

        $this->assertDatabaseCount('advertiser_accounts', 1);
        $this->assertDatabaseCount('campaigns', 3);
        $this->assertDatabaseCount('ad_creatives', 6);

        foreach ($advertiser->campaigns()->with(['targets', 'creatives'])->get() as $campaign) {
            $this->assertSame('draft', $campaign->status);
            $this->assertCount(1, $campaign->targets);
            $this->assertSame('US', $campaign->targets->first()->country_code);
            $this->assertSame('survival', $campaign->targets->first()->server_category);
            $this->assertCount(2, $campaign->creatives);

            foreach ($campaign->creatives as $creative) {
                $this->assertSame('pending_review', $creative->status);
                $this->assertSame('chat', $creative->type);
                $this->assertStringStartsWith('[Sponsored]', $creative->message_text);
                $this->assertSame('https://example.com/', $creative->click_url);
                $this->assertNotNull($creative->review_submitted_at);
            }
        }
    }

    public function test_creates_campaigns_without_creatives_using_custom_targeting_and_budgets(): void
    {
        $advertiser = AdvertiserAccount::factory()->create();

        $this->artisan('ads:seed', [
            '--advertiser' => $advertiser->id,
            '--campaigns' => 1,
            '--creatives' => 0,
            '--campaign-status' => 'paused',
            '--country' => 'BR',
            '--server-category' => 'skyblock',
            '--daily-budget-micros' => 50000000,
            '--total-budget-micros' => 250000000,
            '--prefix' => 'QA',
        ])->assertSuccessful();

        $campaign = $advertiser->campaigns()->sole();
        $this->assertSame('paused', $campaign->status);
        $this->assertStringStartsWith('QA ', $campaign->name);
        $this->assertDatabaseHas('campaigns', [
            'id' => $campaign->id,
            'daily_budget_micros' => 50000000,
            'total_budget_micros' => 250000000,
        ]);
        $this->assertDatabaseHas('campaign_targets', [
            'campaign_id' => $campaign->id,
            'country_code' => 'BR',
            'server_category' => 'skyblock',
        ]);
        $this->assertDatabaseCount('ad_creatives', 0);
    }

    public function test_appends_paused_creatives_to_one_campaign_and_refreshes_its_advertiser_cache(): void
    {
        $campaign = Campaign::factory()->create();
        $existingCreative = AdCreative::factory()->for($campaign)->create();
        $versionKey = "advertiser_campaigns_version:{$campaign->advertiser_account_id}";
        $dashboardKey = "advertiser_dashboard:{$campaign->advertiser_account_id}";
        Cache::put($versionKey, 'old-version');
        Cache::put($dashboardKey, 'old-dashboard');

        $this->artisan('ads:seed', [
            '--campaign' => $campaign->id,
            '--creatives' => 3,
            '--creative-status' => 'paused',
            '--language' => 'pt',
        ])->expectsOutput("Created 0 campaign(s) and 3 creative(s) for advertiser account #{$campaign->advertiser_account_id}.")
            ->assertSuccessful();

        $this->assertDatabaseCount('campaigns', 1);
        $this->assertDatabaseCount('ad_creatives', 4);
        $this->assertModelExists($existingCreative);
        $this->assertSame(3, $campaign->creatives()->where('status', 'approved')->where('is_paused', true)->where('language', 'pt')->count());
        $this->assertNotSame('old-version', Cache::get($versionKey));
        $this->assertNull(Cache::get($dashboardKey));
    }

    #[TestWith([['--country' => 'XX']])]
    #[TestWith([['--country' => '']])]
    #[TestWith([['--country' => null]])]
    #[TestWith([['--daily-budget-micros' => 50000000, '--total-budget-micros' => 25000000]])]
    #[TestWith([['--creatives' => '-1']])]
    public function test_invalid_options_leave_no_seeded_rows(array $options): void
    {
        $advertiser = AdvertiserAccount::factory()->create();

        $this->artisan('ads:seed', ['--advertiser' => $advertiser->id, ...$options])->assertExitCode(2);

        $this->assertDatabaseCount('campaigns', 0);
        $this->assertDatabaseCount('ad_creatives', 0);
    }

    public function test_rejects_campaign_creation_options_when_adding_creatives_to_a_campaign(): void
    {
        $campaign = Campaign::factory()->create();

        $this->artisan('ads:seed', ['--campaign' => $campaign->id, '--campaigns' => 1])->assertExitCode(2);

        $this->assertDatabaseCount('campaigns', 1);
        $this->assertDatabaseCount('ad_creatives', 0);
    }

    public function test_rejects_an_ended_campaign(): void
    {
        $campaign = Campaign::factory()->create(['status' => 'ended']);

        $this->artisan('ads:seed', ['--campaign' => $campaign->id])->assertExitCode(2);

        $this->assertDatabaseCount('ad_creatives', 0);
    }

    public function test_rolls_back_campaigns_and_targets_if_creative_creation_fails(): void
    {
        $advertiser = AdvertiserAccount::factory()->create();
        AdCreative::creating(function (): void {
            throw ValidationException::withMessages(['creative' => 'Fixture write failed.']);
        });

        $this->artisan('ads:seed', ['--advertiser' => $advertiser->id])
            ->expectsOutput('Fixture write failed.')
            ->assertExitCode(2);

        $this->assertDatabaseCount('campaigns', 0);
        $this->assertDatabaseCount('campaign_targets', 0);
        $this->assertDatabaseCount('ad_creatives', 0);
    }
}
