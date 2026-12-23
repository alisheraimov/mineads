<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::dropIfExists('payout_earnings');
    }

    public function down(): void
    {
        Schema::create('payout_earnings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('payout_id')->constrained()->restrictOnDelete();
            $table->foreignId('publisher_ledger_entry_id')->constrained()->restrictOnDelete();
            $table->unsignedBigInteger('amount_micros');
            $table->unique(['payout_id', 'publisher_ledger_entry_id']);
        });
    }
};
