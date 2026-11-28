<?php

namespace App\Jobs\Telegram;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

/**
 * "Узнать ники" on the sessions page: every authorized account the base
 * has no @username for asks Telegram for its own profile. Busy ones are
 * left alone by the command itself. Detached like CheckTelegramAccountJob:
 * MadelineProto only runs on the CLI.
 */
class LearnTelegramUsernamesJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public function handle(): void
    {
        Log::info('LearnTelegramUsernamesJob started');

        exec(sprintf(
            'nohup %s %s telegram:account-check --all --no-username > /dev/null 2>&1 &',
            escapeshellarg(config('runtime.php_binary')),
            escapeshellarg(base_path('artisan')),
        ));
    }
}
