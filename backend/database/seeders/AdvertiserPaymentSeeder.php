<?php

namespace Database\Seeders;

use App\Models\AdvertiserPayment;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Storage;

class AdvertiserPaymentSeeder extends Seeder
{
    public function run(): void
    {
        if (! app()->environment(['local', 'testing'])) {
            return;
        }

        $path = 'advertiser-receipts/example.png';
        Storage::disk('local')->put($path, base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+/a9sAAAAASUVORK5CYII='));
        if (! AdvertiserPayment::where('bank_reference', 'DEMO-BANK-001')->exists()) {
            AdvertiserPayment::factory()->create(['bank_reference' => 'DEMO-BANK-001', 'receipt_path' => $path]);
        }
    }
}
