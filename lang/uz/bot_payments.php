<?php

/*
|--------------------------------------------------------------------------
| Payment in the bots (BotPayments): the pay buttons and the receipt line
|--------------------------------------------------------------------------
*/

return [
    'btn_click' => "💳 Click orqali to'lash",
    'btn_payme' => "💳 Payme orqali to'lash",
    'btn_card' => "🔁 Kartani ulash (Payme, avto to'lov)",
    'btn_card_on' => "🔁 :card karta — avto to'lov",
    'btn_coupon' => '🎟 Kupon kiritish',

    /* Coupons and time given by hand (BotCoupons, BotPayments::grant; the owner, 12-21): plain words, both bots. */
    'coupon' => [
        'ask' => '🎟 Kupon kodini bitta xabarda yuboring.',
        'ok' => "🎟 Kupon qabul qilindi: +:time.\nObuna :until gacha.",
        'again' => '🎟 Bu kuponni avval ishlatgansiz. Obuna :until gacha.',
        'again_over' => '🎟 Bu kuponni avval ishlatgansiz.',
        'unknown' => "❌ Bunday kupon yo'q. Kodni tekshirib, qayta yuboring.",
        'off' => '❌ Bu kupon endi amal qilmaydi.',
        'expired' => '⌛️ Bu kuponning muddati tugagan.',
        'used_up' => "❌ Bu kupon to'liq ishlatib bo'lingan.",
        'free' => '✅ Sizda bepul kirish bor — kupon kerak emas.',
        'closed' => '⛔️ Kirish yopilgan — kupon uni ochmaydi.',
    ],
    'granted' => "🎁 Sizga :time qo'shildi.\nObuna :until gacha.",
    'duration' => [
        'days' => ':count kun',
        'hours' => ':count soat',
        'minutes' => ':count daqiqa',
    ],
    /* The subscription's term in words (BotPayments::period): months to the same day (12-21) or days (duration.days). */
    'period' => [
        'months' => ':count oy',
    ],
    'receipt' => [
        'sender' => 'Xabar yuborish botiga obuna, :period',
        'security' => 'Zanjeer Security obunasi, :period',
    ],
];
