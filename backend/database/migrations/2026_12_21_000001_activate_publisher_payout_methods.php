<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::table('publisher_payout_methods')->whereIn('status', ['pending_review', 'verified'])->update(['status' => 'active']);
        DB::table('publisher_payout_methods')->where('status', 'rejected')->update(['status' => 'invalid']);
    }

    public function down(): void
    {
        DB::table('publisher_payout_methods')->where('status', 'active')->update(['status' => 'pending_review']);
        DB::table('publisher_payout_methods')->where('status', 'invalid')->update(['status' => 'rejected']);
    }
};
