<?php

declare(strict_types=1);

namespace App\Models\Telegram;

use Illuminate\Database\Eloquent\Model;

/**
 * One update of the profile bot as it came by the webhook: the whole
 * payload, and what the panel lists it by (type, profile, chat, who wrote,
 * the text).
 *
 * @property int         $id
 * @property int         $update_id
 * @property string      $type
 * @property string|null $connection_id
 * @property int|null    $chat_id
 * @property string|null $chat_name
 * @property int|null    $from_id
 * @property string|null $from_name
 * @property bool|null   $outgoing
 * @property int|null    $message_id
 * @property string|null $kind
 * @property string|null $text
 * @property array       $payload
 * @property \Illuminate\Support\Carbon|null $deleted_at
 * @property string|null $notice
 * @property \Illuminate\Support\Carbon|null $notified_at
 * @property string|null $notify_error
 * @property int         $notify_tries
 * @property \Illuminate\Support\Carbon|null $notify_tried_at
 * @property string|null $deleted_by     owner / other / mixed (see DELETED_BY_*)
 * @property int|null    $burst_id
 * @property string|null $file_uid       the file's file_unique_id
 * @property string|null $media_path     the file on our disk (30 days), relative to SecurityBotMedia::root()
 * @property int|null    $media_size
 * @property \Illuminate\Support\Carbon|null $media_saved_at
 * @property string|null $media_error
 * @property int         $media_tries
 * @property \Illuminate\Support\Carbon|null $media_tried_at
 * @property string|null $warned         the warning given on this message
 * @property \Illuminate\Support\Carbon|null $reminded_at
 */
class TelegramSecurityBotUpdate extends Model
{
    public const UPDATED_AT = null;

    public const BUSINESS_MESSAGE = 'business_message';

    public const BUSINESS_EDITED = 'edited_business_message';

    public const BUSINESS_DELETED = 'deleted_business_messages';

    public const BUSINESS_CONNECTION = 'business_connection';

    /** What became of a deletion's notice to the owner. */
    public const NOTICE_SENT = 'sent';

    public const NOTICE_OFF = 'off';

    public const NOTICE_OWN = 'own';

    public const NOTICE_FAILED = 'failed';

    /** Not told: the owner paused the bot, or silenced this chat. */
    public const NOTICE_PAUSED = 'paused';

    public const NOTICE_MUTED = 'muted';

    /** Gathered into a mass deletion's file (SecurityBotBursts). */
    public const NOTICE_BURST = 'burst';

    /**
     * The subscription had ended: kept quietly for 7 days, told only after
     * the payment, all at once (SecurityBotGrace; the owner, 12-21).
     */
    public const NOTICE_HELD = 'held';

    /** A held one, told after the payment in the one summary. */
    public const NOTICE_LATER = 'later';

    /**
     * Who took the messages away. Telegram does not say: the owner's own
     * messages are taken as deleted by the owner, the other side's as by
     * the other side (the owner deleting them cannot be told apart).
     */
    public const DELETED_BY_OWNER = 'owner';

    public const DELETED_BY_OTHER = 'other';

    /** Both sides' messages at once: the whole chat cleared. */
    public const DELETED_BY_MIXED = 'mixed';

    protected $table = 'telegram_security_bot_updates';

    protected $fillable = [
        'update_id',
        'type',
        'connection_id',
        'chat_id',
        'chat_name',
        'from_id',
        'from_name',
        'outgoing',
        'message_id',
        'kind',
        'text',
        'payload',
        'deleted_at',
        'notice',
        'notified_at',
        'notify_error',
        'notify_tries',
        'notify_tried_at',
        'deleted_by',
        'burst_id',
        'file_uid',
        'media_path',
        'media_size',
        'media_saved_at',
        'media_error',
        'media_tries',
        'media_tried_at',
        'warned',
        'reminded_at',
    ];

    protected function casts(): array
    {
        return [
            'update_id' => 'integer',
            'chat_id' => 'integer',
            'from_id' => 'integer',
            'outgoing' => 'boolean',
            'message_id' => 'integer',
            'payload' => 'array',
            'deleted_at' => 'datetime',
            'notified_at' => 'datetime',
            'notify_tries' => 'integer',
            'notify_tried_at' => 'datetime',
            'burst_id' => 'integer',
            'media_size' => 'integer',
            'media_saved_at' => 'datetime',
            'media_tries' => 'integer',
            'media_tried_at' => 'datetime',
            'reminded_at' => 'datetime',
        ];
    }

    /** The message itself as Telegram sent it (business_message / edited_business_message ...). */
    public function body(): array
    {
        $body = $this->payload[$this->type] ?? null;

        return is_array($body) ? $body : [];
    }

    /** The whole text or caption (the text column keeps only the start of a long one). */
    public function words(): string
    {
        $body = $this->body();

        return trim((string) ($body['text'] ?? $body['caption'] ?? $this->text ?? ''));
    }
}
