<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Telegram;

use App\Application\Telegram\Payments\BotCoupons;
use App\Application\Telegram\Payments\BotPaymentSettings;
use App\Application\Telegram\Payments\BotPeople;
use App\Application\Telegram\SecurityBot\SecurityBotSettings;
use App\Application\Telegram\Services\SenderBotSettings;
use App\Http\Controllers\Controller;
use App\Models\Telegram\TelegramBotCoupon;
use App\Models\Telegram\TelegramBotGrant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;

/**
 * The panel's page «Купоны» of both bots (the owner, 12-21: "дать доступ
 * без своего участия - купоны: сколько действует и на сколько человек"):
 * a code gives so much time of the subscription, to so many people, till
 * a date; typed in the bot under the price («🎟 Ввести купон») or opened
 * by its link. Switched off - nobody takes it any more; who took it stays.
 */
final class BotCouponController extends Controller
{
    public function __construct(private readonly BotCoupons $coupons) {}

    public function index(Request $request): JsonResponse
    {
        $bot = $this->bot($request);
        $username = $this->username($bot);

        $coupons = TelegramBotCoupon::query()->where('bot', $bot)->latest('id')->limit(300)->get();

        return response()->json([
            'bot' => $bot,
            'username' => $username,
            'coupons' => $coupons->map(fn (TelegramBotCoupon $coupon): array => $this->shown($coupon, $username))->values(),
        ]);
    }

    /** Who took the coupon, when, till when it gave. */
    public function show(Request $request, TelegramBotCoupon $coupon): JsonResponse
    {
        abort_unless($coupon->bot === $this->bot($request), 404);

        $grants = $coupon->grants()->latest('id')->get();
        $people = app(BotPeople::class)->list($coupon->bot, $grants->pluck('telegram_user_id')->all())->keyBy('id');

        return response()->json([
            'coupon' => $this->shown($coupon, $this->username($coupon->bot)),
            'uses' => $grants->map(static fn (TelegramBotGrant $grant): array => [
                'user_id' => $grant->telegram_user_id,
                'name' => $people->get($grant->telegram_user_id)['name'] ?? $grant->name,
                'username' => $people->get($grant->telegram_user_id)['username'] ?? $grant->username,
                'state' => $people->get($grant->telegram_user_id)['state'] ?? null,
                'until' => $grant->until?->toIso8601String(),
                'at' => $grant->created_at?->toIso8601String(),
            ])->values(),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $bot = $this->bot($request);
        $data = $request->validate([
            'code' => ['nullable', 'string', 'max:32', 'regex:/^[A-Za-z0-9][A-Za-z0-9_-]{3,31}$/', Rule::unique('telegram_bot_coupons', 'code')],
            'minutes' => ['required', 'integer', 'min:1', 'max:' . (366 * 24 * 60)],
            'max_uses' => ['nullable', 'integer', 'min:1', 'max:1000000'],
            'valid_until' => ['nullable', 'date'],
            'note' => ['nullable', 'string', 'max:255'],
        ]);

        if (isset($data['code'])) {
            $data['code'] = BotCoupons::normalize($data['code']);

            if (TelegramBotCoupon::query()->where('code', $data['code'])->exists()) {
                return response()->json(['message' => __('driver_check.bot_coupons.errors.taken')], 422);
            }
        }

        if (isset($data['valid_until'])) {
            $data['valid_until'] = Carbon::parse($data['valid_until'], config('app.timezone'));
        }

        $coupon = $this->coupons->create($bot, $data, $request->user()?->getAuthIdentifier());

        return response()->json([
            'message' => __('driver_check.bot_coupons.messages.created', ['code' => $coupon->code]),
            'coupon' => $this->shown($coupon, $this->username($bot)),
        ]);
    }

    /** On / off, the note, the date, how many people. */
    public function update(Request $request, TelegramBotCoupon $coupon): JsonResponse
    {
        abort_unless($coupon->bot === $this->bot($request), 404);

        $data = $request->validate([
            'is_active' => ['sometimes', 'boolean'],
            'max_uses' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:1000000'],
            'valid_until' => ['sometimes', 'nullable', 'date'],
            'note' => ['sometimes', 'nullable', 'string', 'max:255'],
        ]);

        if (array_key_exists('valid_until', $data) && $data['valid_until'] !== null) {
            $data['valid_until'] = Carbon::parse($data['valid_until'], config('app.timezone'));
        }

        $coupon->fill($data)->save();

        return response()->json([
            'message' => __('driver_check.bot_coupons.messages.saved'),
            'coupon' => $this->shown($coupon, $this->username($coupon->bot)),
        ]);
    }

    /** @return array<string, mixed> */
    private function shown(TelegramBotCoupon $coupon, ?string $username): array
    {
        return [
            'id' => $coupon->id,
            'code' => $coupon->code,
            'minutes' => $coupon->minutes,
            'max_uses' => $coupon->max_uses,
            'used' => $coupon->used,
            'valid_until' => $coupon->valid_until?->toIso8601String(),
            'is_active' => $coupon->is_active,
            'refusal' => $coupon->refusal(),
            'note' => $coupon->note,
            'link' => BotCoupons::link($username, $coupon),
            'created_at' => $coupon->created_at?->toIso8601String(),
        ];
    }

    private function username(string $bot): ?string
    {
        $username = $bot === BotPaymentSettings::SENDER
            ? (app(SenderBotSettings::class)->current()['bot']['username'] ?? null)
            : (app(SecurityBotSettings::class)->current()['bot']['username'] ?? null);

        return is_string($username) && $username !== '' ? $username : null;
    }

    private function bot(Request $request): string
    {
        $bot = (string) $request->input('bot', $request->query('bot', BotPaymentSettings::SENDER));

        abort_unless(in_array($bot, BotPaymentSettings::BOTS, true), 404);

        return $bot;
    }
}
