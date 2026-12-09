<?php

namespace App\Console\Commands;

use Database\Seeders\AdCampaignSeeder;
use Illuminate\Console\Command;
use Illuminate\Console\ConfirmableTrait;
use Illuminate\Validation\ValidationException;

class SeedAds extends Command
{
    use ConfirmableTrait;

    protected $signature = 'ads:seed
        {--advertiser= : Advertiser account ID for new campaigns}
        {--campaign= : Existing campaign ID to add creatives to}
        {--campaigns= : Number of new campaigns, 1–100 (default 3)}
        {--creatives= : Creatives per campaign, 1–20 or 0 for new campaigns (default 2)}
        {--campaign-status= : draft, active, paused, or ended (default draft)}
        {--creative-status= : pending_review, approved, rejected, or paused (default pending_review)}
        {--country= : Target country for new campaigns (default US)}
        {--server-category= : Target server category for new campaigns (default survival)}
        {--language= : Creative language (default en)}
        {--daily-budget-micros= : Daily budget for new campaigns (default 10000000)}
        {--total-budget-micros= : Total budget for new campaigns (default 100000000)}
        {--prefix= : Campaign and creative name prefix (default Demo)}
        {--force : Run in production without confirmation}';

    protected $description = 'Seed ad campaigns and chat creatives for an existing advertiser or campaign';

    public function handle(AdCampaignSeeder $seeder): int
    {
        if (! $this->confirmToProceed()) {
            return self::FAILURE;
        }

        try {
            $options = array_filter(
                $this->options(),
                fn (mixed $value, string $name): bool => $value !== null || $this->input->hasParameterOption('--'.$name, true),
                ARRAY_FILTER_USE_BOTH,
            );
            $result = $seeder->run($options);
        } catch (ValidationException $exception) {
            foreach ($exception->validator->errors()->all() as $message) {
                $this->error($message);
            }

            return self::INVALID;
        }

        $this->info("Created {$result['campaigns']} campaign(s) and {$result['creatives']} creative(s) for advertiser account #{$result['advertiser']}.");

        return self::SUCCESS;
    }
}
