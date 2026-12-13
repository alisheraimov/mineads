<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('impression_report_receipts', function (Blueprint $table): void {
            $table->foreignId('server_id')->constrained()->cascadeOnDelete();
            $table->string('report_id', 128);
            $table->char('payload_hash', 64);
            $table->unsignedSmallInteger('accepted');
            $table->unsignedSmallInteger('duplicates');
            $table->primary(['server_id', 'report_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('impression_report_receipts');
    }
};
