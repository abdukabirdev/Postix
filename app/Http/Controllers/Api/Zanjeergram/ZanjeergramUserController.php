<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Zanjeergram;

use App\Http\Controllers\Controller;
use App\Models\ZanjeergramUser;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

/**
 * The ZanjeerGram desktop client's accounts, no token (the client cannot
 * keep a secret), throttled by address:
 *
 *   POST /api/zanjeergram/users            every logged-in account on each start of the client
 *   GET  /api/zanjeergram/users/{user_id}  {"registered": true|false} and nothing else, for a profile's label
 *
 * The client sends no "Accept: application/json", so a bad request is
 * answered with the 422 here instead of the usual redirect back.
 */
final class ZanjeergramUserController extends Controller
{
    private const FIELDS = ['phone', 'username', 'first_name', 'last_name', 'app_version', 'os'];

    public function store(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'user_id' => ['required', 'integer', 'min:1'],
            'phone' => ['nullable', 'string', 'max:32'],
            'username' => ['nullable', 'string', 'max:64'],
            'first_name' => ['nullable', 'string', 'max:255'],
            'last_name' => ['nullable', 'string', 'max:255'],
            'app_version' => ['nullable', 'string', 'max:32'],
            'os' => ['nullable', 'string', 'max:255'],
        ]);

        if ($validator->fails()) {
            return response()->json(['ok' => false, 'errors' => $validator->errors()], 422);
        }

        $data = $validator->validated();
        $row = ['user_id' => (int) $data['user_id']];
        foreach (self::FIELDS as $field) {
            $row[$field] = $data[$field] ?? null;
        }

        /* first_seen_at (CREATED_AT) goes in only with a new line; last_seen_at (UPDATED_AT) every time. */
        ZanjeergramUser::query()->upsert([$row], ['user_id'], self::FIELDS);

        return response()->json(['ok' => true]);
    }

    public function show(string $userId): JsonResponse
    {
        return response()->json([
            'registered' => ZanjeergramUser::query()->where('user_id', $userId)->exists(),
        ]);
    }
}
