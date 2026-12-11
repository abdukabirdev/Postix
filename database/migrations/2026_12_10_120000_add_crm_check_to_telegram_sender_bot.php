<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * The cargo requests from the channel go by their status in the CRM (the
 * owner, 12-10): before each round the CRM is asked; while the request is
 * "Актуальный" it goes again and again, once it is not, its copies are
 * deleted from the groups.
 *
 * Posts:
 *   until_crm - goes while the CRM says the request is actual, not `times`
 *     rounds (the requests still open now are made so too).
 *
 * telegram_sender_bot_cargos - one row per request number (custom_id, the
 * id everything of ours goes by): its last status in the CRM, how many
 * times and when it went, when it was taken out of the groups.
 *
 * telegram_sender_bot_cargo_rounds - each time it went: when, into how
 * many groups, how many copies got there.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('telegram_sender_bot_posts', function (Blueprint $table) {
            $table->boolean('until_crm')->default(false)->after('relay_ref');
        });

        Schema::create('telegram_sender_bot_cargos', function (Blueprint $table) {
            $table->id();
            $table->string('custom_id', 32)->unique();
            $table->unsignedBigInteger('sender_bot_post_id')->nullable()->index();
            $table->unsignedBigInteger('crm_query_id')->nullable();
            $table->unsignedSmallInteger('crm_status')->nullable();
            $table->timestamp('crm_checked_at')->nullable()->index();
            $table->string('crm_error', 255)->nullable();
            $table->unsignedInteger('rounds')->default(0);
            $table->unsignedInteger('copies')->default(0);
            $table->timestamp('first_sent_at')->nullable();
            $table->timestamp('last_sent_at')->nullable();
            $table->timestamp('removed_at')->nullable();
            $table->unsignedSmallInteger('removed_status')->nullable();
            $table->timestamps();
        });

        Schema::create('telegram_sender_bot_cargo_rounds', function (Blueprint $table) {
            $table->id();
            $table->foreignId('cargo_id')->constrained('telegram_sender_bot_cargos')->cascadeOnDelete();
            $table->unsignedBigInteger('sender_bot_post_id')->nullable();
            $table->unsignedInteger('round');
            $table->unsignedInteger('groups')->default(0);
            $table->unsignedInteger('copies')->default(0);
            $table->unsignedSmallInteger('crm_status')->nullable();
            $table->timestamp('sent_at')->index();
        });

        DB::table('telegram_sender_bot_posts')
            ->whereNotNull('relay_ref')
            ->whereIn('status', ['active', 'paused'])
            ->update(['until_crm' => true]);
    }

    public function down(): void
    {
        Schema::dropIfExists('telegram_sender_bot_cargo_rounds');
        Schema::dropIfExists('telegram_sender_bot_cargos');

        Schema::table('telegram_sender_bot_posts', function (Blueprint $table) {
            $table->dropColumn('until_crm');
        });
    }
};
