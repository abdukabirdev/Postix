<?php

declare(strict_types=1);

namespace App\Models\Telegram;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One message Shohruh sent to a person by hand (OwnerMessageLog): his
 * text, or a voice whose words someone writes down on the panel - or a
 * voice / video the person sent him (direction "in").
 *
 * @property int         $id
 * @property int|null    $operation_user_id
 * @property string|null $listener_key
 * @property int|null    $chat_id
 * @property int|null    $message_id
 * @property int|null    $reply_to_message_id
 * @property string      $kind
 * @property string      $direction
 * @property string      $source
 * @property string|null $text
 * @property int|null    $seconds
 * @property string|null $file
 * @property string|null $link
 * @property string|null $transcript
 * @property Carbon|null $transcribed_at
 * @property Carbon      $sent_at
 */
class TelegramOwnerMessage extends Model
{
    public const KIND_TEXT = 'text';

    public const KIND_VOICE = 'voice';

    public const KIND_VIDEO_NOTE = 'video_note';

    public const KIND_VIDEO = 'video';

    /** The kinds whose words are heard, not read: they wait for a transcript. */
    public const SPOKEN = [self::KIND_VOICE, self::KIND_VIDEO_NOTE, self::KIND_VIDEO];

    /** Shohruh to the person. */
    public const DIRECTION_OUT = 'out';

    /** The person to Shohruh. */
    public const DIRECTION_IN = 'in';

    public const SOURCE_AUTO = 'auto';

    public const SOURCE_MANUAL = 'manual';

    protected $fillable = [
        'operation_user_id',
        'listener_key',
        'chat_id',
        'message_id',
        'reply_to_message_id',
        'kind',
        'direction',
        'source',
        'text',
        'seconds',
        'file',
        'link',
        'transcript',
        'transcribed_at',
        'sent_at',
    ];

    protected function casts(): array
    {
        return [
            'chat_id' => 'integer',
            'message_id' => 'integer',
            'reply_to_message_id' => 'integer',
            'seconds' => 'integer',
            'transcribed_at' => 'datetime',
            'sent_at' => 'datetime',
        ];
    }

    public function person(): BelongsTo
    {
        return $this->belongsTo(OperationUser::class, 'operation_user_id');
    }

    public function spoken(): bool
    {
        return in_array($this->kind, self::SPOKEN, true);
    }
}
