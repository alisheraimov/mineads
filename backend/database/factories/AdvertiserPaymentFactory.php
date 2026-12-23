<?php

namespace Database\Factories;

use App\Models\AdvertiserAccount;
use Illuminate\Database\Eloquent\Factories\Factory;

class AdvertiserPaymentFactory extends Factory
{
    public function definition(): array
    {
        return [
            'advertiser_account_id' => AdvertiserAccount::factory(),
            'bank_reference' => 'BANK-'.fake()->unique()->bothify('##########'),
            'submitted_amount_micros' => fake()->numberBetween(10, 500) * 1000000,
            'receipt_path' => 'advertiser-receipts/example.png',
            'receipt_mime' => 'image/png',
            'status' => 'pending',
        ];
    }
}
