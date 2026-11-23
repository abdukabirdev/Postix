<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Voices and videos are kept both ways now: out = Shohruh to the person,
 * in = the person to Shohruh (OwnerMessageLog). Every row before this is his.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('telegram_owner_messages', function (Blueprint $table) {
            $table->string('direction', 3)->default('out')->after('kind')->index();
        });
    }

    public function down(): void
    {
        Schema::table('telegram_owner_messages', function (Blueprint $table) {
            $table->dropIndex(['direction']);
            $table->dropColumn('direction');
        });
    }
};
