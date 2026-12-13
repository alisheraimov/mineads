<?php

namespace Tests\Feature;

use App\Models\CountryRate;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CountryRateTest extends TestCase
{
    use RefreshDatabase;

    public function test_country_price_takes_priority_over_the_fallback(): void
    {
        $fallback = CountryRate::factory()->create(['country_code' => null]);
        $us = CountryRate::factory()->create(['country_code' => 'US']);

        $this->assertSame($us->id, CountryRate::forCountry('US')->id);
        $this->assertSame($fallback->id, CountryRate::forCountry('CA')->id);
        $this->assertSame($fallback->id, CountryRate::forCountry(null)->id);
    }

    public function test_unpriced_country_without_a_fallback_has_no_rate(): void
    {
        CountryRate::factory()->create(['country_code' => 'US']);

        $this->assertNull(CountryRate::forCountry('CA'));
    }

    public function test_only_one_fallback_rate_is_allowed(): void
    {
        CountryRate::factory()->create(['country_code' => null]);

        $this->expectException(UniqueConstraintViolationException::class);
        CountryRate::factory()->create(['country_code' => null]);
    }
}
