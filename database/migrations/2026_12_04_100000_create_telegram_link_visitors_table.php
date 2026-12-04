<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Who of the people following the sender bot's links is one of us (the
 * owner, 12-04: tell our own visits from the drivers'). One line per person
 * (telegram_link_clicks.visitor), not per visit, so a mark covers every
 * visit of that phone, before and after.
 *
 *   ours    - one of us (true), or marked "not ours" by hand (false);
 *   reason  - ip: came from one of our addresses; login: was logged in to
 *             the panel in that browser; manual: marked in the panel;
 *   user_id - who was logged in (login) or who marked it (manual).
 *
 * A hand mark is never changed by an ip / login one.
 *
 * telegram_link_clicks.ip: the address of every visit from now on (the
 * owner, 12-04), so our addresses mark the visits made before they were
 * typed in too.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('telegram_link_visitors', function (Blueprint $table) {
            $table->char('visitor', 40)->primary();
            $table->boolean('ours')->default(true)->index();
            $table->string('reason', 8);
            $table->unsignedBigInteger('user_id')->nullable();
            $table->timestamps();
        });

        Schema::table('telegram_link_clicks', function (Blueprint $table) {
            $table->string('ip', 45)->nullable()->after('visitor')->index();
        });
    }

    public function down(): void
    {
        Schema::table('telegram_link_clicks', function (Blueprint $table) {
            $table->dropIndex(['ip']);
            $table->dropColumn('ip');
        });

        Schema::dropIfExists('telegram_link_visitors');
    }
};
