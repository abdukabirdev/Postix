<?php

namespace App\Console\Commands\Telegram;

use App\Application\Telegram\Support\LoginCodeBox;
use App\Application\Telegram\Support\SessionSleep;
use App\Application\Telegram\Support\VendorNoticeShield;
use App\Console\Commands\Telegram\Concerns\OpensTelegramAccountSession;
use App\Models\Telegram\TelegramAccount;
use danog\MadelineProto\API;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Reads the login code Telegram has just sent into one of our accounts, so
 * the owner can log into it from their own app ("Код для входа" on the
 * sessions page). Read only: nothing is sent, nothing is marked read.
 */
class TelegramLoginCodeCommand extends Command
{
    use OpensTelegramAccountSession;

    protected $signature = 'telegram:login-code {accountId : Account to read the code of}';

    protected $description = 'Read the latest Telegram login code sent into an account';

    public function handle(): int
    {
        $account = TelegramAccount::find((int) $this->argument('accountId'));

        if (! $account) {
            $this->error('Account not found');

            return self::FAILURE;
        }

        if (! $account->hasSessionFile()) {
            LoginCodeBox::put($account->id, ['state' => LoginCodeBox::FAILED, 'error' => 'SESSION_NOT_FOUND']);

            return self::FAILURE;
        }

        try {
            $messages = VendorNoticeShield::guard(
                'telegram.login-code',
                function () use ($account): array {
                    $madeline = $this->openSession($account);

                    try {
                        if ($madeline->getAuthorization() !== API::LOGGED_IN) {
                            throw new \RuntimeException('NOT_LOGGED_IN');
                        }

                        return $this->latest($madeline);
                    } finally {
                        SessionSleep::put($madeline, ['account_id' => $account->id]);
                    }
                },
                ['account_id' => $account->id],
            );
        } catch (Throwable $e) {
            $message = mb_substr($e->getMessage(), 0, 300);

            LoginCodeBox::put($account->id, ['state' => LoginCodeBox::FAILED, 'error' => $message]);
            Log::warning('telegram:login-code failed', ['account_id' => $account->id, 'error' => $message]);
            $this->error("#{$account->id}: {$message}");

            return self::FAILURE;
        }

        $fresh = now()->subMinutes(LoginCodeBox::FRESH_MINUTES)->getTimestamp();

        foreach ($messages as $message) {
            $text = (string) ($message['message'] ?? '');
            $code = LoginCodeBox::codeIn($text);

            if ($code === null || (int) ($message['date'] ?? 0) < $fresh) {
                continue;
            }

            LoginCodeBox::put($account->id, [
                'state' => LoginCodeBox::FOUND,
                'code' => $code,
                'sent_at' => date(DATE_ATOM, (int) $message['date']),
                'text' => mb_substr($text, 0, 400),
            ]);
            $this->info("#{$account->id}: code found");

            return self::SUCCESS;
        }

        LoginCodeBox::put($account->id, ['state' => LoginCodeBox::NONE]);
        $this->info("#{$account->id}: no fresh code");

        return self::SUCCESS;
    }

    /**
     * The newest messages of the "Telegram" service chat. A session that
     * has not met the chat yet learns it from the dialogs first.
     *
     * @return list<array<string, mixed>>
     */
    private function latest(API $madeline): array
    {
        $read = fn (): array => array_values(array_filter(
            (array) ($madeline->messages->getHistory(peer: LoginCodeBox::SERVICE_USER, limit: 5)['messages'] ?? []),
            fn ($message) => is_array($message) && ($message['_'] ?? '') === 'message',
        ));

        try {
            return $read();
        } catch (Throwable) {
            $madeline->messages->getDialogs(limit: 30);

            return $read();
        }
    }
}
