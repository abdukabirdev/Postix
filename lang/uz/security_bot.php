<?php

/*
 * What the profile bot (Zanjeer Security) writes to the profile's owner in
 * their private chat with it. HTML: the names come escaped.
 */
return [
    'deleted_one' => '🗑 <b>Xabar o‘chirildi</b> · yuboruvchi :who',
    'deleted_many' => '🗑 <b>O‘chirilgan xabarlar: :count</b> · :who bilan yozishma',
    'written' => 'yozilgan :time',
    'edited' => '✏️ o‘zgartirilgan edi',
    'own' => 'sizning xabaringiz',
    'unknown' => '❔ Ulardan :count tasi bot ulanishidan oldin kelgan: ichida nima bo‘lgani noma’lum.',
    'more_files' => '📎 Yana fayllar: :count. Ularni paneldagi «Kiruvchilar»da ko‘rish mumkin.',
    'not_forwarded' => '📎 :kind — Telegram qayta yuborishga ruxsat bermadi: :reason',
    'poll' => '📊 So‘rovnoma: :question',

    'welcome' => "✅ Bot profilingizga ulandi.\n\nSuhbatdosh xabarni o‘chirsa, kimdan bo‘lgani va ichida nima bo‘lganini shu yerga yuboraman.",
    'start_on' => "✅ Profilingiz ulangan.\n\nSuhbatdosh xabarni o‘chirsa, kimdan bo‘lgani va ichida nima bo‘lganini shu yerga yuboraman.",
    'start_off' => "O‘chirilgan xabarlarni yuborishim uchun meni profilingizga qo‘shing:\nSozlamalar → Telegram Business → Chat-botlar → :bot",

    'kinds' => [
        'photo' => 'Rasm',
        'video' => 'Video',
        'video_note' => 'Dumaloq video',
        'voice' => 'Ovozli xabar',
        'audio' => 'Audio',
        'document' => 'Fayl',
        'animation' => 'GIF',
        'sticker' => 'Stiker',
        'contact' => 'Kontakt',
        'location' => 'Joylashuv',
        'venue' => 'Joy',
        'poll' => 'So‘rovnoma',
        'dice' => 'Kubik',
        'other' => 'Matnsiz xabar',
    ],
];
