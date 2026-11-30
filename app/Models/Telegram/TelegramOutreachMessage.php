<?php

declare(strict_types=1);

namespace App\Models\Telegram;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * One private message to a group's admin (an advertising offer), sent by a
 * listener switched on for outreach (OutreachSender).
 *
 * @property int                             $id
 * @property int                             $telegram_account_id
 * @property string                          $campaign
 * @property string                          $kind
 * @property int|null                        $target_user_id
 * @property string|null                     $target_username
 * @property string|null                     $target_name
 * @property string|null                     $source
 * @property list<array<string, mixed>>|null $groups
 * @property string                          $text
 * @property string|null                     $note
 * @property string                          $status
 * @property int                             $attempts
 * @property string|null                     $error
 * @property int|null                        $telegram_message_id
 * @property \Illuminate\Support\Carbon|null $sent_at
 * @property \Illuminate\Support\Carbon|null $replied_at
 * @property \Illuminate\Support\Carbon|null $last_reply_at
 * @property string|null                     $last_reply_text
 * @property int                             $replies
 */
class TelegramOutreachMessage extends Model
{
    public const KIND_FIRST = 'first';

    public const KIND_FOLLOWUP = 'followup';

    public const KINDS = [self::KIND_FIRST, self::KIND_FOLLOWUP];

    public const STATUS_PENDING = 'pending';

    public const STATUS_SENDING = 'sending';

    public const STATUS_SENT = 'sent';

    public const STATUS_FAILED = 'failed';

    public const STATUS_CANCELLED = 'cancelled';

    public const SOURCES = ['admin', 'creator', 'about', 'pinned', 'other'];

    protected $fillable = [
        'telegram_account_id',
        'campaign',
        'kind',
        'target_user_id',
        'target_username',
        'target_name',
        'source',
        'groups',
        'text',
        'note',
        'status',
        'attempts',
        'error',
        'telegram_message_id',
        'sent_at',
        'replied_at',
        'last_reply_at',
        'last_reply_text',
        'replies',
    ];

    protected function casts(): array
    {
        return [
            'telegram_account_id' => 'integer',
            'target_user_id' => 'integer',
            'groups' => 'array',
            'attempts' => 'integer',
            'telegram_message_id' => 'integer',
            'sent_at' => 'datetime',
            'replied_at' => 'datetime',
            'last_reply_at' => 'datetime',
            'replies' => 'integer',
        ];
    }

    /**
     * The rows of the same person in a campaign: by id or by username
     * (a username is all that is known before the first send).
     *
     * @param Builder<self> $query
     * @return Builder<self>
     */
    public function scopeSamePerson(Builder $query, string $campaign, ?int $userId, ?string $username): Builder
    {
        return $query->where('campaign', $campaign)->where(function (Builder $q) use ($userId, $username): void {
            $any = false;

            if ($userId !== null && $userId > 0) {
                $q->orWhere('target_user_id', $userId);
                $any = true;
            }

            if ($username !== null && $username !== '') {
                $q->orWhereRaw('LOWER(target_username) = ?', [mb_strtolower($username)]);
                $any = true;
            }

            if (! $any) {
                $q->whereRaw('1 = 0');
            }
        });
    }
}
