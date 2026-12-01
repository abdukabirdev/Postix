<?php

/*
|--------------------------------------------------------------------------
| The sender bot: what it says in Telegram (Uzbek, Latin)
|--------------------------------------------------------------------------
|
| The card_*, history_*, groups_*, done_links, driver_link, operator_lead_*,
| admin_menu, admin_stats_* and confirm lines go out as HTML: no bare < > &.
|
*/

return [
    'choose_language' => "Здравствуйте! Выберите язык.\nAssalomu alaykum! Tilni tanlang.\n\n🚚 Водитель? Перешлите сюда объявление из группы — дам контакт автора.\n🚚 Haydovchimisiz? Guruhdagi e'lonni shu yerga yuboring — muallif kontaktini beraman.",
    'lang_ru' => '🇷🇺 Русский',
    'lang_uz' => "🇺🇿 O'zbekcha",
    'language_set' => "Til: o'zbekcha.",

    'requested' => "✅ Foydalanish uchun so'rov administratorga yuborildi.\nU javob berishi bilan sizga yozaman.",
    'still_pending' => "⏳ So'rovingiz hali administratorda. U javob berishi bilan sizga yozaman.",
    'rejected' => "❌ Administrator so'rovni rad etdi.",
    'blocked' => '⛔️ Administrator botdan foydalanishni yopib qo‘ydi.',
    'approved' => "🎉 Ruxsat berildi!\n\n«✉️ Xabar yuborish» tugmasini bosing yoki shunchaki matnni yuboring — men uni guruhlarga jo‘nataman.\nBarcha imkoniyatlar — «❓ Yordam».",

    'menu' => 'Nima qilamiz?',
    'btn_send' => '✉️ Xabar yuborish',
    'btn_posts' => '📋 Mening xabarlarim',
    'btn_history' => '📜 Tarix',
    'btn_groups' => '👥 Guruhlar',
    'btn_help' => '❓ Yordam',
    'btn_language' => '🌐 Til',
    'btn_admin' => '🛠 Admin',
    'btn_cancel' => '✖️ Bekor qilish',
    'btn_start' => '✅ Boshlash',
    'btn_later' => '🕒 Keyinroq',
    'btn_back' => '⬅️ Orqaga',

    'help' => "Botdan qanday foydalanish:\n\n"
        . "✉️ Xabar yuborish — matn, rasm yoki video yuboring (tugmasiz ham bo‘ladi). So‘ng necha marta va necha daqiqada takrorlashni yozing. Xabar botning barcha guruhlariga ketadi. «🕒 Keyinroq» — kerakli vaqtda boshlash.\n\n"
        . "📋 Mening xabarlarim — ketayotgan xabarlar: ⏸ pauza, ⚡️ hozir yuborish, ⏹ to‘xtatish, 👁 xabarni ko‘rish.\n\n"
        . "📜 Tarix — oldingi xabarlar: 🔁 shu matn bilan takrorlash, 🗑 guruhlardan o‘chirish (48 soat ichida).\n\n"
        . "👥 Guruhlar — xabarlar qayerga ketadi, havolalari bilan.\n\n"
        . "🚚 Haydovchilar e'loningizni botga yuborishadi va lichkangizni olishadi. Lichka berib bo‘lmasa (@username yo‘q), bot haydovchidan kontakt so‘rab, sizga yuboradi.",

    'ask_text' => "Guruhlarga yuboriladigan xabarni jo‘nating.\nMatn, rasm yoki izohli video bo‘lishi mumkin.",
    'bad_message' => "Bunday xabarni yubora olmayman. Matn, rasm, video yoki fayl jo‘nating.",
    'ask_times' => 'Xabar necha marta yuborilsin? 1 dan :max gacha son yozing.',
    'bad_times' => '1 dan :max gacha son kerak.',
    'ask_interval' => 'Necha daqiqada bir takrorlansin? :min dan :max gacha son yozing.',
    'bad_interval' => ':min dan :max gacha daqiqa kerak.',
    'ask_start' => "Qachon boshlaymiz? Tugmani tanlang yoki vaqtni yozing, masalan 18:30 (Toshkent vaqti).",
    'bad_start' => 'Vaqtni tushunmadim. Shunday yozing: 18:30 — yoki tugmani tanlang.',
    'start_now' => 'darhol',
    'confirm' => "Tekshiring:\n\n:groups\n🔁 Necha marta: :times\n⏱ Oraliq: :interval\n🕒 Boshlanishi: :start\n\nXabar — yuqorida. Boshlaymizmi?",
    'confirm_quiet' => '🌙 Hozir sokin soatlar: yuborish :time da boshlanadi.',
    'confirm_buttons' => "Yuqoridagi xabar ostidagi «✅ Boshlash», «🕒 Keyinroq» yoki «✖️ Bekor qilish» tugmasini bosing.",
    'started' => '🚀 Boshlandi! Birinchi yuborish — hozir.',
    'started_later' => '🕒 Rejalashtirildi: birinchi yuborish :time.',
    'cancelled' => 'Bekor qilindi.',
    'no_groups' => "Administrator hali yuborish uchun guruh qo‘shmagan. Keyinroq urinib ko‘ring.",
    'limit_active' => "⏳ Sizda allaqachon :max ta ketayotgan xabar bor — bu chegara. Tugashini kuting yoki «📋 Mening xabarlarim» da birini to‘xtating.",
    'limit_day' => "⏳ Bugun :max ta xabar boshladingiz — bu kunlik chegara. Ertaga yana mumkin.",

    'groups_list' => "Xabarlar shu guruhlarga yuboriladi:\n\n:list",
    'groups_no_link' => "Havolasi yo‘q guruhlarning ochiq manzili yo‘q — havolani administratordan so‘rang.",
    'posts_none' => "Hozir ketayotgan xabarlaringiz yo‘q.\nOldingilari — «📜 Tarix» da.",
    'posts_title' => 'Ketayotgan xabarlaringiz (:count):',
    'post_gone' => 'Bu xabar endi yo‘q.',
    'not_open' => 'Bu xabar endi ketmayapti.',
    'paused_alert' => '⏸ Pauzaga qo‘yildi. Kerak bo‘lganda «▶️ Davom ettirish».',
    'resumed_alert' => '▶️ Xabar davom etmoqda.',
    'now_alert' => '⚡️ Bir necha soniyada yuboraman.',
    'now_quiet' => '🌙 Hozir sokin soatlar: :time da yuboraman.',
    'stopped' => '⏹ #:id xabar to‘xtatildi.',
    'admin_says' => '✉️ Administratordan xabar:',
    'all_stopped_by_admin' => "⏹ Administrator barcha xabarlaringizni to‘xtatdi (:count).",
    'stopped_by_admin' => '⏹ Administrator #:id xabarni to‘xtatdi.',
    'paused_by_admin' => '⏸ Administrator #:id xabarni pauzaga qo‘ydi.',
    'resumed_by_admin' => '▶️ Administrator #:id xabarni davom ettirdi.',
    'done' => '✅ #:id xabar tugadi: :times marta, :groups ta guruhga.',
    'done_links' => 'Oxirgi yuborish:',
    'failed' => "⚠️ #:id xabar hech bir guruhga yetib bormadi.\n:error",
    'failed_no_groups' => "⚠️ #:id xabar to‘xtatildi: yuborish guruhlari o‘chirilgan.",
    'delete_nothing' => "O‘chiradigan narsa yo‘q: guruhlarda nusxa yo‘q yoki 48 soatdan ko‘p o‘tgan.",
    'delete_queued' => "🗑 Guruhlardan :count ta xabarni o‘chiryapman. Tugatgach yozaman.",
    'deleted_done' => "🗑 #:id xabar: guruhlardan o‘chirildi :deleted, bo‘lmadi :failed.",
    'deleted_by_admin' => "🗑 Administrator #:id xabarni guruhlardan o‘chirdi (:deleted ta).",
    'next_now' => 'hozir',
    'media' => '[media]',
    'today_at' => 'bugun :time da',
    'tomorrow_at' => 'ertaga :time da',

    /* The card of a post. */
    'card_title' => '📌 <b>Xabar #:id</b> · :status',
    'card_author' => '👤 :name:username',
    'card_progress' => '🔁 Yuborildi :times dan :sent · ⏱ :interval',
    'card_groups_all' => '👥 Barcha guruhlar (:count)',
    'card_groups_some' => '👥 :all dan :count: :names',
    'card_next' => '⏭ Keyingisi: :next',
    'card_copies' => '📨 Yetib bordi: :ok',
    'card_copies_failed' => '📨 Yetib bordi: :ok · bormadi: :failed',
    'card_deleted' => "🗑 Guruhlardan o‘chirildi :time",
    'card_deleting' => "🗑 Guruhlardan o‘chirilmoqda…",
    'card_finished' => '🏁 Tugadi :time',
    'status_active' => '🟢 ketmoqda',
    'status_paused' => '⏸ pauzada',
    'status_done' => '✅ tugadi',
    'status_stopped' => "⏹ to‘xtatildi",
    'status_failed' => '⚠️ xato',
    'btn_pause' => '⏸ Pauza',
    'btn_resume' => '▶️ Davom ettirish',
    'btn_now' => '⚡️ Hozir yuborish',
    'btn_stop_short' => "⏹ To‘xtatish",
    'btn_show' => "👁 Ko‘rsatish",
    'btn_again' => '🔁 Takrorlash',
    'btn_delete' => "🗑 Guruhlardan o‘chirish",
    'btn_delete_yes' => "✅ Ha, o‘chirish (:count)",
    'btn_delete_no' => "↩️ Yo‘q",
    'btn_block_author' => '⛔️ Muallifni bloklash',

    'history_title' => '📜 <b>Xabarlar tarixi</b> · :pages dan :page-sahifa',
    'history_totals' => 'Jami xabarlar: :posts · yetib bordi: :copies',
    'history_line' => '<b>#:id</b> · :status · :time',
    'history_none' => "Hali oldingi xabarlar yo‘q.",

    /* The watermark under every copy in the groups (always in Uzbek: it is for the groups' readers). */
    'wm_author' => "E'lon egasi:",
    'wm_btn_author' => "✍️ E'lon egasiga yozish",
    'wm_btn_channel' => '🚚 Boshqa yuklar',
    'wm_btn_post' => "📢 E'lon berish",

    /* Drivers: whoever forwards a post to reach its author. */
    'btn_contact_author' => "✍️ Muallif bilan bog‘lanish",
    'btn_write_author' => '✍️ Muallifga yozish',
    'btn_share_contact' => '📱 Kontaktni ulashish',
    'driver_link' => "✍️ E'lon muallifi: <b>:name</b>:username\n«:preview»\n\nUnga yozish uchun tugmani bosing.",
    'driver_ask_contact' => "Bu e'lon muallifining lichkasini bera olmayman.\n\n«📱 Kontaktni ulashish» ni bosing — raqamingizni muallifga beraman, u sizga yozadi.",
    'driver_contact_sent' => "✅ Kontaktingizni e'lon muallifiga berdim. Kuting, u sizga yozadi.",
    'driver_cancelled' => 'Mayli, kontaktni bermayman.',
    'driver_relay' => "✍️ E'lon muallifi: <b>:name</b>
📞 :phone
«:preview»

Unga qo‘ng‘iroq qiling yoki yozing.",
    'driver_not_found' => "Bu e'lonni xabarlarimiz orasidan topmadim.\nGuruhdagi bot xabarini to‘liq shu yerga yuboring («Yuborish/Переслать» tugmasi).",
    'driver_own_post' => 'Bu sizning #:id xabaringiz 🙂',
    'operator_lead_link' => "🚚 Haydovchi #:id xabaringiz bo‘yicha lichkangizni oldi «:preview»\n👤 :driver",
    'operator_lead_contact' => "🚚 Haydovchi #:id xabar bo‘yicha bog‘lanmoqchi «:preview»\n👤 :driver\n📞 :phone\n\nUnga yozing yoki qo‘ng‘iroq qiling.",

    'minutes' => ':m daqiqa',
    'hours' => ':h soat',
    'hours_minutes' => ':h soat :m daqiqa',
    'interval_none' => '—',

    /* To the admin (the admin reads Russian; these stay for completeness). */
    'admin_request' => "🔔 Xabar botiga yangi so'rov\n\n👤 :name\n:username🆔 :id\n🌐 :language",
    'admin_request_link' => "\n\nRuxsat berish yoki rad etish: :link",
    'admin_test' => "🔔 Tekshiruv: yangi so'rovlar haqida xabarlar shunday keladi.",
    'admin_new_post' => '🆕 <b>Yangi xabar</b> (xabar — yuqorida)',
    'admin_menu' => "🛠 <b>Administrator</b>\n\n📥 Javob kutmoqda: :pending\n🚀 Ketmoqda: :active · pauzada: :paused\n📊 Bugun: xabarlar :posts_today · yetdi :copies_today · xato :errors_today\n🚚 Bugun haydovchilar: :leads_today\n👥 Ruxsat berilganlar: :approved",
    'admin_stats_title' => '📊 <b>Oxirgi 7 kun</b>',
    'admin_stats_day' => ':day — xabarlar :posts · yetdi :copies · haydovchilar :leads',
    'admin_stats_top' => "🏆 Eng ko‘p xabar yuborganlar:",
    'admin_no_requests' => "Yangi so'rovlar yo‘q.",
    'admin_no_posts' => "Hozir xabarlar yo‘q.",
    'admin_blocked' => ':name bloklandi, xabarlari to‘xtatildi.',
    'btn_adm_requests' => "📥 So'rovlar (:count)",
    'btn_adm_posts' => '🚀 Xabarlar (:count)',
    'btn_adm_stats' => '📊 7 kunlik statistika',
    'btn_adm_panel' => '🖥 Panelni ochish',
    'btn_approve' => '✅ Ruxsat berish',
    'btn_reject' => '❌ Rad etish',
    'admin_approved' => '✅ Ruxsat berildi',
    'admin_rejected' => '❌ Rad etildi',
    'admin_already' => 'Allaqachon hal qilingan',
    'admin_only' => 'Buni faqat administrator qila oladi.',
];
