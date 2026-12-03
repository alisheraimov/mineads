<?php

namespace Database\Factories;

use App\Models\AdDelivery;
use App\Models\PlayerSession;
use App\Models\PublisherAccount;
use App\Models\RawImpressionEvent;
use App\Models\Server;
use App\Services\PublisherAllowanceService;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Facades\DB;

class RawImpressionEventFactory extends Factory
{
    public function withReservation(): static
    {
        return $this->afterCreating(function (RawImpressionEvent $raw): void {
            DB::transaction(function () use ($raw): void {
                $delivery = AdDelivery::findOrFail($raw->ad_delivery_id);
                $publisher = PublisherAccount::lockForUpdate()->findOrFail($delivery->server->publisher_account_id);
                $service = app(PublisherAllowanceService::class);
                $r = DB::table('publisher_delivery_reservations')->where('ad_delivery_id', $delivery->id)->first();
                if (! $r) {
                    $id = $service->reserve($publisher, $delivery);
                    $r = DB::table('publisher_delivery_reservations')->find($id);
                }
                if (! $r) {
                    throw new \RuntimeException('Fixture exceeds publisher allowance.');
                }
                $raw->update(['publisher_reservation_id' => $r->id, 'publisher_account_id' => $publisher->id]);
                $service->consume($r, 1);
            });
        });
    }

    public function definition(): array
    {
        $playerHash = hash('sha256', fake()->uuid());

        return [
            'ad_delivery_id' => AdDelivery::factory(),
            'server_id' => Server::factory(),
            'player_session_id' => PlayerSession::factory(),
            'player_hash' => $playerHash,
            'displayed_at' => now()->subMinutes(fake()->numberBetween(1, 120)),
            'received_at' => now()->subMinutes(fake()->numberBetween(1, 119)),
            'validation_status' => 'pending',
            'invalid_reason' => null,
            'risk_score' => 0,
            'validated_at' => null,
        ];
    }
}
