<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * operation_users.owner_wrote_at: when the account's owner (Shohruh) last
 * wrote to the person by hand. While it is fresh, nothing automatic talks
 * in that chat - no comment, greeting, nudge, call by name or answer
 * (OwnerTakeover). The penalties themselves still go.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('operation_users', 'owner_wrote_at')) {
            return;
        }

        Schema::table('operation_users', function (Blueprint $table) {
            $table->timestamp('owner_wrote_at')->nullable()->after('last_private_message_at');
        });
    }

    public function down(): void
    {
        if (! Schema::hasColumn('operation_users', 'owner_wrote_at')) {
            return;
        }

        Schema::table('operation_users', function (Blueprint $table) {
            $table->dropColumn('owner_wrote_at');
        });
    }
};
