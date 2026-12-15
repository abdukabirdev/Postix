<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * The profile bot (Zanjeer Security), 12-14: the people who talked to it -
 * the language they chose at the start and when they accepted the terms
 * (which version). Nothing of a profile is kept before its owner accepted.
 *
 * The profiles connected before the terms existed keep working: their
 * owners are taken as having accepted them now.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('telegram_security_bot_users', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('user_id')->unique();
            $table->string('name', 255)->nullable();
            $table->string('username', 64)->nullable();
            $table->string('language', 2)->nullable();
            $table->timestamp('agreed_at')->nullable();
            $table->unsignedSmallInteger('agreed_version')->nullable();
            $table->timestamp('declined_at')->nullable();
            $table->timestamp('asked_at')->nullable();
            $table->timestamps();
        });

        $now = now();

        DB::table('telegram_security_bot_connections')
            ->select('user_id', DB::raw('MAX(name) as name'), DB::raw('MAX(username) as username'))
            ->where('user_id', '>', 0)
            ->groupBy('user_id')
            ->get()
            ->each(static function ($profile) use ($now): void {
                DB::table('telegram_security_bot_users')->insert([
                    'user_id' => $profile->user_id,
                    'name' => $profile->name,
                    'username' => $profile->username,
                    'agreed_at' => $now,
                    'agreed_version' => 1,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            });
    }

    public function down(): void
    {
        Schema::dropIfExists('telegram_security_bot_users');
    }
};
