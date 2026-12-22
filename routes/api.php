<?php

use App\Http\Controllers\Api\Auth\AuthController;
use App\Http\Controllers\Api\Telegram\AccountsReportController;
use App\Http\Controllers\Api\Telegram\AiReportController;
use App\Http\Controllers\Api\Telegram\BotPaymentReportController;
use App\Http\Controllers\Api\Telegram\BotPaymentWebhookController;
use App\Http\Controllers\Api\Telegram\ChatReaderController;
use App\Http\Controllers\Api\Telegram\ContactSyncDevReportController;
use App\Http\Controllers\Api\Telegram\ContractsReportController;
use App\Http\Controllers\Api\Telegram\CrmLoginReportController;
use App\Http\Controllers\Api\Telegram\GroupInviteReportController;
use App\Http\Controllers\Api\Telegram\OutreachController;
use App\Http\Controllers\Api\Telegram\SecurityBotReportController;
use App\Http\Controllers\Api\Telegram\SecurityBotWebhookController;
use App\Http\Controllers\Api\Telegram\SenderBotReportController;
use App\Http\Controllers\Api\Telegram\SenderBotWebhookController;
use App\Http\Controllers\Api\Telegram\SilentPeopleReportController;
use App\Http\Controllers\Api\Telegram\SpamBotReportController;
use App\Http\Controllers\Api\Telegram\InvitePeopleReportController;
use App\Http\Controllers\Api\Telegram\TelegramAccountController;
use App\Http\Controllers\Api\Telegram\TelegramBotWebhookController;
use App\Http\Controllers\Api\Telegram\TelegramDriverCheckController;
use App\Http\Controllers\Api\Telegram\VoicesReportController;
use App\Http\Controllers\Api\Zanjeergram\ZanjeergramUserController;
use App\Http\Controllers\TestController;
use Illuminate\Support\Facades\Route;

Route::get('/test', [TestController::class, 'test']);

// Auth
Route::post('/login', [AuthController::class, 'login']);

// Driver check bot: button presses (see telegram:bot-webhook)
Route::post('/telegram/webhook', TelegramBotWebhookController::class)
    ->name('telegram.bot.webhook');

// The sender bot's updates, straight from Telegram (izicrm.uz forwarded them until the certificate came back, 12-16).
Route::post('/telegram/sender-bot/webhook', [SenderBotWebhookController::class, 'handle'])
    ->name('telegram.sender-bot.webhook');

// The profile bot's updates (Zanjeer Security), the same way.
Route::post('/telegram/security-bot/webhook', [SecurityBotWebhookController::class, 'handle'])
    ->name('telegram.security-bot.webhook');

// The bots' payment: Click's Prepare/Complete and Payme's Merchant API, called straight by them.
Route::match(['get', 'post'], '/telegram/payments/click', [BotPaymentWebhookController::class, 'click'])
    ->name('telegram.payments.click');
Route::match(['get', 'post'], '/telegram/payments/payme', [BotPaymentWebhookController::class, 'payme'])
    ->name('telegram.payments.payme');

// The group invites' report for the developer: TELEGRAM_REPORT_TOKEN as a bearer token, read only.
Route::get('/telegram/report/group-invites', GroupInviteReportController::class)
    ->middleware('throttle:30,1')
    ->name('telegram.report.group-invites');

// Where every account stands (which process holds it, why the invites pass it by) and the drivers into a group, the same token.
Route::get('/telegram/report/accounts', AccountsReportController::class)
    ->middleware('throttle:30,1')
    ->name('telegram.report.accounts');

// The sender bot: connected, the posting command alive, posts, copies, groups, its log lines - the same token.
Route::get('/telegram/report/sender-bot', SenderBotReportController::class)
    ->middleware('throttle:30,1')
    ->name('telegram.report.sender-bot');

// The profile bot (Zanjeer Security): connected, the webhook, profiles, deletions and their notices, log lines - the same token.
Route::get('/telegram/report/security-bot', SecurityBotReportController::class)
    ->middleware('throttle:30,1')
    ->name('telegram.report.security-bot');

// The bots' payment: the cashiers (no keys), prices, orders, Click's and Payme's transactions, subscriptions - the same token.
Route::get('/telegram/report/payments', BotPaymentReportController::class)
    ->middleware('throttle:30,1')
    ->name('telegram.report.payments');

// The AI (Claude): modes, pause, money, the latest calls - the same token.
Route::get('/telegram/report/ai', AiReportController::class)
    ->middleware('throttle:30,1')
    ->name('telegram.report.ai');

// The contracts group read into the database: how far, how many, what the lawyer's terms did not parse - the same token.
Route::get('/telegram/report/contracts', ContractsReportController::class)
    ->middleware('throttle:30,1')
    ->name('telegram.report.contracts');

// Who never answers the penalties (no word, no reaction), the same token.
Route::get('/telegram/report/silent-people', SilentPeopleReportController::class)
    ->middleware('throttle:30,1')
    ->name('telegram.report.silent-people');

// Voices and videos both ways with the words written on the panel, the same token.
Route::get('/telegram/report/voices', VoicesReportController::class)
    ->middleware('throttle:30,1')
    ->name('telegram.report.voices');

// Who of the base the invite takes (inactive / active / wrote in our groups), the same token.
Route::get('/telegram/report/invite-people', InvitePeopleReportController::class)
    ->middleware('throttle:30,1')
    ->name('telegram.report.invite-people');

// @SpamBot's answers about our accounts (panel, before / after each invite session), the same token.
Route::get('/telegram/report/spambot', SpamBotReportController::class)
    ->middleware('throttle:30,1')
    ->name('telegram.report.spambot');

// A fresh CRM login and what the CRM answered (never the password or the token), the same token.
Route::get('/telegram/report/crm-login', CrmLoginReportController::class)
    ->middleware('throttle:10,1')
    ->name('telegram.report.crm-login');

// The contact sync's report for the developer, the same token.
Route::get('/telegram/report/contact-sync', ContactSyncDevReportController::class)
    ->middleware('throttle:30,1')
    ->name('telegram.report.contact-sync');

// The developer's read-only window into Telegram (chats, messages, people), TELEGRAM_READER_TOKEN: see ChatReaderController.
Route::prefix('telegram/reader')->middleware('throttle:60,1')->group(function () {
    Route::get('/accounts', [ChatReaderController::class, 'accounts'])->name('telegram.reader.accounts');
    Route::get('/people', [ChatReaderController::class, 'people'])->name('telegram.reader.people');
    Route::get('/people/{id}/history', [ChatReaderController::class, 'personHistory'])->whereNumber('id')->name('telegram.reader.person');
    Route::get('/requests/{id}', [ChatReaderController::class, 'show'])->whereNumber('id')->name('telegram.reader.request');
    Route::get('/{op}', [ChatReaderController::class, 'read'])->where('op', 'dialogs|history|search|chat|members|user|folder')->name('telegram.reader.read');
});

// Private messages to group admins from a listener switched on for outreach, TELEGRAM_OUTREACH_TOKEN: see OutreachController.
Route::prefix('telegram/outreach')->middleware('throttle:60,1')->group(function () {
    Route::get('/accounts', [OutreachController::class, 'accounts'])->name('telegram.outreach.accounts');
    Route::post('/accounts/{id}/resume', [OutreachController::class, 'resume'])->whereNumber('id')->name('telegram.outreach.resume');
    Route::post('/accounts/{id}/profile', [OutreachController::class, 'profile'])->whereNumber('id')->name('telegram.outreach.profile');
    Route::post('/messages/move', [OutreachController::class, 'move'])->name('telegram.outreach.move');
    Route::get('/messages', [OutreachController::class, 'index'])->name('telegram.outreach.messages');
    Route::post('/messages', [OutreachController::class, 'store'])->name('telegram.outreach.store');
    Route::delete('/messages/{id}', [OutreachController::class, 'destroy'])->whereNumber('id')->name('telegram.outreach.destroy');
});

// The ZanjeerGram desktop client: its accounts on each start, and "uses ZanjeerGram" for a profile. No token: see ZanjeergramUserController.
Route::post('/zanjeergram/users', [ZanjeergramUserController::class, 'store'])
    ->middleware('throttle:30,1,zanjeergram-users')
    ->name('zanjeergram.users.store');
Route::get('/zanjeergram/users/{userId}', [ZanjeergramUserController::class, 'show'])
    ->whereNumber('userId')
    ->middleware('throttle:120,1,zanjeergram-lookup')
    ->name('zanjeergram.users.show');

Route::middleware('auth:sanctum')->group(function () {

    Route::post('/logout', [AuthController::class, 'logout']);

    Route::prefix('telegram/accounts')->group(function () {
        Route::get('/', [TelegramAccountController::class, 'index']);
        Route::post('/auth', [TelegramAccountController::class, 'auth']);
        Route::post('/verify-code', [TelegramAccountController::class, 'verifyCode']);
        Route::post('/password', [TelegramAccountController::class, 'password']);
        Route::post('/logout', [TelegramAccountController::class, 'logout']);
        Route::get('/{id}', [TelegramAccountController::class, 'show']);
        Route::post('/manage-failures', [TelegramAccountController::class, 'manageFailures']);
    });
    Route::post(
        '/admin/telegram/driver-check/start',
        [TelegramDriverCheckController::class, 'start']
    )->name('admin.telegram.driver-check.start');

});
