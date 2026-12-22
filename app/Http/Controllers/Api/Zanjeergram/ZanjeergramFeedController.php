<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Zanjeergram;

use App\Application\Zanjeergram\ZanjeergramUpdates;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * The ZanjeerGram client's update feed, public and without the web group
 * (no session, no cookie for every check of every client):
 *
 *   GET /zanjeergram/updates/v2/current6                    what is published (ZanjeergramUpdates::feed)
 *   GET /zanjeergram/updates/v2/td-update-win-x64-{version}  the package; Range is honoured, the client resumes
 *
 * The packages are uploaded and published on Driver Check > ZanjeerGram >
 * Updates. A 404 here is a bare one: the error page needs the session.
 */
final class ZanjeergramFeedController extends Controller
{
    public function current(ZanjeergramUpdates $updates): JsonResponse
    {
        return response()->json(
            (object) $updates->feed(),
            200,
            ['Cache-Control' => 'no-store'],
            JSON_UNESCAPED_SLASHES,
        );
    }

    public function package(string $version, ZanjeergramUpdates $updates): BinaryFileResponse|Response
    {
        if (! $updates->has((int) $version)) {
            return response('', 404);
        }

        return response()->file($updates->path((int) $version), [
            'Content-Type' => 'application/octet-stream',
        ]);
    }
}
