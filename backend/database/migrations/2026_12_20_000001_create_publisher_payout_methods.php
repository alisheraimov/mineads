<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('publisher_payout_methods', function (Blueprint $table) {
            $table->id();
            $table->foreignId('publisher_account_id')->unique()->constrained()->restrictOnDelete();
            $table->string('method', 30);
            $table->string('beneficiary_name');
            $table->char('country_code', 2);
            $table->text('details_encrypted');
            $table->string('display_hint', 100);
            $table->string('status', 20)->default('active')->index();
            $table->unsignedInteger('version')->default(1);
            $table->foreignId('verified_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('verified_at')->nullable();
            $table->text('review_note')->nullable();
            $table->timestamps();
        });
        Schema::table('payouts', function (Blueprint $table) {
            $table->foreignId('payout_method_id')->nullable()->constrained('publisher_payout_methods')->restrictOnDelete();
            $table->unsignedInteger('payout_method_version')->nullable();
            $table->text('destination_encrypted')->nullable();
        });
        Schema::create('publisher_payout_method_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('publisher_payout_method_id')->constrained()->restrictOnDelete();
            $table->foreignId('actor_id')->nullable()->constrained('users')->nullOnDelete();
            $table->unsignedInteger('version');
            $table->string('action', 30);
            $table->text('note')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('publisher_payout_method_events');
        Schema::table('payouts', function (Blueprint $table) {
            $table->dropConstrainedForeignId('payout_method_id');
            $table->dropColumn(['payout_method_version', 'destination_encrypted']);
        });
        Schema::dropIfExists('publisher_payout_methods');
    }
};
