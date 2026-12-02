<?php

declare(strict_types=1);

namespace App\Application\Telegram\Support;

use App\Application\Telegram\Services\SpamBotCheck;
use danog\MadelineProto\API;

/**
 * Asks @SpamBot through a session already open (SpamBotCheck::askThrough).
 * A class of its own so the invite run's tests can stand in for the bot.
 */
class SpamBotAsker
{
    /**
     * The bot's answer, every part of it; throws when it says nothing in $wait s.
     */
    public function ask(API $api, int $wait): string
    {
        return SpamBotCheck::askThrough($api, $wait);
    }
}
