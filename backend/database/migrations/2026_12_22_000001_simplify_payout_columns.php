<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $duplicates = DB::table('payouts')
            ->selectRaw('COALESCE(external_reference, provider_payout_id) as reference, COUNT(*) as total')
            ->whereRaw('COALESCE(external_reference, provider_payout_id) IS NOT NULL')
            ->groupByRaw('COALESCE(external_reference, provider_payout_id)')
            ->havingRaw('COUNT(*) > 1')->exists();
        if ($duplicates) {
            throw new RuntimeException('Duplicate payout references must be reconciled before simplifying payouts.');
        }

        foreach (DB::table('payouts')->orderBy('id')->cursor() as $payout) {
            $destination = $payout->destination_encrypted ? json_decode(Crypt::decryptString($payout->destination_encrypted), true, 512, JSON_THROW_ON_ERROR) : [];
            $method = $payout->payment_method;
            if ($method && empty($destination['method'])) {
                $destination['method'] = $method;
            }
            $reference = $payout->external_reference ?? $payout->provider_payout_id;
            if (($payout->provider && $payout->provider !== 'manual' && $payout->provider !== $method)
                || ($payout->provider_payout_id && $payout->provider_payout_id !== $reference)) {
                DB::table('payout_events')->insert([
                    'payout_id' => $payout->id, 'actor_name' => 'System', 'action' => 'migrated',
                    'details' => json_encode(['legacy_provider' => $payout->provider, 'legacy_provider_payout_id' => $payout->provider_payout_id], JSON_THROW_ON_ERROR),
                    'created_at' => now(), 'updated_at' => now(),
                ]);
            }
            DB::table('payouts')->where('id', $payout->id)->update([
                'external_reference' => $reference,
                'destination_encrypted' => $destination ? Crypt::encryptString(json_encode($destination, JSON_THROW_ON_ERROR)) : null,
            ]);
        }

        Schema::table('payouts', function (Blueprint $table) {
            $table->dropUnique('payout_payment_reference_unique');
            $table->dropUnique('payouts_provider_payout_id_unique');
            $table->dropColumn(['provider', 'provider_payout_id', 'payment_method', 'version', 'payout_method_version']);
        });
        Schema::table('payouts', function (Blueprint $table) {
            $table->unique('external_reference', 'payout_external_reference_unique');
        });
    }

    public function down(): void
    {
        Schema::table('payouts', function (Blueprint $table) {
            $table->dropUnique('payout_external_reference_unique');
            $table->string('provider')->nullable();
            $table->string('provider_payout_id')->nullable()->unique();
            $table->string('payment_method', 50)->nullable();
            $table->unsignedInteger('version')->default(1);
            $table->unsignedInteger('payout_method_version')->nullable();
        });
        foreach (DB::table('payouts')->orderBy('id')->cursor() as $payout) {
            $destination = $payout->destination_encrypted ? json_decode(Crypt::decryptString($payout->destination_encrypted), true, 512, JSON_THROW_ON_ERROR) : [];
            DB::table('payouts')->where('id', $payout->id)->update([
                'provider' => $destination['method'] ?? 'manual',
                'payment_method' => $payout->status === 'paid' ? ($destination['method'] ?? null) : null,
            ]);
        }
        Schema::table('payouts', function (Blueprint $table) {
            $table->unique(['payment_method', 'external_reference'], 'payout_payment_reference_unique');
        });
    }
};
