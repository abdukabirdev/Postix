<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * A yes/no term the lawyer did not write is not sent to the CRM - unless it
 * stands there from an earlier answer: then "no" takes it away. So what the
 * CRM holds is kept (App\Application\Telegram\Contracts\ContractCrm).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('telegram_contracts', function (Blueprint $table): void {
            $table->json('crm_flags')->nullable()
                ->comment('Условия да/нет, которые CRM сохранила из этого договора: prepayment_minimum - не менее, vehicle_after_payment - машина после оплаты');
        });

        /* Sent before this: the CRM took only answers with both of them. */
        foreach ([true, false] as $minimum) {
            foreach ([true, false] as $vehicle) {
                DB::table('telegram_contracts')
                    ->whereNotNull('crm_id')
                    ->where('prepayment_minimum', $minimum)
                    ->where('vehicle_after_payment', $vehicle)
                    ->update(['crm_flags' => json_encode(['prepayment_minimum' => $minimum, 'vehicle_after_payment' => $vehicle])]);
            }
        }
    }

    public function down(): void
    {
        Schema::table('telegram_contracts', function (Blueprint $table): void {
            $table->dropColumn('crm_flags');
        });
    }
};
