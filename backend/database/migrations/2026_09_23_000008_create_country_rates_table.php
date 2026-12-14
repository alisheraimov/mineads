<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('country_rates', function (Blueprint $table) {
            $table->id();
            $table->string('country_code', 2)->nullable()->unique();
            $table->unsignedBigInteger('cpm_micros');
            $table->timestamps();
        });

        DB::statement('CREATE UNIQUE INDEX country_rates_single_default ON country_rates ((1)) WHERE country_code IS NULL');

        Schema::table('ad_deliveries', function (Blueprint $table) {
            $table->foreignId('country_rate_id')->nullable()->after('creative_id')->constrained()->nullOnDelete();
            $table->unsignedBigInteger('cpm_micros')->nullable()->after('country_rate_id');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('ad_deliveries', function (Blueprint $table) {
            $table->dropConstrainedForeignId('country_rate_id');
            $table->dropColumn('cpm_micros');
        });

        Schema::dropIfExists('country_rates');
    }
};
