<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * The owner, 12-23: the lawyer's terms go into the CRM's contragent cards
 * by themselves (App\Application\Telegram\Contracts\ContractCrm). Where
 * each answered contract stands there.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('telegram_contracts', function (Blueprint $table): void {
            $table->string('crm_status', 16)->nullable()->index()
                ->comment('Условия в CRM: sent - сохранены, not_found - нет такого ИНН, invalid - CRM не приняла, no_inn - ИНН не годится, no_decision - в ответе нет решения, replaced - есть ответ новее по тому же ИНН, outdated - в CRM ответ новее; пусто при ответе юриста - ждёт отправки');
            $table->unsignedBigInteger('crm_id')->nullable()->comment('ID контрагента в CRM');
            $table->string('crm_error', 500)->nullable()->comment('Почему CRM не приняла');
            $table->dateTime('crm_sent_at')->nullable()->comment('Когда отправлено в CRM в последний раз');
            $table->char('crm_hash', 40)->nullable()->comment('Что отправлено: другой - условия изменились, отправить снова');
        });
    }

    public function down(): void
    {
        Schema::table('telegram_contracts', function (Blueprint $table): void {
            $table->dropIndex(['crm_status']);
            $table->dropColumn(['crm_status', 'crm_id', 'crm_error', 'crm_sent_at', 'crm_hash']);
        });
    }
};
