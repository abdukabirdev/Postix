<?php

declare(strict_types=1);

namespace App\Application\Zanjeergram;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;

/**
 * The updates of the ZanjeerGram desktop client (the owner, 12-22: "давай
 * попробуем сделать обновления оттуда"): the packages uploaded on the panel
 * and the feed the client reads.
 *
 * The client asks https://postixai.uz/zanjeergram/updates/v2/current6 for
 * {"win64": {"stable": {"released": 7005002, "link": "/v2/td-update-win-x64-{version}", "required": 0}}}
 * and, when `released` is above its own version, downloads the link (under
 * the same prefix) and checks its signature itself (our Ed25519 key, built
 * into the client) - a package not signed by us is never installed.
 * `required` is a version too: a client below it is asked to restart into
 * the update (Zanjeer::StartRequiredUpdates); 0 is "never".
 *
 * A package is made on the build machine by Packer.exe (-channel stable,
 * signed with our key) and named td-update-win-x64-{version}. Here only its
 * head is read: the "TDUP" magic, the format, and the channel, system,
 * processor and version it was signed for. The version comes from the head,
 * not from the file's name.
 */
final class ZanjeergramUpdates
{
    /** The client's Platform::AutoUpdateKey() on 64-bit Windows. */
    public const PLATFORM = 'win64';

    /** The name Packer gives a stable Windows x64 package, before its version. */
    public const PREFIX = 'td-update-win-x64-';

    /** The head of a package: "TDUP", format u32, channel u8, os u8, arch u8, version u64 (low u32 counter, high u32 base); little endian. */
    private const HEAD_SIZE = 19;

    private const MAGIC = 'TDUP';

    private const FORMAT = 2;

    private const CHANNEL_STABLE = 0;

    private const OS_WINDOWS = 0;

    private const ARCH_X64 = 1;

    /** Packer's own bounds for -version. */
    private const MIN_VERSION = 1017;

    private const MAX_VERSION = 999999999;

    private const FEED = 'feed.json';

    public function directory(): string
    {
        return rtrim((string) config('zanjeergram.updates_path'), '/\\');
    }

    /**
     * What is published, or null before the first package.
     *
     * @return array{released: int, required: int, published_at: string|null, published_by: string|null}|null
     */
    public function current(): ?array
    {
        $path = $this->directory() . DIRECTORY_SEPARATOR . self::FEED;

        if (! is_file($path)) {
            return null;
        }

        $data = json_decode((string) file_get_contents($path), true);

        if (! is_array($data) || ! isset($data['released']) || (int) $data['released'] <= 0) {
            return null;
        }

        return [
            'released' => (int) $data['released'],
            'required' => (int) ($data['required'] ?? 0),
            'published_at' => $data['published_at'] ?? null,
            'published_by' => $data['published_by'] ?? null,
        ];
    }

    /**
     * The JSON of v2/current6; empty until something is published (the
     * client then finds no win64 entry and stays as it is).
     */
    public function feed(): array
    {
        $current = $this->current();

        if ($current === null || ! is_file($this->path($current['released']))) {
            return [];
        }

        return [
            self::PLATFORM => [
                'stable' => [
                    'released' => $current['released'],
                    'link' => '/v2/' . self::PREFIX . '{version}',
                    'required' => $current['required'],
                ],
            ],
        ];
    }

    /**
     * Every uploaded package, the newest version first.
     *
     * @return list<array{version: int, name: string, size: int, uploaded_at: Carbon}>
     */
    public function packages(): array
    {
        $list = [];

        foreach (glob($this->directory() . DIRECTORY_SEPARATOR . self::PREFIX . '*') ?: [] as $path) {
            $version = self::versionOf(basename($path));

            if ($version === null) {
                continue;
            }

            $list[] = [
                'version' => $version,
                'name' => basename($path),
                'size' => (int) filesize($path),
                'uploaded_at' => Carbon::createFromTimestamp((int) filemtime($path), config('app.timezone')),
            ];
        }

        usort($list, static fn (array $a, array $b): int => $b['version'] <=> $a['version']);

        return $list;
    }

    public function path(int $version): string
    {
        return $this->directory() . DIRECTORY_SEPARATOR . self::PREFIX . $version;
    }

    public function has(int $version): bool
    {
        return is_file($this->path($version));
    }

    /**
     * Keep an uploaded package under the version its head names.
     *
     * @throws ZanjeergramUpdateException with a translation key
     */
    public function store(UploadedFile $file): int
    {
        $version = $this->readVersion((string) $file->getRealPath());

        $this->ensureDirectory();

        if (! @copy((string) $file->getRealPath(), $this->path($version) . '.part')
            || ! @rename($this->path($version) . '.part', $this->path($version))) {
            @unlink($this->path($version) . '.part');

            throw new ZanjeergramUpdateException('driver_check.zanjeergram.updates.errors.write');
        }

        return $version;
    }

    /**
     * Give the clients this version. `required` makes every client below it
     * restart into it; without it, an earlier "required" stays in force (it
     * can't point above what is published, so a step back lowers it).
     */
    public function publish(int $version, bool $required, ?string $by): void
    {
        if (! $this->has($version)) {
            throw new ZanjeergramUpdateException('driver_check.zanjeergram.updates.errors.missing');
        }

        $previous = $this->current()['required'] ?? 0;

        $this->writeFeed([
            'released' => $version,
            'required' => $required ? $version : min($previous, $version),
            'published_at' => Carbon::now()->toIso8601String(),
            'published_by' => $by,
        ]);
    }

    /** Required for every client below the published version, or for none. */
    public function setRequired(bool $required): void
    {
        $current = $this->current();

        if ($current === null) {
            throw new ZanjeergramUpdateException('driver_check.zanjeergram.updates.errors.nothing');
        }

        $current['required'] = $required ? $current['released'] : 0;

        $this->writeFeed($current);
    }

    /** A package that is not the published one. */
    public function delete(int $version): void
    {
        if (($this->current()['released'] ?? null) === $version) {
            throw new ZanjeergramUpdateException('driver_check.zanjeergram.updates.errors.delete_current');
        }

        if (is_file($this->path($version))) {
            @unlink($this->path($version));
        }
    }

    /** 7005001 -> "7.5.1", 7006000 -> "7.6" - the way the client writes its AppVersionStr. */
    public static function versionName(int $version): string
    {
        $major = intdiv($version, 1000000);
        $minor = intdiv($version % 1000000, 1000);
        $patch = $version % 1000;

        return $patch > 0 ? "{$major}.{$minor}.{$patch}" : "{$major}.{$minor}";
    }

    public static function versionOf(string $name): ?int
    {
        if (! preg_match('/^' . preg_quote(self::PREFIX, '/') . '(\d{4,9})$/', $name, $match)) {
            return null;
        }

        return (int) $match[1];
    }

    /**
     * @throws ZanjeergramUpdateException
     */
    private function readVersion(string $path): int
    {
        $handle = @fopen($path, 'rb');
        $head = $handle ? (string) fread($handle, self::HEAD_SIZE) : '';

        if ($handle) {
            fclose($handle);
        }

        if (strlen($head) < self::HEAD_SIZE || substr($head, 0, 4) !== self::MAGIC) {
            throw new ZanjeergramUpdateException('driver_check.zanjeergram.updates.errors.not_package');
        }

        $format = unpack('V', substr($head, 4, 4))[1];
        [$channel, $os, $arch] = array_values(unpack('C3', substr($head, 8, 3)));
        $base = unpack('V', substr($head, 15, 4))[1];

        if ($format !== self::FORMAT) {
            throw new ZanjeergramUpdateException('driver_check.zanjeergram.updates.errors.not_package');
        }

        if ($os !== self::OS_WINDOWS || $arch !== self::ARCH_X64) {
            throw new ZanjeergramUpdateException('driver_check.zanjeergram.updates.errors.platform');
        }

        if ($channel !== self::CHANNEL_STABLE) {
            throw new ZanjeergramUpdateException('driver_check.zanjeergram.updates.errors.channel');
        }

        if ($base < self::MIN_VERSION || $base > self::MAX_VERSION) {
            throw new ZanjeergramUpdateException('driver_check.zanjeergram.updates.errors.version');
        }

        return $base;
    }

    private function ensureDirectory(): void
    {
        if (! is_dir($this->directory()) && ! @mkdir($this->directory(), 0775, true) && ! is_dir($this->directory())) {
            throw new ZanjeergramUpdateException('driver_check.zanjeergram.updates.errors.write');
        }
    }

    private function writeFeed(array $data): void
    {
        $this->ensureDirectory();

        $path = $this->directory() . DIRECTORY_SEPARATOR . self::FEED;
        $json = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        if (@file_put_contents($path . '.part', $json) === false || ! @rename($path . '.part', $path)) {
            throw new ZanjeergramUpdateException('driver_check.zanjeergram.updates.errors.write');
        }
    }
}
