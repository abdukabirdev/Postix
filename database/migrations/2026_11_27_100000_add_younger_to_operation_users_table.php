<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * "Younger" next to "older" and "respectful" (owner, 2026-11-27): one of
 * his own, a younger sister or brother - «ты», the name or the nickname he
 * uses ("Уми"), never "опа" / "ака", no morning greeting from us. A woman
 * with no flag is taken as older; this flag says she is not.
 *
 * Umida Rajabova is the case that showed it: the AI wrote her "Умида опа,
 * нима гап?" and she answered "не туда попали"; he talks to her as "Уми",
 * on «ты» ("статусини ўзгартириб қўйгин").
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('operation_users', function (Blueprint $table) {
            $table->boolean('younger')->default(false)->after('older');
        });

        DB::table('operation_users')
            ->where('name', 'like', 'RAJABOVA UMIDA%')
            ->update(['younger' => true, 'older' => false, 'respectful' => false]);
    }

    public function down(): void
    {
        Schema::table('operation_users', function (Blueprint $table) {
            $table->dropColumn('younger');
        });
    }
};
