<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
 * The owner, 12-16: the bill numbers Click and Payme see start high
 * (1 000 001), not at 1. MySQL never goes below the highest number already
 * there, so the bills made before keep theirs and nothing repeats.
 */
return new class extends Migration
{
    private const FIRST = 1000001;

    public function up(): void
    {
        $driver = DB::connection()->getDriverName();

        if ($driver === 'mysql' || $driver === 'mariadb') {
            DB::statement('ALTER TABLE telegram_bot_orders AUTO_INCREMENT = ' . self::FIRST);
        }
    }

    public function down(): void
    {
        /* Nothing: a number once given is never given again. */
    }
};
