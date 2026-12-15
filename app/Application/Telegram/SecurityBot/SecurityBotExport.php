<?php

declare(strict_types=1);

namespace App\Application\Telegram\SecurityBot;

use App\Application\Telegram\Support\BotApiError;
use App\Models\Telegram\TelegramSecurityBotConnection;
use App\Models\Telegram\TelegramSecurityBotUpdate;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * A chat as one HTML file the owner opens on the phone: bubbles like in
 * Telegram, the deleted ones marked (and by whom, as far as it can be
 * told), each edit with what it was before, the photos and voices kept on
 * our disk inside the file. For a mass deletion, the bin (/deleted) and a
 * whole chat ("Переписка").
 */
final class SecurityBotExport
{
    /** All the files put inside one page, bytes (the bot sends up to 50 MB). */
    private const EMBED_TOTAL = 35 * 1024 * 1024;

    /** One file put inside, bytes: a bigger one is only named. */
    private const EMBED_ONE = 6 * 1024 * 1024;

    private const MAX_MESSAGES = 5000;

    /**
     * The whole chat with one person, as kept since the bot was added.
     *
     * @return array{path: string, name: string, count: int}|null
     */
    public function chat(TelegramSecurityBotConnection $connection, int $chatId, string $locale): ?array
    {
        $rows = TelegramSecurityBotUpdate::query()
            ->where('connection_id', $connection->connection_id)
            ->where('chat_id', $chatId)
            ->whereIn('type', [TelegramSecurityBotUpdate::BUSINESS_MESSAGE, TelegramSecurityBotUpdate::BUSINESS_EDITED])
            ->orderBy('id')
            ->limit(self::MAX_MESSAGES * 2)
            ->get();

        if ($rows->isEmpty()) {
            return null;
        }

        $name = (string) ($rows->first(fn ($row) => $row->outgoing === false)?->from_name ?? $rows->last()->chat_name ?? $chatId);

        return $this->file(
            $connection,
            $rows,
            __('security_bot.export.chat_title', ['name' => $name], $locale),
            $locale,
            'chat_' . Str::slug(Str::ascii($name)) . '_' . now()->format('Y-m-d') . '.html',
        );
    }

    /**
     * Messages picked out (a mass deletion, the bin): each with its edits.
     *
     * @param Collection<int, TelegramSecurityBotUpdate> $messages the business_message / edited rows
     *
     * @return array{path: string, name: string, count: int}|null
     */
    public function messages(TelegramSecurityBotConnection $connection, Collection $messages, string $title, string $locale, string $fileName): ?array
    {
        if ($messages->isEmpty()) {
            return null;
        }

        /* Every version of the messages picked, so their edits show too. */
        $rows = TelegramSecurityBotUpdate::query()
            ->where('connection_id', $connection->connection_id)
            ->whereIn('type', [TelegramSecurityBotUpdate::BUSINESS_MESSAGE, TelegramSecurityBotUpdate::BUSINESS_EDITED])
            ->where(function ($query) use ($messages): void {
                foreach ($messages->groupBy('chat_id') as $chatId => $inChat) {
                    $query->orWhere(fn ($q) => $q->where('chat_id', $chatId)->whereIn('message_id', $inChat->pluck('message_id')->unique()->all()));
                }
            })
            ->orderBy('id')
            ->get();

        return $this->file($connection, $rows, $title, $locale, $fileName);
    }

    /**
     * @param Collection<int, TelegramSecurityBotUpdate> $rows
     *
     * @return array{path: string, name: string, count: int}
     */
    private function file(TelegramSecurityBotConnection $connection, Collection $rows, string $title, string $locale, string $fileName): array
    {
        $items = $this->items($rows);
        $budget = self::EMBED_TOTAL;
        $body = '';
        $day = null;

        foreach ($items as $item) {
            $date = $item['time']?->format('d.m.Y');

            if ($date !== $day) {
                $body .= '<div class="day">' . e($date ?? '') . '</div>';
                $day = $date;
            }

            $body .= $this->bubble($connection, $item, $locale, $budget);
        }

        $html = $this->page($title, $locale, count($items), $body);
        /*
         * The system's temporary folder: the webhook (the web server's user)
         * writes here too - the media folder is the scheduler's (root's),
         * and on prod the button failed with "mkdir(): Permission denied".
         */
        $path = sys_get_temp_dir() . '/zanjeer-' . Str::random(20) . '.html';

        if (file_put_contents($path, $html) === false) {
            throw new BotApiError('export: not written', 0);
        }

        return ['path' => $path, 'name' => $fileName, 'count' => count($items)];
    }

    /**
     * The rows as messages: one a message, its versions oldest first.
     *
     * @param Collection<int, TelegramSecurityBotUpdate> $rows
     *
     * @return list<array{last: TelegramSecurityBotUpdate, versions: list<TelegramSecurityBotUpdate>, time: Carbon|null}>
     */
    private function items(Collection $rows): array
    {
        $byMessage = [];

        foreach ($rows as $row) {
            $key = $row->chat_id . ':' . $row->message_id;
            $byMessage[$key][] = $row;
        }

        $items = [];

        foreach ($byMessage as $versions) {
            $first = $versions[0];
            $date = (int) ($first->body()['date'] ?? 0);

            $items[] = [
                'last' => end($versions),
                'versions' => $versions,
                'time' => ($date > 0 ? Carbon::createFromTimestamp($date) : $first->created_at)?->copy()->timezone(config('app.timezone')),
            ];
        }

        usort($items, static fn ($a, $b) => [$a['time']?->getTimestamp(), $a['last']->message_id] <=> [$b['time']?->getTimestamp(), $b['last']->message_id]);

        return array_slice($items, 0, self::MAX_MESSAGES);
    }

    private function bubble(TelegramSecurityBotConnection $connection, array $item, string $locale, int &$budget): string
    {
        /** @var TelegramSecurityBotUpdate $last */
        $last = $item['last'];
        $versions = $item['versions'];
        $deleted = collect($versions)->first(fn ($row) => $row->deleted_at !== null);
        $own = $last->outgoing === true;

        $who = $own ? __('security_bot.export.you', [], $locale) : ($last->from_name ?? $last->chat_name ?? '');
        $meta = [e($item['time']?->format('H:i') ?? '')];

        if (count($versions) > 1) {
            $meta[] = '✏️ ' . e(__('security_bot.edited', [], $locale));
        }

        $html = '<div class="msg ' . ($own ? 'out' : 'in') . ($deleted !== null ? ' deleted' : '') . '">';
        $html .= '<div class="who">' . e($who) . '</div>';
        $html .= $this->content($last, $locale, $budget);

        if (count($versions) > 1) {
            $html .= '<details><summary>' . e(__('security_bot.export.before', [], $locale)) . '</summary>';

            foreach (array_slice($versions, 0, -1) as $old) {
                $html .= '<div class="old">' . $this->words($old, $locale) . '</div>';
            }

            $html .= '</details>';
        }

        if ($deleted !== null) {
            $by = $deleted->deleted_by === TelegramSecurityBotUpdate::DELETED_BY_OWNER ? ' · ' . __('security_bot.export.by_you', [], $locale) : '';
            $html .= '<div class="gone">🗑 ' . e(__('security_bot.export.deleted_at', ['time' => $deleted->deleted_at->copy()->timezone(config('app.timezone'))->format('d.m H:i')], $locale) . $by) . '</div>';
        }

        return $html . '<div class="meta">' . implode(' · ', $meta) . '</div></div>';
    }

    /** The file (inside the page while there is room), then the words. */
    private function content(TelegramSecurityBotUpdate $row, string $locale, int &$budget): string
    {
        $kind = (string) $row->kind;
        $html = '';

        if (! in_array($kind, ['text', 'other', ''], true)) {
            $path = SecurityBotMedia::path($row);
            $size = $path !== null ? (int) @filesize($path) : 0;
            $mime = match ($kind) {
                'photo' => 'image/jpeg',
                'sticker' => 'image/webp',
                'voice' => 'audio/ogg',
                'audio' => 'audio/mpeg',
                'video', 'video_note', 'animation' => 'video/mp4',
                default => null,
            };

            if ($path !== null && $mime !== null && $size > 0 && $size <= self::EMBED_ONE && $size <= $budget) {
                $budget -= $size;
                $data = 'data:' . $mime . ';base64,' . base64_encode((string) file_get_contents($path));

                $html .= match (true) {
                    str_starts_with($mime, 'image/') => '<img src="' . $data . '" alt="">',
                    str_starts_with($mime, 'audio/') => '<audio controls src="' . $data . '"></audio>',
                    default => '<video controls playsinline src="' . $data . '"></video>',
                };
            } else {
                $file = SecurityBotService::file($row->body());
                $label = __('security_bot.kinds.' . $kind, [], $locale);
                $extra = array_filter([
                    $file['name'],
                    $file['size'] !== null ? number_format($file['size'] / 1048576, 1) . ' MB' : null,
                ]);

                $html .= '<div class="file">📎 ' . e($label . ($extra !== [] ? ' · ' . implode(' · ', $extra) : '')) . '</div>';
            }
        }

        return $html . $this->words($row, $locale);
    }

    private function words(TelegramSecurityBotUpdate $row, string $locale): string
    {
        $words = $row->words();
        $body = $row->body();

        if ($words === '' && isset($body['contact'])) {
            $words = trim(($body['contact']['first_name'] ?? '') . ' ' . ($body['contact']['last_name'] ?? '') . ' ' . ($body['contact']['phone_number'] ?? ''));
        }

        if ($words === '' && isset($body['location'])) {
            $words = ($body['location']['latitude'] ?? '') . ', ' . ($body['location']['longitude'] ?? '');
        }

        return $words === '' ? '' : '<div class="text">' . nl2br(e($words)) . '</div>';
    }

    private function page(string $title, string $locale, int $count, string $body): string
    {
        $made = __('security_bot.export.made', ['time' => now()->timezone(config('app.timezone'))->format('d.m.Y H:i'), 'count' => $count], $locale);

        return '<!DOCTYPE html><html lang="' . $locale . '"><head><meta charset="utf-8">'
            . '<meta name="viewport" content="width=device-width, initial-scale=1">'
            . '<title>' . e($title) . '</title><style>'
            . 'body{margin:0;background:#e6ebee;font:15px/1.4 -apple-system,Segoe UI,Roboto,Arial,sans-serif;color:#111}'
            . 'header{position:sticky;top:0;background:#fff;padding:12px 16px;border-bottom:1px solid #d6dde2;z-index:1}'
            . 'h1{font-size:17px;margin:0}header p{margin:2px 0 0;color:#708090;font-size:13px}'
            . 'main{max-width:720px;margin:0 auto;padding:10px 10px 40px;display:flex;flex-direction:column;gap:6px}'
            . '.day{align-self:center;background:rgba(0,0,0,.18);color:#fff;font-size:12px;padding:2px 10px;border-radius:10px;margin:8px 0}'
            . '.msg{max-width:82%;padding:6px 10px 4px;border-radius:14px;background:#fff;box-shadow:0 1px 1px rgba(0,0,0,.08);word-wrap:break-word}'
            . '.msg.in{align-self:flex-start;border-bottom-left-radius:4px}.msg.out{align-self:flex-end;background:#e2f7cb;border-bottom-right-radius:4px}'
            . '.msg.deleted{outline:2px solid #f2b8b5}.who{font-size:12px;font-weight:600;color:#3a7bd5}.out .who{color:#4a8c2a}'
            . '.meta{font-size:11px;color:#8a99a6;text-align:right}.gone{font-size:12px;color:#c0392b;margin-top:2px}'
            . '.file{color:#4a5a66}.old{color:#6b7b88;border-left:3px solid #d0d7dc;padding-left:6px;margin:4px 0;text-decoration:line-through}'
            . 'details summary{font-size:12px;color:#3a7bd5;cursor:pointer}img,video{max-width:100%;border-radius:10px;display:block;margin:2px 0}audio{width:100%}'
            . '</style></head><body><header><h1>' . e($title) . '</h1><p>' . e($made) . '</p></header><main>'
            . $body . '</main></body></html>';
    }
}
