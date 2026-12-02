<?php

use App\Application\Telegram\Services\SpamBotCheck;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The owner, 2026-12-02: every invite session asks @SpamBot before it
 * adds and when it is done. The answer keeps which of the two it was, in
 * which run, and why the account is limited.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('telegram_account_spam_checks', function (Blueprint $table) {
            /* manual, before, after (the invite session), listener */
            $table->string('stage', 16)->nullable()->after('status');
            /* complaints, antispam, number, frozen - why it is limited, as the bot said */
            $table->string('reason', 16)->nullable()->after('stage');
            $table->string('run_id', 36)->nullable()->after('reason');
        });

        /* The answers kept so far are read again by the fuller reading (more of them understood, with why). */
        DB::table('telegram_account_spam_checks')
            ->whereNotNull('text')
            ->chunkById(500, function ($rows) {
                foreach ($rows as $row) {
                    $verdict = SpamBotCheck::verdict((string) $row->text);

                    DB::table('telegram_account_spam_checks')->where('id', $row->id)->update([
                        'status' => $verdict['status'],
                        'reason' => $verdict['reason'],
                        'limited_until' => $verdict['until']?->toDateTimeString() ?? $row->limited_until,
                    ]);
                }
            });
    }

    public function down(): void
    {
        Schema::table('telegram_account_spam_checks', function (Blueprint $table) {
            $table->dropColumn(['stage', 'reason', 'run_id']);
        });
    }
};
