<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The owner, 2026-12-02: who is invited is chosen - the inactive (status
 * shows 4+ days, "this week", "this month", "long ago"), the slightly
 * active (72-96 h), the active, those who wrote in our groups, or every
 * green. The join bot now notes who writes in our groups (our_posted_at).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('telegram_scraped_users', function (Blueprint $table) {
            $table->timestamp('our_posted_at')->nullable()->after('our_group_at');
            $table->index('our_posted_at');
            $table->index(['invite_ok', 'seen_status', 'last_seen_at'], 'tsu_invite_seen_index');
        });
    }

    public function down(): void
    {
        Schema::table('telegram_scraped_users', function (Blueprint $table) {
            $table->dropIndex('tsu_invite_seen_index');
            $table->dropIndex(['our_posted_at']);
            $table->dropColumn('our_posted_at');
        });
    }
};
