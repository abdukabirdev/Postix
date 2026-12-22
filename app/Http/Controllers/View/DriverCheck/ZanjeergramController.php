<?php

declare(strict_types=1);

namespace App\Http\Controllers\View\DriverCheck;

use App\Application\Zanjeergram\ZanjeergramUpdateException;
use App\Application\Zanjeergram\ZanjeergramUpdates;
use App\Http\Controllers\Controller;
use App\Models\ZanjeergramUser;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Validator;

/**
 * Driver Check > ZanjeerGram (the owner, 12-22): who is logged in to the
 * desktop client, and its updates. Access is the route group's
 * `role:driverCheck,superadmin`, as for the rest of the panel.
 *
 *   users    the accounts the client sends on each start (ZanjeergramUserController)
 *   updates  upload a signed package, publish it, make it required (ZanjeergramUpdates)
 */
final class ZanjeergramController extends Controller
{
    private const PER_PAGE = 50;

    /** Packer's packages are around 50-100 MB; the envelope allows 256 MB of payload. */
    private const MAX_PACKAGE_KB = 300 * 1024;

    public function users(Request $request, ZanjeergramUpdates $updates)
    {
        $search = trim((string) $request->query('q', ''));
        $version = trim((string) $request->query('version', ''));

        $users = ZanjeergramUser::query()
            ->when($search !== '', function ($query) use ($search): void {
                $like = '%' . ltrim($search, '@') . '%';

                $query->where(function ($query) use ($like, $search): void {
                    $query->where('first_name', 'like', $like)
                        ->orWhere('last_name', 'like', $like)
                        ->orWhere('username', 'like', $like)
                        ->orWhere('phone', 'like', $like);

                    if (ctype_digit($search)) {
                        $query->orWhere('user_id', (int) $search);
                    }
                });
            })
            ->when($version !== '', fn ($query) => $query->where('app_version', $version))
            ->orderByDesc('last_seen_at')
            ->orderByDesc('id')
            ->paginate(self::PER_PAGE)
            ->withQueryString();

        $current = $updates->current();
        $latest = $current ? ZanjeergramUpdates::versionName($current['released']) : null;
        $now = Carbon::now();

        return view('pages.driver-check.zanjeergram-users', [
            'users' => $users,
            'search' => $search,
            'version' => $version,
            'latest' => $latest,
            'versions' => ZanjeergramUser::query()
                ->whereNotNull('app_version')
                ->groupBy('app_version')
                ->selectRaw('app_version, count(*) as total')
                ->orderByDesc('total')
                ->pluck('total', 'app_version'),
            'stats' => [
                'total' => ZanjeergramUser::query()->count(),
                'day' => ZanjeergramUser::query()->where('last_seen_at', '>=', $now->copy()->subDay())->count(),
                'week' => ZanjeergramUser::query()->where('last_seen_at', '>=', $now->copy()->subWeek())->count(),
                'latest' => $latest === null ? null : ZanjeergramUser::query()->where('app_version', $latest)->count(),
            ],
        ]);
    }

    public function updates(ZanjeergramUpdates $updates)
    {
        return view('pages.driver-check.zanjeergram-updates', [
            'current' => $updates->current(),
            'packages' => $updates->packages(),
            'feedUrl' => route('zanjeergram.feed'),
            'maxMb' => intdiv(self::MAX_PACKAGE_KB, 1024),
        ]);
    }

    /** Upload a package; published at once unless "only upload" was chosen. */
    public function upload(Request $request, ZanjeergramUpdates $updates): RedirectResponse
    {
        $validator = Validator::make($request->all(), [
            'package' => ['required', 'file', 'max:' . self::MAX_PACKAGE_KB],
            'publish' => ['nullable', 'boolean'],
            'required' => ['nullable', 'boolean'],
        ], [
            'package.required' => __('driver_check.zanjeergram.updates.errors.no_file'),
            'package.uploaded' => __('driver_check.zanjeergram.updates.errors.too_big', ['mb' => intdiv(self::MAX_PACKAGE_KB, 1024)]),
            'package.max' => __('driver_check.zanjeergram.updates.errors.too_big', ['mb' => intdiv(self::MAX_PACKAGE_KB, 1024)]),
        ]);

        if ($validator->fails()) {
            return back()->with('error', $validator->errors()->first());
        }

        try {
            $version = $updates->store($request->file('package'));

            if ($request->boolean('publish')) {
                $updates->publish($version, $request->boolean('required'), $request->user()?->name);
            }
        } catch (ZanjeergramUpdateException $e) {
            return back()->with('error', __($e->getMessage()));
        }

        $name = ZanjeergramUpdates::versionName($version);

        return redirect()
            ->route('driver-check.zanjeergram.updates')
            ->with('success', $request->boolean('publish')
                ? __('driver_check.zanjeergram.updates.done.published', ['version' => $name])
                : __('driver_check.zanjeergram.updates.done.uploaded', ['version' => $name]));
    }

    /** Publish an uploaded package: a newer one, or a step back. */
    public function publish(Request $request, string $version, ZanjeergramUpdates $updates): RedirectResponse
    {
        try {
            $updates->publish((int) $version, $request->boolean('required'), $request->user()?->name);
        } catch (ZanjeergramUpdateException $e) {
            return back()->with('error', __($e->getMessage()));
        }

        return redirect()
            ->route('driver-check.zanjeergram.updates')
            ->with('success', __('driver_check.zanjeergram.updates.done.published', ['version' => ZanjeergramUpdates::versionName((int) $version)]));
    }

    public function required(Request $request, ZanjeergramUpdates $updates): RedirectResponse
    {
        try {
            $updates->setRequired($request->boolean('required'));
        } catch (ZanjeergramUpdateException $e) {
            return back()->with('error', __($e->getMessage()));
        }

        return redirect()
            ->route('driver-check.zanjeergram.updates')
            ->with('success', __($request->boolean('required')
                ? 'driver_check.zanjeergram.updates.done.required_on'
                : 'driver_check.zanjeergram.updates.done.required_off'));
    }

    public function destroy(string $version, ZanjeergramUpdates $updates): RedirectResponse
    {
        try {
            $updates->delete((int) $version);
        } catch (ZanjeergramUpdateException $e) {
            return back()->with('error', __($e->getMessage()));
        }

        return redirect()
            ->route('driver-check.zanjeergram.updates')
            ->with('success', __('driver_check.zanjeergram.updates.done.deleted', ['version' => ZanjeergramUpdates::versionName((int) $version)]));
    }
}
