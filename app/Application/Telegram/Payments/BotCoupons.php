<?php

declare(strict_types=1);

namespace App\Application\Telegram\Payments;

use App\Models\Telegram\TelegramBotCoupon;
use App\Models\Telegram\TelegramBotGrant;
use App\Models\Telegram\TelegramBotSubscription;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Coupons (the owner, 12-21: "я не могу предоставить некоторым
 * пользователям доступ без своего участия - может купоны придумаем,
 * напишем туда сколько действует и кол-во пользователей"). A code made in
 * the panel gives that much of the subscription to that many people, each
 * once. The person types it in the bot (the «🎟 Ввести купон» button under
 * the price) or opens the coupon's link t.me/<bot>?start=cp_<CODE>.
 */
final class BotCoupons
{
    /** The button under the price, per bot: its callback data. */
    public const BUTTON = [
        BotPaymentSettings::SENDER => 'coupon',
        BotPaymentSettings::SECURITY => 'sb:coupon',
    ];

    /** /start cp_CODE - the coupon's link. */
    public const START_PREFIX = 'cp_';

    /** A made code: no 0/O, 1/I - read off a screen without a mistake. */
    private const ALPHABET = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';

    public const OK = 'ok';

    /** This person used it before: nothing more, the end as it is. */
    public const AGAIN = 'again';

    public const UNKNOWN = 'unknown';

    /** Uses the bot for free already. */
    public const FREE = 'free';

    /** Shut out (denied, banned): a coupon opens nothing. */
    public const CLOSED = 'closed';

    public function __construct(private readonly BotPayments $payments) {}

    /** The bot has a coupon that still works: the button is worth showing. */
    public function hasActive(string $bot): bool
    {
        return TelegramBotCoupon::query()
            ->where('bot', $bot)
            ->where('is_active', true)
            ->where(static fn ($q) => $q->whereNull('valid_until')->orWhere('valid_until', '>', now()))
            ->where(static fn ($q) => $q->whereNull('max_uses')->orWhereColumn('used', '<', 'max_uses'))
            ->exists();
    }

    /**
     * @param array{code?: string|null, minutes: int, max_uses?: int|null, valid_until?: Carbon|null, note?: string|null} $data
     */
    public function create(string $bot, array $data, ?int $by): TelegramBotCoupon
    {
        $code = self::normalize((string) ($data['code'] ?? ''));

        $coupon = TelegramBotCoupon::query()->create([
            'bot' => $bot,
            'code' => $code !== '' ? $code : $this->freshCode(),
            'minutes' => max(1, (int) $data['minutes']),
            'max_uses' => isset($data['max_uses']) ? max(1, (int) $data['max_uses']) : null,
            'valid_until' => $data['valid_until'] ?? null,
            'note' => isset($data['note']) && trim((string) $data['note']) !== '' ? mb_substr(trim((string) $data['note']), 0, 255) : null,
            'is_active' => true,
            'created_by' => $by,
        ]);

        Log::info('Bot coupon made', ['bot' => $bot, 'coupon' => $coupon->id, 'minutes' => $coupon->minutes, 'max_uses' => $coupon->max_uses, 'by' => $by]);

        return $coupon;
    }

    /** "  ab-12 cd " -> "AB-12CD": what the person typed, as codes are kept. */
    public static function normalize(string $code): string
    {
        return mb_strtoupper((string) preg_replace('/\s+/u', '', trim($code)));
    }

    /** A message that may be a coupon's code (typed without the button). */
    public static function looksLike(string $text): bool
    {
        return preg_match('/^[A-Z0-9][A-Z0-9_-]{3,31}$/', self::normalize($text)) === 1;
    }

    /** The code out of "/start cp_CODE", or null. */
    public static function fromStart(string $payload): ?string
    {
        return str_starts_with($payload, self::START_PREFIX) ? self::normalize(substr($payload, strlen(self::START_PREFIX))) : null;
    }

    /** The coupon's link for the person: the bot opens it and takes the code. */
    public static function link(?string $botUsername, TelegramBotCoupon $coupon): ?string
    {
        return $botUsername !== null && $botUsername !== ''
            ? 'https://t.me/' . ltrim($botUsername, '@') . '?start=' . self::START_PREFIX . $coupon->code
            : null;
    }

    /**
     * The person typed a code: the time it gives added (BotPayments::grant),
     * the person let in and told by the bot (BotPaymentTarget::granted).
     *
     * @return array{result: string, until: Carbon|null, coupon: TelegramBotCoupon|null}
     *               result: ok, again, unknown, off, expired, used_up, free, closed
     */
    public function redeem(string $bot, int $userId, string $code): array
    {
        $code = self::normalize($code);
        $target = $this->payments->target($bot);

        $answer = DB::transaction(function () use ($bot, $userId, $code, $target): array {
            $coupon = TelegramBotCoupon::query()->where('bot', $bot)->where('code', $code)->lockForUpdate()->first();

            if ($coupon === null) {
                return ['result' => self::UNKNOWN, 'until' => null, 'coupon' => null];
            }

            if (TelegramBotGrant::query()->where('coupon_id', $coupon->id)->where('telegram_user_id', $userId)->exists()) {
                $until = TelegramBotSubscription::query()->where('bot', $bot)->where('telegram_user_id', $userId)->value('paid_until');

                return ['result' => self::AGAIN, 'until' => $until !== null ? Carbon::parse($until) : null, 'coupon' => $coupon];
            }

            if (($refusal = $coupon->refusal()) !== null) {
                return ['result' => $refusal, 'until' => null, 'coupon' => $coupon];
            }

            if (! $target->canPay($userId)) {
                return ['result' => self::CLOSED, 'until' => null, 'coupon' => $coupon];
            }

            if ($target->free($userId)) {
                return ['result' => self::FREE, 'until' => null, 'coupon' => $coupon];
            }

            $coupon->forceFill(['used' => $coupon->used + 1])->save();
            $until = $this->payments->extend($bot, $userId, $coupon->minutes, TelegramBotGrant::COUPON, $coupon->id);

            return ['result' => self::OK, 'until' => $until, 'coupon' => $coupon];
        });

        if ($answer['result'] === self::OK) {
            try {
                $target->granted($userId, $answer['until']->copy(), TelegramBotGrant::COUPON, $answer['coupon']->minutes);
            } catch (\Throwable $e) {
                Log::warning('Bot coupon: the person not told', ['bot' => $bot, 'user_id' => $userId, 'error' => $e->getMessage()]);
            }
        } else {
            Log::info('Bot coupon refused', ['bot' => $bot, 'user_id' => $userId, 'code' => $code, 'result' => $answer['result']]);
        }

        return $answer;
    }

    private function freshCode(): string
    {
        do {
            $code = '';

            for ($i = 0; $i < 8; $i++) {
                $code .= self::ALPHABET[random_int(0, strlen(self::ALPHABET) - 1)];
            }
        } while (TelegramBotCoupon::query()->where('code', $code)->exists());

        return $code;
    }
}
