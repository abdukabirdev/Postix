<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * The person said they are ill, away or already on it: until this time
 * only the penalties go to them, no words with them (PersonQuiet).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('operation_users', function (Blueprint $table): void {
            $table->timestamp('quiet_until')->nullable()->after('owner_wrote_at');
        });
    }

    public function down(): void
    {
        Schema::table('operation_users', function (Blueprint $table): void {
            $table->dropColumn('quiet_until');
        });
    }
};
