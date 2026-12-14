<?php

declare(strict_types=1);

namespace App\Application\Telegram\SecurityBot;

use App\Application\Telegram\Services\JoinBotSettings;
use App\Application\Telegram\Services\SenderBotSettings;
use App\Application\Telegram\Support\BotApi;
use App\Models\Telegram\TelegramSetting;

/**
 * The profile bot (Zanjeer Security): its token and switch, and what the
 * webhook last saw.
 *
 * The panel writes KEY, the webhook writes STATE_KEY - neither overwrites
 * the other's.
 */
final class SecurityBotSettings
{
    public const KEY = 'security_bot';

    public const STATE_KEY = 'security_bot.state';

    /** The last chain check that came back through izicrm: see SecurityBotService::ping(). */
    public const PING_KEY = 'security_bot.ping';

    /** What the owner is told: see options(). */
    public const OPTIONS_KEY = 'security_bot.options';

    /**
     * deleted: a deleted message of the other side comes to the owner with
     * what it said (the owner, 12-14); own: the owner's own deleted
     * messages too.
     */
    public const DEFAULT_OPTIONS = ['deleted' => true, 'own' => false];

    /**
     * @return array{token: string|null, enabled: bool, bot: array{id: int, username: string, name: string, business: bool}|null}
     */
    public function current(): array
    {
        $saved = TelegramSetting::get(self::KEY);
        $saved = is_array($saved) ? $saved : [];

        $token = is_string($saved['token'] ?? null) && $saved['token'] !== '' ? $saved['token'] : null;

        return [
            'token' => $token,
            'enabled' => $token !== null && filter_var($saved['enabled'] ?? true, FILTER_VALIDATE_BOOLEAN),
            'bot' => $token !== null && is_array($saved['bot'] ?? null) ? $saved['bot'] : null,
        ];
    }

    public function token(): ?string
    {
        return $this->current()['token'];
    }

    public function enabled(): bool
    {
        return $this->current()['enabled'];
    }

    /** The Bot API of the bot in now, or null without a token. */
    public function api(): ?BotApi
    {
        $token = $this->token();

        return $token !== null ? new BotApi($token) : null;
    }

    /**
     * @param array{id: int, username: string, name: string, business: bool} $bot
     */
    public function saveToken(string $token, array $bot): void
    {
        TelegramSetting::set(self::KEY, ['token' => $token, 'enabled' => true, 'bot' => $bot]);
        TelegramSetting::set(self::STATE_KEY, null);
    }

    /** The bot as getMe last said (the business mode may be turned on in @BotFather later). */
    public function saveBot(array $bot): void
    {
        $values = $this->current();

        if ($values['token'] !== null) {
            TelegramSetting::set(self::KEY, [...$values, 'bot' => $bot]);
        }
    }

    public function setEnabled(bool $enabled): void
    {
        $values = $this->current();

        TelegramSetting::set(self::KEY, [...$values, 'enabled' => $values['token'] !== null && $enabled]);
    }

    public function forget(): void
    {
        TelegramSetting::query()->whereIn('key', [self::KEY, self::STATE_KEY])->delete();
    }

    /**
     * @return array{deleted: bool, own: bool}
     */
    public function options(): array
    {
        $saved = TelegramSetting::get(self::OPTIONS_KEY);
        $saved = is_array($saved) ? $saved : [];

        return [
            'deleted' => filter_var($saved['deleted'] ?? self::DEFAULT_OPTIONS['deleted'], FILTER_VALIDATE_BOOLEAN),
            'own' => filter_var($saved['own'] ?? self::DEFAULT_OPTIONS['own'], FILTER_VALIDATE_BOOLEAN),
        ];
    }

    public function saveOptions(bool $deleted, bool $own): void
    {
        TelegramSetting::set(self::OPTIONS_KEY, ['deleted' => $deleted, 'own' => $own]);
    }

    /**
     * update_at / update_type: the last update the webhook took; error /
     * error_at: the last update it could not keep.
     *
     * @return array{update_at: string|null, update_type: string|null, error: string|null, error_at: string|null}
     */
    public function state(): array
    {
        $state = TelegramSetting::get(self::STATE_KEY);
        $state = is_array($state) ? $state : [];

        return [
            'update_at' => $state['update_at'] ?? null,
            'update_type' => $state['update_type'] ?? null,
            'error' => $state['error'] ?? null,
            'error_at' => $state['error_at'] ?? null,
        ];
    }

    public function setState(array $changes): void
    {
        TelegramSetting::set(self::STATE_KEY, array_filter(
            array_replace($this->state(), $changes),
            static fn ($value) => $value !== null,
        ));
    }

    public function notePing(string $id): void
    {
        TelegramSetting::set(self::PING_KEY, ['id' => $id, 'at' => now()->toIso8601String()]);
    }

    /** @return array{id: string|null, at: string|null} */
    public function lastPing(): array
    {
        $ping = TelegramSetting::get(self::PING_KEY);
        $ping = is_array($ping) ? $ping : [];

        return ['id' => $ping['id'] ?? null, 'at' => $ping['at'] ?? null];
    }

    /** The tokens of every other bot of this project: one bot, one webhook. */
    public static function takenTokens(): array
    {
        return array_values(array_filter([
            (string) config('telegram.bots.mybot.token'),
            (string) config('services.telegram.alerts.bot_token'),
            (string) app(JoinBotSettings::class)->token(),
            (string) app(SenderBotSettings::class)->token(),
        ], static fn (string $token) => $token !== '' && $token !== 'YOUR-BOT-TOKEN'));
    }
}
