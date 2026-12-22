<?php

declare(strict_types=1);

namespace App\Helpers;

/**
 * The map of the driver-check panel: zone -> section -> subsection -> page.
 *
 *   zone        a big part of the work (the checks, our groups, the system)
 *   section     one product inside it, shown in the left menu
 *   subsection  the kind of page inside the section (work, data, settings)
 *   page        one page, one job
 *
 * The layout draws the left menu from here, the page header its trail, the
 * home page the whole map and the palette its list. A page that has to be
 * reachable from a second section is listed there again with `also` - the
 * link opens the page in its own section.
 */
final class DriverCheckNav
{
    public const HOME = '/driver-check';

    /**
     * [section key, zone, icon, [subsection key => [[page key, path, icon, also?, tabs?], ...]]]
     *
     * tabs: the paths of the page's tabs - pages of their own, opened from
     * the page, not listed in the menu, shown there as the page itself.
     */
    private const MAP = [
        ['checks', 'check', 'check-circle', [
            'results' => [
                ['operation_users', 'operation-users', 'users'],
                ['drivers', 'drivers', 'truck'],
                ['resolved_phones', 'resolved-phones', 'phone'],
            ],
            'sources' => [
                ['chats', 'chats', 'send'],
            ],
        ]],
        ['penalties', 'check', 'flag', [
            'log' => [
                ['penalties', 'penalties', 'flag'],
            ],
            'setup' => [
                ['penalty_sending', 'penalties/sending', 'sliders-h'],
                ['penalty_texts', 'penalties/settings', 'pencil'],
            ],
        ]],
        /* The contracts group: the bot's cards and the lawyer's terms (the owner, 12-22). */
        ['contracts', 'check', 'book', [
            'list' => [
                ['contracts', 'contracts', 'book'],
            ],
        ]],
        ['ai', 'check', 'spark', [
            'work' => [
                ['ai_overview', 'ai', 'pulse'],
                ['ai_journal', 'ai/journal', 'layers'],
                ['ai_voices', 'ai/voices', 'message'],
            ],
            'setup' => [
                ['ai_prompts', 'ai/prompts', 'pencil'],
            ],
        ]],
        ['people', 'check', 'users', [
            'staff' => [
                ['people', 'people', 'users'],
                ['operators', 'operators', 'operator'],
                ['sales', 'sales', 'trending'],
            ],
        ]],
        ['messages', 'check', 'message', [
            'auto' => [
                ['auto_main', 'auto-replies', 'sliders-h'],
                ['auto_keywords', 'auto-replies/keywords', 'message'],
                ['auto_greetings', 'auto-replies/greetings', 'spark'],
                ['auto_reminders', 'auto-replies/reminders', 'clock'],
            ],
            'personal' => [
                ['personal_answers', 'personal-answers', 'user'],
            ],
            'to_groups' => [
                ['scheduled_messages', 'scheduled-messages', 'calendar'],
                ['file_routes', 'file-routes', 'route'],
                ['file_log', 'file-routes/log', 'layers'],
            ],
        ]],
        ['contacts', 'groups', 'book', [
            'work' => [
                ['contact_overview', 'contact-report', 'play'],
                ['contact_runs', 'contact-report/runs', 'layers'],
            ],
            'data' => [
                ['contacts', 'contacts', 'book'],
                ['contact_groups', 'contact-sync', 'send'],
                ['contact_accounts', 'contact-accounts', 'phone'],
            ],
            'setup' => [
                ['contact_settings', 'contact-settings', 'sliders-h'],
            ],
        ]],
        ['join', 'groups', 'search', [
            'work' => [
                ['join_status', 'group-join', 'pulse'],
                ['join_log', 'group-join/log', 'layers'],
            ],
            'groups' => [
                ['join_joined', 'group-join/joined', 'check-circle'],
                ['join_queue', 'group-join/queue', 'clock'],
                ['join_rejected', 'group-join/rejected', 'x-circle'],
            ],
            'data' => [
                ['join_people', 'group-join/people', 'users'],
            ],
            'setup' => [
                ['join_keywords', 'group-join/keywords', 'hash'],
                ['join_settings', 'group-join/settings', 'sliders-h'],
            ],
        ]],
        ['invites', 'groups', 'send', [
            'work' => [
                ['invites_overview', 'group-invites', 'play'],
                ['invites_log', 'group-invites/log', 'layers'],
                ['invites_analysis', 'group-invites/analysis', 'chart'],
                ['invites_ranking', 'group-invites/ranking', 'trending'],
            ],
            'data' => [
                ['invites_groups', 'group-invites/groups', 'send'],
                ['invites_people', 'group-invites/people', 'users'],
                ['invites_accounts', 'group-invites/accounts', 'phone'],
            ],
            'drivers' => [
                ['invites_drivers', 'group-invites/drivers', 'truck'],
            ],
            'setup' => [
                ['invites_settings', 'group-invites/settings', 'sliders-h'],
            ],
        ]],
        ['group_bot', 'groups', 'bot', [
            'bot' => [
                ['bot_connection', 'group-invites/bot', 'key'],
                ['bot_reports', 'group-invites/bot/reports', 'mail'],
            ],
            'requests' => [
                ['bot_requests', 'group-invites/bot/requests', 'inbox'],
            ],
            'members' => [
                ['bot_members', 'group-invites/bot/members', 'logout'],
            ],
            'spam' => [
                ['spam_list', 'group-invites/spam', 'shield'],
                ['spam_admins', 'group-invites/spam/admins', 'users'],
                ['spam_messages', 'group-invites/spam/messages', 'trash'],
            ],
        ]],
        /*
         * Zanjeer (the owner, 12-16): both bots in a zone of their own, apart
         * from the drivers and the groups. The sender bot cut from 25 pages to
         * 11 (the owner, 12-16): what belongs together is one page.
         */
        ['sender_bot', 'zanjeer', 'message', [
            'work' => [
                ['sender_overview', 'sender-bot/overview', 'pulse'],
                ['sender_requests', 'sender-bot', 'users'],
                ['sender_chats', 'sender-bot/chats', 'message'],
                ['sender_posts', 'sender-bot/posts', 'send', false, ['sender-bot/history']],
                ['sender_leads', 'sender-bot/leads', 'truck'],
            ],
            'links' => [
                ['sender_links', 'sender-bot/links', 'link'],
                ['sender_links_people', 'sender-bot/links/people', 'eye'],
            ],
            'setup' => [
                ['sender_settings', 'sender-bot/settings', 'bot'],
                ['sender_groups', 'sender-bot/groups', 'users'],
                ['sender_limits', 'sender-bot/limits', 'sliders-h'],
            ],
            /* The bot's clients (the owner, 12-21): who, the subscription, coupons, a mailing to all; the payment. */
            'clients' => [
                ['sender_coupons', 'sender-bot/coupons', 'key'],
                ['sender_broadcast', 'sender-bot/broadcast', 'mail'],
                ['sender_payments', 'sender-bot/payments', 'card'],
            ],
        ]],
        ['security_bot', 'zanjeer', 'shield', [
            'bot' => [
                ['security_connection', 'security-bot', 'key'],
                ['security_users', 'security-bot/users', 'user'],
                ['security_profiles', 'security-bot/profiles', 'users'],
            ],
            'clients' => [
                ['security_people', 'security-bot/people', 'user'],
                ['security_coupons', 'security-bot/coupons', 'key'],
                ['security_broadcast', 'security-bot/broadcast', 'mail'],
                ['security_payments', 'security-bot/payments', 'card'],
            ],
            'data' => [
                ['security_chats', 'security-bot/chats', 'message'],
                ['security_inbox', 'security-bot/inbox', 'inbox'],
            ],
        ]],
        /* The ZanjeerGram desktop client (the owner, 12-22): who is logged in to it, next to the bots; and its updates. */
        ['zanjeergram', 'zanjeer', 'telegram', [
            'users' => [
                ['zanjeergram_users', 'zanjeergram/users', 'users'],
            ],
            'updates' => [
                ['zanjeergram_updates', 'zanjeergram/updates', 'download'],
            ],
        ]],
        ['telegram', 'system', 'telegram', [
            'accounts' => [
                ['sessions', 'sessions', 'key'],
                ['listeners', 'listeners', 'bot'],
                ['processes', 'watchdog', 'pulse', true],
            ],
            'duties' => [
                ['listener_duties', 'listeners/duties', 'route'],
                ['system', 'system', 'book'],
            ],
        ]],
        ['monitoring', 'system', 'pulse', [
            'control' => [
                ['control', 'control', 'play'],
            ],
            'processes' => [
                ['processes', 'watchdog', 'pulse'],
                ['driver_check_process', 'watchdog/driver-check', 'check-circle'],
                ['queue', 'queue', 'layers'],
            ],
            'problems' => [
                ['alerts', 'alerts', 'alert'],
            ],
        ]],
    ];

    /** @var array<string, array> */
    private static array $cache = [];

    /**
     * The zones in their order, each with its sections.
     *
     * @return array<int, array{key: string, title: string, sections: array}>
     */
    public static function zones(): array
    {
        $zones = [];

        foreach (self::tree() as $section) {
            $zones[$section['zone']] ??= [
                'key' => $section['zone'],
                'title' => __('driver_check.tree.zones.' . $section['zone']),
                'sections' => [],
            ];

            $zones[$section['zone']]['sections'][] = $section;
        }

        return array_values($zones);
    }

    /**
     * Every section with its subsections and pages, translated.
     */
    public static function tree(): array
    {
        $locale = app()->getLocale();

        if (isset(self::$cache[$locale])) {
            return self::$cache[$locale];
        }

        $tree = [];

        foreach (self::MAP as [$key, $zone, $icon, $subsections]) {
            $groups = [];

            foreach ($subsections as $subKey => $pages) {
                $items = [];

                foreach ($pages as $page) {
                    $items[] = [
                        'key' => $page[0],
                        'name' => __('driver_check.tree.pages.' . $page[0]),
                        'path' => self::HOME . '/' . $page[1],
                        'icon' => $page[2],
                        'also' => $page[3] ?? false,
                        'tabs' => array_map(static fn (string $tab): string => self::HOME . '/' . $tab, $page[4] ?? []),
                    ];
                }

                $groups[] = [
                    'key' => $subKey,
                    'title' => __("driver_check.tree.sections.{$key}.{$subKey}"),
                    'items' => $items,
                ];
            }

            $tree[] = [
                'key' => $key,
                'zone' => $zone,
                'icon' => $icon,
                'title' => __("driver_check.tree.sections.{$key}.title"),
                'about' => __("driver_check.tree.sections.{$key}.about"),
                'groups' => $groups,
                'first' => $groups[0]['items'][0]['path'],
            ];
        }

        return self::$cache[$locale] = $tree;
    }

    /**
     * Where a path sits: its section, subsection and page, or null for the
     * home page and the pages outside the map (the profile). The longest
     * matching page wins, so /penalties/settings is not /penalties.
     *
     * @return array{section: array, group: array, item: array}|null
     */
    public static function locate(?string $path = null): ?array
    {
        $path = '/' . trim($path ?? request()->path(), '/');
        $found = null;

        foreach (self::tree() as $section) {
            foreach ($section['groups'] as $group) {
                foreach ($group['items'] as $item) {
                    if ($item['also']) {
                        continue;
                    }

                    foreach ([$item['path'], ...$item['tabs']] as $own) {
                        $hit = $path === $own || str_starts_with($path, $own . '/');

                        if ($hit && ($found === null || strlen($own) > $found['length'])) {
                            $found = ['section' => $section, 'group' => $group, 'item' => $item, 'length' => strlen($own)];
                        }
                    }
                }
            }
        }

        if ($found !== null) {
            unset($found['length']);
        }

        return $found;
    }

    /**
     * The flat list for the palette: page, and where it lives.
     */
    public static function palette(): array
    {
        $list = [];

        foreach (self::tree() as $section) {
            foreach ($section['groups'] as $group) {
                foreach ($group['items'] as $item) {
                    if ($item['also']) {
                        continue;
                    }

                    $list[] = [
                        'name' => $item['name'],
                        'group' => $section['title'] . ' · ' . $group['title'],
                        'path' => url($item['path']),
                        'icon' => $item['icon'],
                    ];
                }
            }
        }

        return $list;
    }
}
