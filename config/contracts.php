<?php

/*
|--------------------------------------------------------------------------
| The contracts group ("Contracts-Договоры")
|--------------------------------------------------------------------------
|
| The CRM bot posts every new contract there and the lawyer answers a
| client's card with the terms of payment. Whoever has the duty "contracts"
| (Listeners -> Who does what; Driver Check by default) reads the group
| into telegram_contracts: see App\Application\Telegram\Contracts.
|
*/

return [

    /* 0 switches the reading off. */
    'chat_id' => (int) env('TELEGRAM_CONTRACTS_CHAT_ID', -1001879857206),

    /* The lawyer (Alisher Yuldashev): the account of today, and the deleted one he answered from until autumn 2025. */
    'lawyer_ids' => [8444270844, 1041190216],

    /* Pages of 100 messages one tick reads: the whole history takes some minutes, the account works meanwhile. */
    'pages_per_tick' => 5,

    /* How often the newest 100 messages are read again for edits, seconds. */
    'edits_every' => 600,

];
