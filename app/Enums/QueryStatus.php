<?php

namespace App\Enums;

/**
 * A request's status in the CRM (crm.zanjeer.uz, "query_status_id").
 */
enum QueryStatus: int
{
    case ACTUAL = 11;
    case LOOKING_FOR_CARRIER = 12;
    case CARRIER_RATE_OFFERED = 13;
    case WAITING_FOR_CUSTOMER = 14;
    case COMMERCIAL_PROPOSAL_SENT = 18;
    case APPROVED = 15;
    case PLACED = 16;
    case CANCELED = 17;

    /**
     * A cargo the sender bot keeps posting into the groups: "Актуальный"
     * (the owner, 12-10) and "Поиск перевозчика" (12-11: a carrier is still
     * looked for).
     */
    public function isActual(): bool
    {
        return in_array($this, [self::ACTUAL, self::LOOKING_FOR_CARRIER], true);
    }

    public function label(): string
    {
        return match ($this) {
            self::ACTUAL => 'Актуальный',
            self::LOOKING_FOR_CARRIER => 'Поиск перевозчика',
            self::CARRIER_RATE_OFFERED => 'Ставка перевозчика',
            self::WAITING_FOR_CUSTOMER => 'Ждём клиента',
            self::COMMERCIAL_PROPOSAL_SENT => 'КП отправлено',
            self::APPROVED => 'Одобрен',
            self::PLACED => 'Размещён',
            self::CANCELED => 'Отменён',
        };
    }
}
