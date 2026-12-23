<?php

//routes/console.php
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Schedule::command('groups:check-pending')->everyMinute()->runInBackground();
Schedule::command('bans:sync')->everyMinute();

// Group members into the accounts' contacts, once a day. The time and the
// switch live in the panel (Contact sync -> Settings), so the scheduler asks
// every minute whether this one is the minute.
Schedule::command('telegram:sync-contacts --trigger=schedule')
    ->everyMinute()
    ->when(fn () => app(\App\Application\Telegram\Services\ContactSyncSettings::class)->dueNow())
    ->runInBackground()
    /* An hour, not the default day: the command's own lock keeps one run at a time, and a mutex left by a reboot would skip the next day's run. */
    ->withoutOverlapping(60);

// The accounts invite their own contacts into the groups of the panel.
// The time, the batch and the daily cap live there; the scheduler only asks
// whether this minute is the one. Accounts already open in another process
// are left alone.
Schedule::command('telegram:group-invites --trigger=schedule')
    ->everyMinute()
    ->when(fn () => app(\App\Application\Telegram\Services\GroupInviteSettings::class)->dueNow())
    ->runInBackground()
    ->withoutOverlapping();

// Drivers into the group picked in the panel (Group invites -> Drivers into
// a group). Every minute the drivers checked meanwhile go into the queue,
// and a run starts when an account may add now; the command's own lock
// keeps one run at a time, and asks quietly when there is nothing to do.
Schedule::command('telegram:driver-group-add --trigger=schedule')
    ->everyMinute()
    ->when(fn () => app(\App\Application\Telegram\Services\DriverGroupSettings::class)->active())
    ->runInBackground();

// Our bot approves the requests to join our groups and writes who asked
// into the base. Each start asks Telegram for under a minute and ends; the
// token and the switch live in the panel (Group invites -> Join bot).
Schedule::command('telegram:join-requests')
    ->everyMinute()
    ->when(fn () => app(\App\Application\Telegram\Services\JoinBotSettings::class)->enabled())
    ->runInBackground()
    ->withoutOverlapping(5);

// The sender bot: our people write to it, it posts their message into the
// groups the admin set. Each start asks Telegram for under a minute and
// ends; the token and the switch live in the panel (Sender bot -> Settings).
Schedule::command('telegram:sender-bot')
    ->everyMinute()
    ->when(fn () => app(\App\Application\Telegram\Services\SenderBotSettings::class)->enabled())
    ->runInBackground()
    ->withoutOverlapping(5);

// The Join group watchdog: one worker per account marked in the panel, each
// finding the groups of our topic and joining them by itself. Asked every
// minute while it is on, so it is back by itself after a reboot or a crash
// (its lock turns a second copy away). Off until it is switched on in the
// panel (Join group -> Settings).
Schedule::command('telegram:group-join-watchdog')
    ->everyMinute()
    ->when(fn () => app(\App\Application\Telegram\Services\GroupJoinSettings::class)->enabled())
    ->runInBackground();

// The profile bot (Zanjeer Security): a notice of a deleted message that
// Telegram did not take right after the webhook goes again, the gaps growing
// (1, 3, 10, 30, 60, 180 minutes), for a day. Quiet while the bot is off.
Schedule::command('telegram:security-bot-notices')
    ->everyMinute()
    ->when(fn () => app(\App\Application\Telegram\SecurityBot\SecurityBotSettings::class)->enabled())
    ->runInBackground()
    ->withoutOverlapping(5);

// The bots' subscriptions (the sender bot, the profile bot): a paid month
// that ended shuts its person and tells them, with the pay buttons; one
// ending in a few days is reminded of. Quiet while no bot asks for money.
Schedule::command('telegram:bot-payments')
    ->everyFiveMinutes()
    ->when(fn () => collect(\App\Application\Telegram\Payments\BotPaymentSettings::BOTS)
        ->contains(fn (string $bot) => app(\App\Application\Telegram\Payments\BotPaymentSettings::class)->ready($bot)))
    ->runInBackground()
    ->withoutOverlapping(10);

// The lawyer's terms of the contracts group into the CRM's contragent cards
// (Driver Check -> Contracts): what is new or changed. Quiet without the
// CRM's token for it (CONTRAGENTS_API_TOKEN).
Schedule::command('telegram:contracts-crm')
    ->everyMinute()
    ->when(fn () => app(\App\Application\Telegram\Contracts\ContractCrm::class)->configured())
    ->runInBackground()
    ->withoutOverlapping(10);
