<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * The owner, 12-02: a person's post goes at most 5 times (1 is fine), and a
 * person sends at most 100 rounds a day - the day limit now counts rounds
 * (one round = the post once into every group), not posts started.
 *
 * The saved common limits get max_times 5 and per_day 100. A person's own
 * day limit was in posts: times 5 keeps what it meant (1 post = 5 rounds).
 */
return new class extends Migration
{
    private const MAX_PER_DAY = 500;

    public function up(): void
    {
        if (Schema::hasTable('telegram_settings')) {
            $row = DB::table('telegram_settings')->where('key', 'sender_bot.limits')->first();

            if ($row !== null) {
                $value = json_decode((string) $row->value, true);
                $value = is_array($value) ? $value : [];

                DB::table('telegram_settings')->where('key', 'sender_bot.limits')->update([
                    'value' => json_encode([...$value, 'max_times' => 5, 'per_day' => 100], JSON_UNESCAPED_UNICODE),
                    'updated_at' => now(),
                ]);
            }
        }

        if (Schema::hasTable('telegram_sender_bot_users')) {
            DB::table('telegram_sender_bot_users')
                ->where('limit_per_day', '>', 0)
                ->update(['limit_per_day' => DB::raw('CASE WHEN limit_per_day * 5 > ' . self::MAX_PER_DAY . ' THEN ' . self::MAX_PER_DAY . ' ELSE limit_per_day * 5 END')]);
        }
    }

    public function down(): void
    {
        //
    }
};
