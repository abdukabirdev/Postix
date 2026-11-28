<?php

namespace App\Jobs\Telegram;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/**
 * "Код для входа": telegram:login-code, detached like CheckTelegramAccountJob
 * (MadelineProto only runs on the CLI).
 */
class ReadTelegramLoginCodeJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public function __construct(public int $accountId) {}

    public function handle(): void
    {
        exec(sprintf(
            'nohup %s %s telegram:login-code %d > /dev/null 2>&1 &',
            escapeshellarg(config('runtime.php_binary')),
            escapeshellarg(base_path('artisan')),
            $this->accountId,
        ));
    }
}
