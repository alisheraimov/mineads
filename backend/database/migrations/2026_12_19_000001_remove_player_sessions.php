<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('raw_impression_events', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('player_session_id');
        });

        Schema::dropIfExists('player_sessions');
    }

    public function down(): void
    {
        Schema::create('player_sessions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('server_id')->constrained()->cascadeOnDelete();
            $table->string('player_hash', 128);
            $table->string('session_token', 128)->unique();
            $table->string('country_code', 2)->nullable()->index();
            $table->string('language', 16)->nullable()->index();
            $table->timestamp('joined_at')->index();
            $table->timestamp('last_seen_at')->nullable()->index();
            $table->timestamps();
            $table->index(['server_id', 'player_hash']);
        });

        Schema::table('raw_impression_events', function (Blueprint $table): void {
            $table->foreignId('player_session_id')->nullable()->constrained()->nullOnDelete();
        });
    }
};
