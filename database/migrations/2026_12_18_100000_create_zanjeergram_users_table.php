<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * The ZanjeerGram desktop client, 12-18: every account logged in to it, sent
 * by the client on each start (POST /api/zanjeergram/users). One line per
 * Telegram user_id; first_seen_at is the first start, everything else is
 * what the last start sent. GET /api/zanjeergram/users/{user_id} only says
 * whether the line exists ("uses ZanjeerGram" on a profile).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('zanjeergram_users', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('user_id')->unique();
            $table->string('phone', 32)->nullable();
            $table->string('username', 64)->nullable();
            $table->string('first_name', 255)->nullable();
            $table->string('last_name', 255)->nullable();
            $table->string('app_version', 32)->nullable();
            $table->string('os', 255)->nullable();
            $table->timestamp('first_seen_at')->nullable();
            $table->timestamp('last_seen_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('zanjeergram_users');
    }
};
