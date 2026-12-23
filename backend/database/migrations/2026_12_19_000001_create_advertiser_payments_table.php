<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('advertiser_payments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('advertiser_account_id')->constrained()->restrictOnDelete();
            $table->string('bank_reference', 150)->unique();
            $table->unsignedBigInteger('submitted_amount_micros');
            $table->unsignedBigInteger('received_amount_micros')->nullable();
            $table->string('receipt_path');
            $table->string('receipt_mime', 100);
            $table->string('status')->default('pending')->index();
            $table->foreignId('reviewer_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('reviewer_name')->nullable();
            $table->text('review_note')->nullable();
            $table->json('review_history')->nullable();
            $table->timestamp('reviewed_at')->nullable();
            $table->timestamps();
            $table->index(['advertiser_account_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('advertiser_payments');
    }
};
