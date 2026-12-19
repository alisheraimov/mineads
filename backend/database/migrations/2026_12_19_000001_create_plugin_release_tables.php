<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('plugin_releases', function (Blueprint $table) {
            $table->id();
            $table->string('version', 64)->unique();
            $table->string('file_path');
            $table->unsignedBigInteger('file_size');
            $table->foreignId('uploaded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('plugin_settings', function (Blueprint $table) {
            $table->unsignedTinyInteger('id')->primary();
            $table->string('minimum_version', 64)->nullable();
            $table->timestamps();
        });

        DB::table('plugin_settings')->insert(['id' => 1, 'minimum_version' => null, 'created_at' => now(), 'updated_at' => now()]);
    }

    public function down(): void
    {
        Schema::dropIfExists('plugin_settings');
        Schema::dropIfExists('plugin_releases');
    }
};
