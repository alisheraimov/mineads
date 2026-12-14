<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('validated_impressions', function (Blueprint $table): void {
            $table->foreignId('reversal_event_id')->nullable()->constrained('admin_user_events')->restrictOnDelete();
        });
        DB::table('raw_impression_events')->where('validation_status', 'review')
            ->update(['validation_status' => 'pending', 'invalid_reason' => null, 'validated_at' => null]);
        Schema::table('raw_impression_events', function (Blueprint $table): void {
            $table->dropColumn('publisher_held');
        });
    }

    public function down(): void
    {
        if (DB::table('validated_impressions')->whereNotNull('reversal_event_id')->exists()) {
            throw new RuntimeException('Cannot remove financial reversal history.');
        }
        Schema::table('raw_impression_events', function (Blueprint $table): void {
            $table->boolean('publisher_held')->default(false);
        });
        Schema::table('validated_impressions', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('reversal_event_id');
        });
    }
};
