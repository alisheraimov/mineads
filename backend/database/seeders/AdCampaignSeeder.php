<?php

namespace Database\Seeders;

use App\Models\AdvertiserAccount;
use App\Models\Campaign;
use App\Services\AdminCreativeService;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class AdCampaignSeeder extends Seeder
{
    /**
     * @param  array<string, mixed>  $options  Options from ads:seed.
     * @return array{advertiser: int, campaigns: int, creatives: int}
     */
    public function run(array $options = []): array
    {
        $options = $this->validateOptions($options);

        return DB::transaction(function () use ($options): array {
            if (isset($options['campaign'])) {
                $campaign = Campaign::query()->lockForUpdate()->find($options['campaign']);

                if (! $campaign || $campaign->status === 'ended') {
                    throw ValidationException::withMessages(['campaign' => 'Choose an existing campaign that has not ended.']);
                }

                $advertiserId = $campaign->advertiser_account_id;
                $campaigns = collect([$campaign]);
                $createdCampaigns = 0;
            } else {
                $advertiser = AdvertiserAccount::query()->lockForUpdate()->find($options['advertiser']);

                if (! $advertiser) {
                    throw ValidationException::withMessages(['advertiser' => 'No advertiser account exists with that ID.']);
                }

                $advertiserId = $advertiser->id;
                $campaigns = collect();
                $createdCampaigns = (int) $options['campaigns'];
                $batch = Str::random(8);

                for ($number = 1; $number <= $createdCampaigns; $number++) {
                    $campaign = $advertiser->campaigns()->create([
                        'name' => "{$options['prefix']} Campaign {$number}-{$batch}",
                        'status' => $options['campaign-status'],
                        'daily_budget_micros' => $options['daily-budget-micros'],
                        'total_budget_micros' => $options['total-budget-micros'],
                        'starts_at' => now()->subDay(),
                        'ends_at' => $options['campaign-status'] === 'ended' ? now() : now()->addDays(30),
                    ]);
                    $campaign->targets()->create([
                        'country_code' => $options['country'],
                        'server_category' => $options['server-category'],
                    ]);
                    $campaigns->push($campaign);
                }
            }

            $creativeStatus = $options['creative-status'];
            $creativesPerCampaign = (int) $options['creatives'];

            foreach ($campaigns as $campaign) {
                for ($number = 1; $number <= $creativesPerCampaign; $number++) {
                    $campaign->creatives()->create([
                        'name' => "{$options['prefix']} Creative {$number}",
                        'type' => 'chat',
                        'message_text' => "[Sponsored] Sample chat ad {$number}. Visit Example.com to learn more.",
                        'click_url' => 'https://example.com/',
                        'status' => $creativeStatus === 'paused' ? 'approved' : $creativeStatus,
                        'is_paused' => $creativeStatus === 'paused',
                        'language' => $options['language'],
                        'rejection_reason' => $creativeStatus === 'rejected' ? 'Sample moderation rejection.' : null,
                        'review_submitted_at' => now(),
                    ]);
                }
            }

            DB::afterCommit(fn () => app(AdminCreativeService::class)->invalidate($advertiserId));

            return [
                'advertiser' => $advertiserId,
                'campaigns' => $createdCampaigns,
                'creatives' => $campaigns->count() * $creativesPerCampaign,
            ];
        });
    }

    /**
     * @param  array<string, mixed>  $options
     * @return array<string, mixed>
     */
    private function validateOptions(array $options): array
    {
        $existingCampaign = isset($options['campaign']);
        $options += ['creatives' => 2, 'creative-status' => 'pending_review', 'language' => 'en', 'prefix' => 'Demo'];

        if (! $existingCampaign) {
            $options += [
                'campaigns' => 3,
                'campaign-status' => 'draft',
                'country' => 'US',
                'server-category' => 'survival',
                'daily-budget-micros' => 10000000,
                'total-budget-micros' => 100000000,
            ];
        }

        return Validator::make($options, [
            'advertiser' => ['required_without:campaign', 'missing_with:campaign', 'integer', 'min:1'],
            'campaign' => ['sometimes', 'required', 'integer', 'min:1'],
            'campaigns' => ['sometimes', 'required', 'missing_with:campaign', 'integer', 'between:1,100'],
            'creatives' => ['required', 'integer', $existingCampaign ? 'between:1,20' : 'between:0,20'],
            'campaign-status' => ['sometimes', 'required', 'missing_with:campaign', Rule::in(['draft', 'active', 'paused', 'ended'])],
            'creative-status' => ['required', Rule::in(['pending_review', 'approved', 'rejected', 'paused'])],
            'country' => ['sometimes', 'required', 'missing_with:campaign', Rule::in(config('campaigns.countries'))],
            'server-category' => ['sometimes', 'required', 'missing_with:campaign', Rule::in(config('servers.categories'))],
            'language' => ['required', Rule::in(config('campaigns.languages'))],
            'daily-budget-micros' => ['sometimes', 'required', 'missing_with:campaign', 'integer', 'between:10000,1000000000000'],
            'total-budget-micros' => ['sometimes', 'required', 'missing_with:campaign', 'integer', 'gte:daily-budget-micros', 'max:1000000000000'],
            'prefix' => ['required', 'string', 'max:100'],
        ])->validate();
    }
}
