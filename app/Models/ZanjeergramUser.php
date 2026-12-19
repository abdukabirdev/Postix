<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * An account logged in to the ZanjeerGram desktop client, as the client sent
 * it on its last start. See ZanjeergramUserController.
 *
 * @property int         $id
 * @property int         $user_id         Telegram user id
 * @property string|null $phone
 * @property string|null $username
 * @property string|null $first_name
 * @property string|null $last_name
 * @property string|null $app_version
 * @property string|null $os
 * @property \Illuminate\Support\Carbon|null $first_seen_at
 * @property \Illuminate\Support\Carbon|null $last_seen_at
 */
class ZanjeergramUser extends Model
{
    public const CREATED_AT = 'first_seen_at';

    public const UPDATED_AT = 'last_seen_at';

    protected $table = 'zanjeergram_users';

    protected $fillable = [
        'user_id',
        'phone',
        'username',
        'first_name',
        'last_name',
        'app_version',
        'os',
    ];

    protected function casts(): array
    {
        return [
            'user_id' => 'integer',
            'first_seen_at' => 'datetime',
            'last_seen_at' => 'datetime',
        ];
    }
}
