<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Telegram;

use App\Application\Telegram\Exceptions\TelegramAccountStateException;
use App\Application\Telegram\Queries\ListTelegramSessions;
use App\Application\Telegram\Services\ListenerAccounts;
use App\Application\Telegram\Services\ListenerSpamCheck;
use App\Console\Commands\Telegram\TelegramSpamBotCheckCommand;
use App\Jobs\Telegram\StartSpamBotCheckJob;
use App\Models\Telegram\TelegramListener;
use App\Telegram\TelegramProcessLock;
use App\Application\Telegram\Services\TelegramAccountSessionManager;
use App\Application\Telegram\Support\LoginCodeBox;
use App\Enums\Telegram\TelegramAccountProcess as TelegramAccountProcessEnum;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\Telegram\TelegramSessionIndexRequest;
use App\Http\Resources\Telegram\TelegramSessionResource;
use App\Jobs\Telegram\LearnTelegramUsernamesJob;
use App\Models\Telegram\TelegramAccount;
use App\Models\Telegram\TelegramAccountProcess;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

/**
 * Behind the Telegram sessions page: every MadelineProto account the
 * driver check (and the resolver pool) runs on.
 *
 * Nothing here opens a session - MadelineProto only works on the CLI.
 * Each action moves the account into an in-flight status and queues the
 * artisan command that does the work; the page polls show() until the
 * command has written its result.
 *
 * Access is enforced by the `role:driverCheck,superadmin` middleware on the
 * route group (see routes/web.php), matching the rest of the driver-check
 * panel.
 */
final class TelegramSessionController extends Controller
{
    public function __construct(
        private readonly TelegramAccountSessionManager $sessions,
    ) {}

    public function index(
        TelegramSessionIndexRequest $request,
        ListTelegramSessions $query,
    ): AnonymousResourceCollection {
        $filters = $request->validated();

        $page = $query->execute($filters);

        self::pageExtras($page->getCollection()->pluck('id')->map(fn ($id): int => (int) $id)->all());

        return TelegramSessionResource::collection($page)->additional([
            'stats' => $query->stats($filters),
            'spam_checking' => TelegramProcessLock::isHeld(TelegramSpamBotCheckCommand::LOCK_NAME),
        ]);
    }

    public function show(TelegramAccount $account): TelegramSessionResource
    {
        self::pageExtras([$account->id]);

        return new TelegramSessionResource(
            $account->load(['processes', 'latestSpamCheck']),
        );
    }

    /**
     * Who holds each account (a listener), and how many people it added
     * into groups lately: read once for the accounts on screen.
     *
     * @param list<int> $ids
     */
    private static function pageExtras(array $ids): void
    {
        TelegramSessionResource::$listeners = TelegramListener::query()
            ->where('is_enabled', true)
            ->whereIn('telegram_account_id', $ids)
            ->pluck('name', 'telegram_account_id')
            ->all();

        TelegramSessionResource::$added = ListTelegramSessions::addedIntoGroups($ids);
    }

    /**
     * "Проверить спам": the account asks @SpamBot whether Telegram limits it.
     * The answer lands on the row in a minute or two.
     */
    public function spamCheck(TelegramAccount $account): JsonResponse
    {
        if ($account->id === (int) config('services.telegram.driver_check_account_id')) {
            return response()->json(['message' => __('telegram.sessions.messages.spam_check_primary')], 409);
        }

        /* Its listener asks: nobody else may open the session. */
        if (in_array($account->id, ListenerAccounts::rowIds(), true)) {
            app(ListenerSpamCheck::class)->ask($account->id);

            return response()->json(['message' => __('telegram.sessions.messages.spam_check_started')]);
        }

        return $this->askSpamBot(new StartSpamBotCheckJob($account->id), 'spam_check_started');
    }

    /**
     * "Проверить спам у всех": every authorized account, one after another.
     */
    public function spamCheckAll(): JsonResponse
    {
        foreach (ListenerAccounts::rowIds() as $id) {
            app(ListenerSpamCheck::class)->ask($id);
        }

        return $this->askSpamBot(new StartSpamBotCheckJob(), 'spam_check_all_started');
    }

    private function askSpamBot(StartSpamBotCheckJob $job, string $message): JsonResponse
    {
        if (TelegramProcessLock::isHeld(TelegramSpamBotCheckCommand::LOCK_NAME)) {
            return response()->json(['message' => __('telegram.sessions.messages.spam_check_running')], 409);
        }

        dispatch($job->onQueue('telegram'));

        return response()->json(['message' => __("telegram.sessions.messages.{$message}")]);
    }

    /**
     * Starts a login: Telegram sends the code to the phone.
     */
    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'phone' => ['required', 'string', 'regex:/^\+?[\d\s()-]{7,20}$/'],
        ], [
            'phone.regex' => __('telegram.sessions.validation.phone'),
        ]);

        return $this->attempt(
            fn () => $this->sessions->start($validated['phone']),
            201,
        );
    }

    public function code(Request $request, TelegramAccount $account): JsonResponse
    {
        $validated = $request->validate([
            'code' => ['required', 'string', 'regex:/^[\d\s-]{4,12}$/'],
        ], [
            'code.regex' => __('telegram.sessions.validation.code'),
        ]);

        return $this->attempt(
            fn () => $this->sessions->submitCode($account, $validated['code']),
        );
    }

    public function password(Request $request, TelegramAccount $account): JsonResponse
    {
        $validated = $request->validate([
            'password' => ['required', 'string', 'max:256'],
        ]);

        return $this->attempt(
            fn () => $this->sessions->submitPassword($account, $validated['password']),
        );
    }

    public function check(TelegramAccount $account): JsonResponse
    {
        return $this->attempt(
            fn () => $this->sessions->check($account),
        );
    }

    /**
     * "Код для входа": reads the code Telegram has just sent into the account.
     */
    public function loginCode(TelegramAccount $account): JsonResponse
    {
        try {
            $this->sessions->readLoginCode($account);
        } catch (TelegramAccountStateException $e) {
            return $this->conflict($e);
        }

        return response()->json(LoginCodeBox::get($account->id) ?? ['state' => LoginCodeBox::PENDING]);
    }

    public function showLoginCode(TelegramAccount $account): JsonResponse
    {
        return response()->json(LoginCodeBox::get($account->id) ?? ['state' => null]);
    }

    /**
     * "Узнать ники": the accounts without a @username in the base ask
     * Telegram for their own profile (the same look as "Проверить").
     */
    public function usernames(): JsonResponse
    {
        $accounts = TelegramAccount::query()
            ->where('is_authorized', true)
            ->where(fn ($q) => $q->whereNull('username')->orWhere('username', ''))
            ->count();

        if ($accounts > 0) {
            LearnTelegramUsernamesJob::dispatch()->onQueue('telegram');
        }

        return response()->json([
            'accounts' => $accounts,
            'message' => $accounts > 0
                ? __('telegram.sessions.messages.usernames_started', ['count' => $accounts])
                : __('telegram.sessions.messages.usernames_none'),
        ]);
    }

    public function logout(TelegramAccount $account): JsonResponse
    {
        return $this->attempt(
            fn () => $this->sessions->logout($account),
        );
    }

    public function destroy(TelegramAccount $account): JsonResponse
    {
        try {
            $this->sessions->delete($account);
        } catch (TelegramAccountStateException $e) {
            return $this->conflict($e);
        }

        return response()->json([
            'message' => __('telegram.sessions.messages.deleted'),
        ]);
    }

    /**
     * Switches one process of the account on or off. Switching on also
     * clears the failure streak and a busy flag a crashed worker left.
     */
    public function process(
        Request $request,
        TelegramAccount $account,
        string $process,
    ): TelegramSessionResource {
        $processEnum = TelegramAccountProcessEnum::tryFrom($process);

        abort_if($processEnum === null, 404);

        $validated = $request->validate([
            'is_available' => ['required', 'boolean'],
        ]);

        $state = TelegramAccountProcess::query()->firstOrCreate([
            'telegram_account_id' => $account->id,
            'process' => $processEnum->value,
        ]);

        $validated['is_available']
            ? $state->enable()
            : $state->disable(__('telegram.sessions.processes.disabled_manually'));

        return new TelegramSessionResource(
            $account->load('processes'),
        );
    }

    /**
     * @param Closure(): TelegramAccount $action
     */
    private function attempt(Closure $action, int $status = 200): JsonResponse
    {
        try {
            $account = $action();
        } catch (TelegramAccountStateException $e) {
            return $this->conflict($e);
        }

        return (new TelegramSessionResource(
            $account->load('processes'),
        ))
            ->response()
            ->setStatusCode($status);
    }

    private function conflict(TelegramAccountStateException $e): JsonResponse
    {
        return response()->json([
            'message' => $e->translated(),
            'reason' => $e->reason,
        ], 409);
    }
}
