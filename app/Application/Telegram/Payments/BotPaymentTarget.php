<?php

declare(strict_types=1);

namespace App\Application\Telegram\Payments;

use App\Models\Telegram\TelegramBotOrder;
use Illuminate\Support\Carbon;

/**
 * A bot that sells its subscription (SenderBotPayments, SecurityBotPayments):
 * what BotPayments asks of it. Each tells its people in its own words and
 * keeps its own state (the sender bot's status, the profile bot's access)
 * in step with the subscription.
 */
interface BotPaymentTarget
{
    /** May pay now: not shut out by the admin (rejected, blocked, closed). */
    public function canPay(int $userId): bool;

    /**
     * Uses the bot for free (ours, the admin, let in free by hand) and is
     * not put on the payment: time given to them would mean nothing.
     */
    public function free(int $userId): bool;

    /**
     * Time given without a payment (BotPayments::grant: a coupon, or by
     * hand in the panel): let in until $until, told in the bot's words.
     * $kind: TelegramBotGrant::COUPON / MANUAL.
     */
    public function granted(int $userId, Carbon $until, string $kind, int $minutes): void;

    /** Paid: let in until $until, told, the admin told. */
    public function paid(int $userId, Carbon $until, TelegramBotOrder $order): void;

    /** The subscription ended (or a refund took its days back): shut, told, with the pay buttons. */
    public function ended(int $userId): void;

    /** A refund (Payme): the subscription ends at $until now, or is gone (null). */
    public function refunded(int $userId, ?Carbon $until, TelegramBotOrder $order): void;

    /** The month could not be taken from the kept card ($card: its last digits): told, with the pay buttons. */
    public function cardFailed(int $userId, string $card): void;

    /** Ends in a few days: told, with the pay buttons. */
    public function remind(int $userId, Carbon $until): void;

    /**
     * Names for the panel.
     *
     * @param list<int> $userIds
     *
     * @return array<int, array{name: string|null, username: string|null}>
     */
    public function people(array $userIds): array;
}
