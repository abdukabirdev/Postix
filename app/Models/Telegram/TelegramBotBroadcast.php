<?php

declare(strict_types=1);

namespace App\Models\Telegram;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One mailing of a bot to its people (BotBroadcasts; the owner, 12-21).
 *
 * @property int         $id
 * @property string      $bot
 * @property string      $audience     all / paying / waiting / free / chosen
 * @property string|null $text         Telegram HTML
 * @property string|null $media_kind   photo / video / document
 * @property string|null $media_path   on our disk (storage/app/private/...)
 * @property string|null $media_name
 * @property string|null $media_file_id
 * @property list<list<array{text: string, url: string, style: string|null}>>|null $buttons  link buttons by rows (12-21 later)
 * @property string      $status       draft / sending / paused / done / cancelled / deleting / deleted
 * @property int         $total
 * @property int         $sent
 * @property int         $failed
 * @property int         $blocked
 * @property int         $removed
 * @property int|null    $created_by
 * @property \Illuminate\Support\Carbon|null $started_at
 * @property \Illuminate\Support\Carbon|null $finished_at
 * @property string|null $error
 * @property \Illuminate\Support\Carbon|null $created_at
 */
class TelegramBotBroadcast extends Model
{
    public const DRAFT = 'draft';

    public const SENDING = 'sending';

    public const PAUSED = 'paused';

    public const DONE = 'done';

    public const CANCELLED = 'cancelled';

    public const DELETING = 'deleting';

    public const DELETED = 'deleted';

    public const AUDIENCES = ['all', 'paying', 'waiting', 'free', 'chosen'];

    /** A button's colour (Bot API 9.4 `style`): blue, green, red; none - the usual one. */
    public const STYLES = ['primary', 'success', 'danger'];

    /** Telegram: at most 8 buttons in a row; we keep to 10 rows. */
    public const ROW_MAX = 8;

    public const ROWS_MAX = 10;

    protected $fillable = [
        'bot',
        'audience',
        'text',
        'media_kind',
        'media_path',
        'media_name',
        'media_file_id',
        'buttons',
        'status',
        'total',
        'sent',
        'failed',
        'blocked',
        'removed',
        'created_by',
        'started_at',
        'finished_at',
        'error',
    ];

    protected function casts(): array
    {
        return [
            'buttons' => 'array',
            'total' => 'integer',
            'sent' => 'integer',
            'failed' => 'integer',
            'blocked' => 'integer',
            'removed' => 'integer',
            'created_by' => 'integer',
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
        ];
    }

    public function sends(): HasMany
    {
        return $this->hasMany(TelegramBotBroadcastSend::class, 'broadcast_id');
    }
}
