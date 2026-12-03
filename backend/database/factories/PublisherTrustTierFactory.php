<?php

namespace Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;

class PublisherTrustTierFactory extends Factory
{
    public function definition(): array
    {
        return ['name' => fake()->unique()->words(3, true), 'position' => fake()->unique()->numberBetween(100, 100000), 'hourly_impressions' => 500, 'daily_impressions' => 2000, 'daily_charge_micros' => 10000000, 'minimum_days' => 7, 'minimum_valid_impressions' => 5000, 'maximum_invalid_percent' => 2];
    }
}
