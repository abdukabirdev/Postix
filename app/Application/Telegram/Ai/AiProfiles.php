<?php

declare(strict_types=1);

namespace App\Application\Telegram\Ai;

use App\Models\Telegram\OperationUser;
use danog\MadelineProto\SimpleEventHandler;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * A person with no profile on the card (OperationUser::ai_profile) gets one
 * written by the AI from their private chat, once, the first time the AI is
 * about to write to them - the 'profile' prompt. A profile written or
 * edited on the card is never touched.
 *
 * Only when there is enough of their own words to go by; a failure or a
 * thin chat is not tried again for a day.
 */
final class AiProfiles
{
    private const HISTORY = 80;

    private const MIN_THEIR_MESSAGES = 5;

    private const LIMIT = 600;

    private const SCHEMA = [
        'type' => 'object',
        'properties' => [
            'profile' => ['type' => 'string'],
        ],
        'required' => ['profile'],
        'additionalProperties' => false,
    ];

    public function __construct(
        private readonly AiClient $client,
        private readonly AiPrompts $prompts,
        private readonly AiChat $chat,
    ) {}

    public function ensure(SimpleEventHandler $telegram, int|string $peer, OperationUser $person, string $area, string $mode): void
    {
        if (trim((string) $person->ai_profile) !== '') {
            return;
        }

        try {
            if (! Cache::add('ai:profile-tried:' . $person->id, true, now()->addDay())) {
                return;
            }

            $messages = (array) ($telegram->messages->getHistory([
                'peer' => $peer,
                'limit' => self::HISTORY,
            ])['messages'] ?? []);

            $theirs = array_filter($messages, static fn (mixed $m): bool => is_array($m) && ! ($m['out'] ?? false) && trim((string) ($m['message'] ?? '')) !== '');

            if (count($theirs) < self::MIN_THEIR_MESSAGES) {
                return;
            }

            $answer = $this->client->ask(
                area: $area,
                kind: 'profile',
                mode: $mode,
                system: [$this->prompts->get('profile')],
                user: $this->chat->person($person) . "\n\nПереписка (старые сверху):\n"
                    . $this->chat->history($telegram, $peer, $person, $messages, self::HISTORY),
                schema: self::SCHEMA,
                personId: $person->id,
                subjectType: 'operation_user',
                subjectId: $person->id,
            );

            $profile = trim((string) ($answer->data['profile'] ?? ''));

            if ($profile === '') {
                return;
            }

            $person->forceFill(['ai_profile' => mb_substr($profile, 0, self::LIMIT)])->save();
            $answer->call?->update(['used' => true]);
        } catch (Throwable) {
            /* Without a profile the AI still writes, by the card's language and tone. */
        }
    }
}
