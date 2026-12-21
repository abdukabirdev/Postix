<?php

declare(strict_types=1);

namespace App\Application\Telegram\SecurityBot;

use App\Application\Telegram\Payments\BotPayments;
use App\Application\Telegram\Payments\BotPaymentSettings;
use App\Application\Telegram\Support\BotApiError;
use App\Models\Telegram\TelegramSecurityBotConnection;
use App\Models\Telegram\TelegramSecurityBotUser;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * The first steps with the bot (the owner, 12-14): the language, then what
 * the bot does, then its terms. Nothing of a profile is kept before its
 * owner accepted; then - how to add the bot, or (added already) the
 * greeting or the request to the admin.
 *
 * 12-21 (the owner): the terms are short (the data is kept by us, files 30
 * days, deletion on request, how the subscription works) and the one button
 * is «🚀 Приступить к использованию»; pressed - the price at once for
 * whoever pays (pitch()), before the bot is added to the profile.
 *
 * Raise TERMS_VERSION when the terms change: everyone is asked again
 * (and nothing of theirs is kept until they press) - not raised on 12-21,
 * so the ones already in keep working.
 */
final class SecurityBotOnboarding
{
    public const TERMS_VERSION = 1;

    /** The steps sent again to an owner who added the bot without answering, after this, minutes. */
    private const ASK_AGAIN_AFTER = 60;

    public function __construct(
        private readonly SecurityBotSettings $settings,
        private readonly SecurityBotOut $out,
        private readonly SecurityBotAccess $access,
        private readonly SecurityBotNotifier $notifier,
    ) {}

    public static function agreed(?int $userId): bool
    {
        if ($userId === null) {
            return false;
        }

        return TelegramSecurityBotUser::query()
            ->where('user_id', $userId)
            ->whereNotNull('agreed_at')
            ->where('agreed_version', '>=', self::TERMS_VERSION)
            ->exists();
    }

    /** The person as the bot knows them, their name kept fresh. */
    public function person(int $userId, array $from = []): TelegramSecurityBotUser
    {
        $person = TelegramSecurityBotUser::query()->firstOrNew(['user_id' => $userId]);
        $name = trim(($from['first_name'] ?? '') . ' ' . ($from['last_name'] ?? ''));

        if ($name !== '') {
            $person->name = mb_substr($name, 0, 255);
        }

        if (isset($from['username'])) {
            $person->username = mb_substr((string) $from['username'], 0, 64);
        }

        if ($person->isDirty() || ! $person->exists) {
            $person->save();
        }

        return $person;
    }

    /**
     * A message to the bot from someone who has not accepted the terms:
     * the step they are at.
     *
     * @throws BotApiError
     */
    public function continue(int $chat, int $userId, array $from): void
    {
        $person = $this->person($userId, $from);

        $person->language === null
            ? $this->askLanguage($chat)
            : $this->offer($chat, $person->language);
    }

    /**
     * The bot added to a profile whose owner has not accepted the terms:
     * the first steps, in their chat with the bot (not again within the hour).
     */
    public function begin(TelegramSecurityBotConnection $connection): void
    {
        $person = $this->person($connection->user_id, ['first_name' => $connection->name, 'username' => $connection->username]);

        if ($person->asked_at !== null && $person->asked_at->gt(now()->subMinutes(self::ASK_AGAIN_AFTER))) {
            return;
        }

        $person->forceFill(['asked_at' => now()])->save();

        try {
            $person->language === null
                ? $this->askLanguage($connection->ownerChat())
                : $this->offer($connection->ownerChat(), $person->language);
        } catch (BotApiError $e) {
            $connection->forceFill(['welcome_error' => mb_substr($e->reason(), 0, 255)])->save();
            Log::warning('Security bot: the first steps not sent', ['profile' => $connection->id, 'error' => $e->reason()]);
        }
    }

    /** @throws BotApiError */
    public function askLanguage(int $chat): void
    {
        $this->out->text($chat, __('security_bot.choose_language', [], 'ru'), SecurityBotOut::keyboard([[
            SecurityBotOut::button('🇺🇿 O‘zbekcha', 'sb:lng:uz'),
            SecurityBotOut::button('🇷🇺 Русский', 'sb:lng:ru'),
        ]]));
    }

    /**
     * A language pressed: kept; for someone who has not accepted yet the
     * question turns into what the bot does, and the terms follow.
     *
     * @throws BotApiError
     */
    public function pickLanguage(string $queryId, int $chat, int $messageId, int $userId, array $from, string $language): void
    {
        $language = $language === 'uz' ? 'uz' : 'ru';
        $person = $this->person($userId, $from);
        $person->forceFill(['language' => $language])->save();

        /* The language chosen in /settings before is not the one now. */
        TelegramSecurityBotConnection::query()->where('user_id', $userId)->get()->each(function (TelegramSecurityBotConnection $connection): void {
            if (array_key_exists('language', (array) ($connection->settings ?? []))) {
                $settings = (array) $connection->settings;
                unset($settings['language']);
                $connection->forceFill(['settings' => $settings])->save();
            }
        });

        $this->out->answer($queryId);

        if (self::agreed($userId)) {
            $this->out->edit($chat, $messageId, __('security_bot.language_set', [], $language));

            return;
        }

        $this->out->edit($chat, $messageId, __('security_bot.about', [], $language));
        $this->offer($chat, $language, withAbout: false);
    }

    /** What the bot does (unless just said), then the terms with the two buttons. @throws BotApiError */
    public function offer(int $chat, string $locale, bool $withAbout = true): void
    {
        if ($withAbout) {
            $this->out->text($chat, __('security_bot.about', [], $locale));
        }

        $this->out->text($chat, __('security_bot.terms', ['grace' => SecurityBotGrace::DAYS], $locale), SecurityBotOut::keyboard([
            [SecurityBotOut::button(__('security_bot.buttons.agree', [], $locale), 'sb:agree')],
        ]));
    }

    /**
     * «🚀 Приступить к использованию»: kept with the time and the terms'
     * version, the terms left in the chat with the answer under them; then
     * the next step - a coupon's link opened before comes first.
     *
     * @throws BotApiError
     */
    public function agree(string $queryId, int $chat, int $messageId, int $userId, array $from): void
    {
        $person = $this->person($userId, $from);
        $locale = $person->language ?? 'ru';

        if (! self::agreed($userId)) {
            $person->forceFill(['agreed_at' => now(), 'agreed_version' => self::TERMS_VERSION, 'declined_at' => null])->save();
            Log::info('Security bot terms accepted', ['user_id' => $userId, 'version' => self::TERMS_VERSION]);
        }

        $this->out->answer($queryId);
        $this->out->edit($chat, $messageId, __('security_bot.terms', ['grace' => SecurityBotGrace::DAYS], $locale) . "\n\n" . __('security_bot.agreed', [
            'time' => now()->timezone(config('app.timezone'))->format('d.m.Y H:i'),
        ], $locale));

        /* The coupon's link opened before the terms: its code now. */
        $code = Cache::pull(self::couponKey($userId));

        if (is_string($code) && $code !== '' && app(SecurityBotCommands::class)->coupon($chat, $userId, $code, $locale)) {
            return;
        }

        $this->next($chat, $userId, $locale);
    }

    /** A coupon's code opened before the terms were accepted, for a day. */
    public static function couponKey(int $userId): string
    {
        return 'security_bot:coupon_code:' . $userId;
    }

    /** «Не согласен»: nothing kept, the way back said. @throws BotApiError */
    public function decline(string $queryId, int $chat, int $messageId, int $userId, array $from): void
    {
        $person = $this->person($userId, $from);
        $locale = $person->language ?? 'ru';

        if (! self::agreed($userId)) {
            $person->forceFill(['declined_at' => now()])->save();
            Log::info('Security bot terms declined', ['user_id' => $userId]);
        }

        $this->out->answer($queryId);
        $this->out->edit($chat, $messageId, __('security_bot.terms', ['grace' => SecurityBotGrace::DAYS], $locale) . "\n\n" . __('security_bot.declined', [], $locale));
    }

    /**
     * After the terms: added already - the greeting, the price, or the
     * request to the admin; not yet - the price for whoever pays, then how
     * to add the bot (pitch()).
     *
     * @throws BotApiError
     */
    public function next(int $chat, int $userId, string $locale): void
    {
        $connection = TelegramSecurityBotConnection::query()
            ->where('user_id', $userId)
            ->where('is_enabled', true)
            ->latest('id')
            ->first();

        if ($connection === null) {
            $this->pitch($chat, $userId, $locale);

            return;
        }

        $access = $this->access->settle($connection);

        match (true) {
            SecurityBotAccess::granted($access) => $this->notifier->welcome($connection),
            $access === SecurityBotAccess::PENDING => $this->notifier->requestAccess($connection),
            $access === SecurityBotAccess::EXPIRED => app(SecurityBotPayments::class)->offer($connection, 'ended'),
            default => $this->out->text($chat, __('security_bot.denied', [], $locale)),
        };
    }

    /**
     * Someone who accepted the terms and has not added the bot yet (the
     * owner, 12-21: "когда нажимают, бот должен предложить цену сразу"):
     * on the payment and not paid - the price and the buttons (a coupon's
     * too); free, paid or the payment off - how to add the bot; shut out -
     * said so.
     *
     * @throws BotApiError
     */
    public function pitch(int $chat, int $userId, string $locale): void
    {
        $payments = app(SecurityBotPayments::class);

        if (SecurityBotAccess::status($userId) === SecurityBotAccess::STATUS_DENIED) {
            $this->out->text($chat, __('security_bot.denied', [], $locale));

            return;
        }

        $subscription = app(BotPayments::class)->subscription(BotPaymentSettings::SECURITY, $userId);

        if (! $payments->ready() || $payments->free($userId) || $subscription?->active() === true) {
            $this->howTo($chat, $locale);

            return;
        }

        $payments->offerTo($userId, $chat, $locale, $subscription !== null ? 'ended' : 'start');
    }

    /**
     * How to add the bot: a link to the profile settings in the words and
     * a button to them. A Telegram that will not take the tg:// link gets
     * the words alone.
     *
     * @throws BotApiError
     */
    public function howTo(int $chat, string $locale): void
    {
        $username = $this->settings->current()['bot']['username'] ?? '';
        $words = __('security_bot.start_off', ['bot' => $username !== '' ? '@' . $username : ''], $locale);

        try {
            $this->out->text($chat, $words, SecurityBotOut::keyboard([[
                SecurityBotOut::link(__('security_bot.open_settings', [], $locale), SecurityBotNotifier::SETTINGS_LINK),
            ]]));
        } catch (BotApiError $e) {
            if ($e->transient || $e->getCode() !== 400) {
                throw $e;
            }

            /* Plain words: neither the button nor the link in them can break it. */
            $this->out->text($chat, (string) preg_replace('~<a href="tg://[^"]*">(.*?)</a>~u', '$1', $words));
        }
    }
}
