<?php

/*
 * What the profile bot (Zanjeer Security) writes to the profile's owner in
 * their private chat with it. HTML: the names come escaped.
 */
return [
    'deleted_one' => '🗑 <b>Удалено сообщение</b> от :who',
    'deleted_many' => '🗑 <b>Удалено сообщений: :count</b> · переписка с :who',
    'written' => 'написано :time',
    'edited' => '✏️ было изменено',
    'own' => 'ваше сообщение',
    'unknown' => '❔ Из них :count пришли до подключения бота: что в них было, неизвестно.',
    'more_files' => '📎 И ещё файлов: :count. Их можно посмотреть в панели, во «Входящих».',
    'not_forwarded' => '📎 :kind — Telegram не дал переслать: :reason',
    'poll' => '📊 Опрос: :question',

    'welcome' => "✅ Бот подключён к вашему профилю.\n\nЕсли собеседник удалит сообщение, я пришлю сюда, от кого оно и что в нём было.",
    'start_on' => "✅ Ваш профиль подключён.\n\nЕсли собеседник удалит сообщение, я пришлю сюда, от кого оно и что в нём было.",
    'start_off' => "Чтобы я присылал удалённые сообщения, добавьте меня в свой профиль:\nНастройки → Telegram для бизнеса → Чат-боты → :bot",

    'kinds' => [
        'photo' => 'Фото',
        'video' => 'Видео',
        'video_note' => 'Кружок',
        'voice' => 'Голосовое',
        'audio' => 'Аудио',
        'document' => 'Файл',
        'animation' => 'GIF',
        'sticker' => 'Стикер',
        'contact' => 'Контакт',
        'location' => 'Геолокация',
        'venue' => 'Место',
        'poll' => 'Опрос',
        'dice' => 'Кубик',
        'other' => 'Сообщение без текста',
    ],
];
