<?php

namespace Database\Seeders;

use App\Models\PublisherPayoutMethod;
use Illuminate\Database\Seeder;

class PublisherPayoutMethodSeeder extends Seeder
{
    public function run(): void
    {
        if (app()->environment(['local', 'testing'])) {
            PublisherPayoutMethod::factory()->create();
        }
    }
}
