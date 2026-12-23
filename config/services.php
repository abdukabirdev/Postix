<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Mailgun, Postmark, AWS and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'postmark' => [
        'key' => env('POSTMARK_API_KEY'),
    ],

    'resend' => [
        'key' => env('RESEND_API_KEY'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],
    'warehouse' => [
        'api_url' => env('WAREHOUSE_API_URL'),
        'login' => env('WAREHOUSE_API_LOGIN'),
        'password' => env('WAREHOUSE_API_PASSWORD'),
    ],
    /*
     * The CRM's API (crm.zanjeer.uz): the penalty bot's requests are looked
     * up here. URL without "/v1"; the token is logged in and cached.
     */
    'crm' => [
        'api_url' => env('CRM_API_URL', 'https://crm.zanjeer.uz/api'),
        'email' => env('CRM_API_EMAIL'),
        'password' => env('CRM_API_PASSWORD'),
        /* The lawyer's terms into the contragent cards (Contracts\ContractCrm): a token of its own, the login's is not taken there. Empty - nothing is sent. */
        'contragents_token' => env('CONTRAGENTS_API_TOKEN'),
    ],
    
    'telegram' => [

        'api_id' => env('TELEGRAM_API_ID'),
        'api_hash' => env('TELEGRAM_API_HASH'),

        /*
         * Daily save of group members into the accounts' contacts
         * (telegram:sync-contacts). Kept deliberately slow: Telegram
         * restricts accounts that add contacts in bulk.
         */
        'contact_sync' => [
            /* When the daily run starts (routes/console.php) and the report expects it. */
            'schedule_at' => env('TELEGRAM_CONTACT_SYNC_AT', '03:30'),
            'daily_limit' => (int) env('TELEGRAM_CONTACT_SYNC_DAILY_LIMIT', 80),
            'delay_min' => (int) env('TELEGRAM_CONTACT_SYNC_DELAY_MIN', 3),
            'delay_max' => (int) env('TELEGRAM_CONTACT_SYNC_DELAY_MAX', 5),
        ],
        /*
         * Groups the driver check listener watches, as a comma (or whitespace)
         * separated list: one link, several, or none at all.
         *
         * These are only the seed values - on startup they are imported into
         * telegram_driver_check_chats, which is what the listener actually
         * reads, so chats can be added from the panel without a deploy.
         */
        'driver_check_chat_links' => array_values(
            array_filter(
                array_map(
                    'trim',
                    preg_split(
                        '/[\s,;]+/',
                        (string) env(
                            'TELEGRAM_DRIVER_CHECK_CHAT_LINKS',
                            (string) env('TELEGRAM_DRIVER_CHECK_CHAT_LINK', '')
                        )
                    ) ?: []
                ),
                static fn (string $link): bool => $link !== ''
            )
        ),
        'driver_check_account_id' => env('TELEGRAM_DRIVER_CHECK_ACCOUNT_ID'),
        'driver_check_notification_chat_id' => env('TELEGRAM_DRIVER_CHECK_NOTIFICATION_CHAT_ID'),
        /*
         * Shared with the gateway project, which receives the Telegram
         * webhook and forwards updates to POST /api/telegram/webhook. It
         * arrives as X-Telegram-Bot-Api-Secret-Token or as a bearer
         * token. The bot token itself lives in config/telegram.php.
         */
        'bot_webhook_secret' => env('TELEGRAM_BOT_WEBHOOK_SECRET'),

        /*
         * Where the sender bot's and the profile bot's webhooks point.
         * Empty - straight to this site (SenderBotService::WEBHOOK,
         * SecurityBotService::WEBHOOK). Only to send them through izicrm.uz
         * again, should the site's certificate die: put its address here,
         * run config:clear and press "Set again" on the bot's page.
         */
        'sender_bot_webhook' => env('TELEGRAM_SENDER_BOT_WEBHOOK'),
        'security_bot_webhook' => env('TELEGRAM_SECURITY_BOT_WEBHOOK'),

        /*
         * The links under the sender bot's copies: through this site's
         * page /t/{name} (true, it counts who opened them) or straight to
         * t.me (false - should the site's certificate die again).
         */
        'sender_bot_via_site' => (bool) env('TELEGRAM_SENDER_BOT_VIA_SITE', true),

        /*
         * The bearer token of the developer's read-only report
         * (GET /api/telegram/report/group-invites). Empty or shorter than
         * 32 characters - the address answers 404.
         */
        'report_token' => env('TELEGRAM_REPORT_TOKEN'),

        /*
         * The bearer token of the developer's chat reader
         * (GET /api/telegram/reader/...): it opens the content of chats, so
         * it is not the report token. Empty or shorter than 32 characters -
         * the address answers 404.
         */
        'reader_token' => env('TELEGRAM_READER_TOKEN'),

        /*
         * Where problems are told to the developer (DeveloperAlerts): a bot
         * and the chat it writes to. Empty - they are only recorded on the
         * "How it works" page and in the log. The same problem is told once
         * per window_minutes.
         */
        'alerts' => [
            'bot_token' => env('TELEGRAM_ALERT_BOT_TOKEN'),
            'chat_id' => env('TELEGRAM_ALERT_CHAT_ID'),
            'window_minutes' => (int) env('TELEGRAM_ALERT_WINDOW_MINUTES', 30),
        ],
    ],

    /*
     * Payment in the bots (BotPaymentSettings): each bot has its own Click
     * cashier (click.bots.sender / .security; empty - the shared click lines),
     * Payme is one cashier for both. Only here - the
     * panel shows whether they are filled in, the keys by their last four
     * characters, and never changes them. The price and the switch of each
     * bot are in the panel (... > Оплата). A server with a cached config
     * needs "php artisan config:clear" after a change.
     */
    'click' => [
        'service_id' => env('CLICK_SERVICE_ID'),
        'merchant_id' => env('CLICK_MERCHANT_ID'),
        'merchant_user_id' => env('CLICK_MERCHANT_USER_ID'),
        'secret_key' => env('CLICK_SECRET_KEY'),
        'bots' => [
            'sender' => [
                'service_id' => env('CLICK_SENDER_SERVICE_ID'),
                'merchant_id' => env('CLICK_SENDER_MERCHANT_ID'),
                'merchant_user_id' => env('CLICK_SENDER_MERCHANT_USER_ID'),
                'secret_key' => env('CLICK_SENDER_SECRET_KEY'),
            ],
            'security' => [
                'service_id' => env('CLICK_SECURITY_SERVICE_ID'),
                'merchant_id' => env('CLICK_SECURITY_MERCHANT_ID'),
                'merchant_user_id' => env('CLICK_SECURITY_MERCHANT_USER_ID'),
                'secret_key' => env('CLICK_SECURITY_SECRET_KEY'),
            ],
        ],
    ],

    'payme' => [
        'merchant_id' => env('PAYME_MERCHANT_ID'),
        'key' => env('PAYME_KEY'),
        /* true: Payme's sandbox (test.paycom.uz) and PAYME_TEST_KEY. */
        'test' => (bool) env('PAYME_TEST', false),
        'test_key' => env('PAYME_TEST_KEY'),
        /*
         * Payme's Subscribe API (BotCards): the person's card is kept as
         * Payme's token and each month is taken from it. A cashier of its
         * own (Payme opens it for subscribe), its id and key; the sandbox
         * (PAYME_TEST) uses its test key.
         */
        'subscribe' => [
            'id' => env('PAYME_SUBSCRIBE_ID'),
            'key' => env('PAYME_SUBSCRIBE_KEY'),
            'test_key' => env('PAYME_SUBSCRIBE_TEST_KEY'),
        ],
    ],

];
