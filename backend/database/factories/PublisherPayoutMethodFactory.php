<?php

namespace Database\Factories;

use App\Models\PublisherAccount;
use Illuminate\Database\Eloquent\Factories\Factory;

class PublisherPayoutMethodFactory extends Factory
{
    public function definition(): array
    {
        return [
            'publisher_account_id' => PublisherAccount::factory(),
            'method' => 'wise',
            'beneficiary_name' => fake()->name(),
            'country_code' => 'US',
            'details_encrypted' => ['type' => 'email', 'email' => fake()->unique()->safeEmail()],
            'display_hint' => 'Wise email',
            'status' => 'active',
            'version' => 1,
        ];
    }
}
