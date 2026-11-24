<?php

use App\Application\Telegram\Ai\AiAddress;
use App\Models\Telegram\OperationUser;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * "Older" next to "respectful" (owner, 2026-11-24): respectful is «вы»
 * and no more; older is «вы» and "Имя ака" / "Имя опа". The women already
 * marked respectful were meant as "Зухра опа" the day before - they become
 * older; the men stay respectful ("Суннатилла" is «вы», not "ака").
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('operation_users', function (Blueprint $table) {
            $table->boolean('older')->default(false)->after('respectful');
        });

        OperationUser::query()->where('respectful', true)->get()
            ->filter(fn (OperationUser $person): bool => AiAddress::isWoman($person) === true)
            ->each(fn (OperationUser $person) => $person->forceFill(['older' => true])->saveQuietly());
    }

    public function down(): void
    {
        Schema::table('operation_users', function (Blueprint $table) {
            $table->dropColumn('older');
        });
    }
};
