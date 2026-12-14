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
 */
class TelegramSecurityBotUpdate extends Model
{
    public const UPDATED_AT = null;

    public const BUSINESS_MESSAGE = 'business_message';

    public const BUSINESS_EDITED = 'edited_business_message';

    public const BUSINESS_DELETED = 'deleted_business_messages';

    public const BUSINESS_CONNECTION = 'business_connection';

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
        ];
    }
}
