<?php

namespace Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;

class CountryRateFactory extends Factory
{
    public function definition(): array
    {
        return [
            'country_code' => fake()->unique()->countryCode(),
            'cpm_micros' => fake()->randomElement([750000, 1250000, 2000000, 3000000]),
        ];
    }
}
