<?php

/*
|--------------------------------------------------------------------------
| Payment in the bots (BotPayments): the pay buttons and the receipt line
|--------------------------------------------------------------------------
*/

return [
    'btn_click' => '💳 Оплатить через Click',
    'btn_payme' => '💳 Оплатить через Payme',
    'btn_card' => '🔁 Привязать карту (Payme, автооплата)',
    'btn_card_on' => '🔁 Карта :card — автооплата',
    'btn_coupon' => '🎟 Ввести купон',

    /* Coupons and time given by hand (BotCoupons, BotPayments::grant; the owner, 12-21): plain words, both bots. */
    'coupon' => [
        'ask' => '🎟 Отправьте код купона одним сообщением.',
        'ok' => "🎟 Купон принят: +:time.\nПодписка до :until.",
        'again' => '🎟 Этот купон вы уже использовали. Подписка до :until.',
        'again_over' => '🎟 Этот купон вы уже использовали.',
        'unknown' => '❌ Такого купона нет. Проверьте код и отправьте ещё раз.',
        'off' => '❌ Этот купон больше не действует.',
        'expired' => '⌛️ Срок этого купона закончился.',
        'used_up' => '❌ Этот купон уже использовали все, для кого он был.',
        'free' => '✅ У вас бесплатный доступ — купон не нужен.',
        'closed' => '⛔️ Доступ закрыт — купон его не откроет.',
    ],
    'granted' => "🎁 Вам добавлено :time.\nПодписка до :until.",
    'duration' => [
        'days' => ':count день|:count дня|:count дней',
        'hours' => ':count час|:count часа|:count часов',
        'minutes' => ':count минута|:count минуты|:count минут',
    ],
    /* The subscription's term in words (BotPayments::period): months to the same day (12-21) or days (duration.days). */
    'period' => [
        'months' => ':count месяц|:count месяца|:count месяцев',
    ],
    'receipt' => [
        'sender' => 'Подписка на бот рассылки, :period',
        'security' => 'Подписка Zanjeer Security, :period',
    ],
];
