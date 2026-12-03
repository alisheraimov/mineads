<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('publisher_trust_tiers', function (Blueprint $t): void {
            $t->id();
            $t->string('name', 80)->unique();
            $t->unsignedInteger('position')->unique();
            $t->unsignedInteger('version')->default(1);
            $t->boolean('is_default')->default(false);
            $t->boolean('is_active')->default(true);
            $t->unsignedInteger('hourly_impressions');
            $t->unsignedInteger('daily_impressions');
            $t->unsignedBigInteger('daily_charge_micros');
            $t->unsignedInteger('minimum_days')->default(0);
            $t->unsignedInteger('minimum_valid_impressions')->default(0);
            $t->decimal('maximum_invalid_percent', 5, 2)->default(2);
            $t->timestamps();
        });
        foreach ([['Probation', 0, 500, 2000, 10000000, 0, 0], ['Established', 1, 2500, 15000, 75000000, 7, 5000], ['Trusted', 2, 10000, 100000, 500000000, 21, 50000]] as [$name,$position,$hour,$day,$money,$days,$valid]) {
            DB::table('publisher_trust_tiers')->insert(['name' => $name, 'position' => $position, 'is_default' => $position === 0, 'is_active' => true, 'hourly_impressions' => $hour, 'daily_impressions' => $day, 'daily_charge_micros' => $money, 'minimum_days' => $days, 'minimum_valid_impressions' => $valid, 'maximum_invalid_percent' => 2, 'created_at' => now(), 'updated_at' => now()]);
        }
        Schema::table('publisher_accounts', function (Blueprint $t): void {
            $t->foreignId('publisher_trust_tier_id')->nullable()->default(1)->constrained('publisher_trust_tiers')->restrictOnDelete();
            $t->timestamp('tier_entered_at')->nullable();
            $t->boolean('automatic_promotion')->default(true);
            $t->timestamp('serving_paused_at')->nullable();
            $t->timestamp('review_hold_at')->nullable();
            $t->string('pause_reason')->nullable();
            $t->json('pause_evidence')->nullable();
            $t->unsignedBigInteger('outstanding_charge_micros')->default(0);
            $t->unsignedInteger('trust_version')->default(1);
        });
        Schema::create('publisher_usage_windows', function (Blueprint $t): void {
            $t->id();
            $t->foreignId('publisher_account_id')->constrained()->restrictOnDelete();
            $t->string('kind', 8);
            $t->timestamp('starts_at');
            $t->timestamp('ends_at');
            $t->unsignedBigInteger('reserved_impressions')->default(0);
            $t->unsignedBigInteger('consumed_impressions')->default(0);
            $t->unsignedBigInteger('billed_micros')->default(0);
            $t->unique(['publisher_account_id', 'kind', 'starts_at'], 'publisher_usage_unique');
        });
        Schema::create('publisher_delivery_reservations', function (Blueprint $t): void {
            $t->id();
            $t->foreignId('publisher_account_id')->constrained()->restrictOnDelete();
            $t->foreignId('ad_delivery_id')->unique()->constrained()->restrictOnDelete();
            $t->foreignId('hour_window_id')->constrained('publisher_usage_windows')->restrictOnDelete();
            $t->foreignId('day_window_id')->constrained('publisher_usage_windows')->restrictOnDelete();
            $t->unsignedInteger('authorized_count');
            $t->unsignedInteger('reported_count')->default(0);
            $t->unsignedInteger('settled_count')->default(0);
            $t->unsignedBigInteger('unit_charge_micros');
            $t->unsignedBigInteger('outstanding_micros');
            $t->timestamp('expires_at')->index();
            $t->timestamp('expired_at')->nullable();
            $t->index(['expired_at', 'expires_at', 'publisher_account_id'], 'publisher_global_expiry');
            $t->timestamp('overreported_at')->nullable();
            $t->timestamps();
            $t->index(['publisher_account_id', 'overreported_at']);
            $t->index(['publisher_account_id', 'expired_at', 'expires_at'], 'publisher_expiry_lookup');
        });
        Schema::table('raw_impression_events', function (Blueprint $t): void {
            $t->foreignId('publisher_reservation_id')->nullable()->constrained('publisher_delivery_reservations')->restrictOnDelete();
            $t->foreignId('publisher_account_id')->nullable()->constrained()->restrictOnDelete();
            $t->boolean('publisher_held')->default(false);
            $t->index(['publisher_account_id', 'validated_at'], 'publisher_validation_time');
            $t->index(['publisher_account_id', 'received_at'], 'publisher_report_time');
        });
        Schema::table('admin_user_events', fn (Blueprint $t) => $t->unsignedBigInteger('actor_id')->nullable()->change());
    }

    public function down(): void
    {
        Schema::table('raw_impression_events', function (Blueprint $t): void {
            $t->dropForeign(['publisher_reservation_id']);
            $t->dropForeign(['publisher_account_id']);
            $t->dropIndex('publisher_validation_time');
            $t->dropIndex('publisher_report_time');
            $t->dropColumn(['publisher_reservation_id', 'publisher_account_id', 'publisher_held']);
        });
        Schema::dropIfExists('publisher_delivery_reservations');
        Schema::dropIfExists('publisher_usage_windows');
        Schema::table('publisher_accounts', function (Blueprint $t): void {
            $t->dropForeign(['publisher_trust_tier_id']);
            $t->dropColumn(['publisher_trust_tier_id', 'tier_entered_at', 'automatic_promotion', 'serving_paused_at', 'review_hold_at', 'pause_reason', 'pause_evidence', 'outstanding_charge_micros', 'trust_version']);
        });
        Schema::dropIfExists('publisher_trust_tiers');
    }
};
