<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Telegram;

use App\Application\Telegram\Queries\ListOperators;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\Telegram\OperatorIndexRequest;
use App\Http\Requests\Api\Telegram\OperatorStoreRequest;
use App\Http\Requests\Api\Telegram\OperatorUpdateRequest;
use App\Http\Resources\Telegram\OperatorResource;
use App\Models\Telegram\OperationUser;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

/**
 * CRUD behind the operators management page.
 *
 * Access is enforced by the `role:driverCheck,superadmin` middleware on the
 * route group (see routes/web.php), matching the rest of the driver-check
 * panel.
 */
final class OperatorController extends Controller
{
    public function index(
        OperatorIndexRequest $request,
        ListOperators $query,
    ): AnonymousResourceCollection {
        $filters = $request->validated();

        return OperatorResource::collection(
            $query->execute($filters),
        )->additional([
            'stats' => $query->stats($filters),
        ]);
    }

    public function store(
        OperatorStoreRequest $request,
    ): JsonResponse {
        $operator = OperationUser::query()->create(
            $this->attributes($request->validated()),
        );

        return (new OperatorResource(
            $this->withCounts($operator),
        ))
            ->response()
            ->setStatusCode(201);
    }

    public function update(
        OperatorUpdateRequest $request,
        OperationUser $operationUser,
    ): OperatorResource {
        $attributes = $this->attributes(
            $request->validated(),
        );

        /*
         * Changing the contact details invalidates the previous delivery
         * failure: keeping it would keep showing a red row for a problem that
         * has just been fixed.
         */
        if (
            $attributes['telegram_username'] !== $operationUser->telegram_username
            || $attributes['telegram_id'] !== $operationUser->telegram_id
        ) {
            $attributes['dm_last_error'] = null;
        }

        $operationUser->update($attributes);

        return new OperatorResource(
            $this->withCounts($operationUser),
        );
    }

    /**
     * People accumulate history, and the driver, check and penalty foreign
     * keys are nullOnDelete - deleting one would silently detach everything
     * they ever produced. So only a row nothing points at can go; a used one
     * is muted with dm_enabled instead.
     */
    public function destroy(
        OperationUser $operationUser,
    ): JsonResponse {
        $this->withCounts($operationUser);

        if (
            $operationUser->drivers_count > 0
            || $operationUser->checks_count > 0
            || $operationUser->penalties_count > 0
        ) {
            return response()->json(
                [
                    'message' => __('telegram.operators.errors.has_history'),
                ],
                422,
            );
        }

        $operationUser->delete();

        return response()->json(
            [
                'message' => __('telegram.operators.deleted'),
            ],
        );
    }

    /**
     * The same counters the list shows, so a saved row comes back looking
     * like the one it replaces.
     */
    private function withCounts(OperationUser $operationUser): OperationUser
    {
        return $operationUser
            ->loadCount([
                'drivers',
                'checks',
                'clientChecks as penalties_count',
            ])
            ->loadMax('clientChecks as last_penalty_at', 'created_at');
    }

    /**
     * @param  array<string, mixed> $validated
     * @return array<string, mixed>
     */
    private function attributes(array $validated): array
    {
        return [
            'name' => $validated['name'],

            'name_normalized' => $validated['name_normalized'],

            'telegram_username' => $validated['telegram_username'] ?? null,

            'telegram_id' => $validated['telegram_id'] ?? null,

            'dm_enabled' => (bool) ($validated['dm_enabled'] ?? true),

            /*
             * What goes into the private chat, one by one: only the
             * switches sent are touched.
             */
            ...array_map(
                static fn (mixed $on): bool => (bool) $on,
                array_intersect_key($validated, array_flip(OperationUser::MESSAGE_SWITCHES)),
            ),

            /*
             * Left out when not submitted, so an edit that does not touch it
             * never turns a sales manager back into an operator.
             */
            ...(isset($validated['role']) ? ['role' => $validated['role']] : []),

            /*
             * Same for the message style: an edit that does not send it
             * keeps what the person has.
             */
            ...(array_key_exists('language', $validated) ? ['language' => $validated['language']] : []),
            ...(array_key_exists('respectful', $validated) ? ['respectful' => (bool) $validated['respectful']] : []),
            /* Older is written to on «вы» too: the respectful phrases are theirs. */
            ...(array_key_exists('older', $validated) ? ['older' => (bool) $validated['older']] : []),
            ...(($validated['older'] ?? false) ? ['respectful' => true] : []),
            /* Younger is neither: «ты», no "опа" / "ака" (owner, 2026-11-27, Umida). */
            ...(array_key_exists('younger', $validated) ? ['younger' => (bool) $validated['younger']] : []),
            ...(($validated['younger'] ?? false) ? ['respectful' => false, 'older' => false] : []),
            ...(array_key_exists('address', $validated) ? ['address' => $this->address($validated['address'])] : []),
            ...(array_key_exists('ai_profile', $validated) ? ['ai_profile' => trim((string) $validated['ai_profile']) ?: null] : []),
        ];
    }

    /**
     * Only the languages that have something; nothing at all is null.
     *
     * @return array<string, string>|null
     */
    private function address(mixed $address): ?array
    {
        $clean = [];

        foreach (OperationUser::LANGUAGES as $language) {
            $value = trim((string) ($address[$language] ?? ''));

            if ($value !== '') {
                $clean[$language] = $value;
            }
        }

        return $clean !== [] ? $clean : null;
    }
}
