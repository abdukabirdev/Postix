<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Application\Telegram\Ai\AiAddress;
use App\Application\Telegram\Ai\AiText;
use App\Models\Telegram\OperationUser;
use Tests\TestCase;

final class AiTextNameTest extends TestCase
{
    private static function person(string $name, ?array $address = null, string $language = 'ru', array $marks = []): OperationUser
    {
        return new OperationUser(['name' => $name, 'address' => $address, 'language' => $language, 'role' => 'sales', ...$marks]);
    }

    public function test_no_name_goes_to_a_person_without_an_address(): void
    {
        /* A man on «ты» with no address: the name goes. */
        $ivan = self::person('PETROV IVAN SERGEEVICH');

        $this->assertSame('По #LOG00747 тоже статус поменяй, ставка уже стоит', AiText::withoutName('Иван, по #LOG00747 тоже статус поменяй, ставка уже стоит', $ivan));
        $this->assertSame('Вы там? По #LOG00745 статус так и не поменялся', AiText::withoutName('Иван, вы там? По #LOG00745 статус так и не поменялся', $ivan));
        $this->assertSame('Статус поменяйте, пожалуйста.', AiText::withoutName('Статус поменяйте, пожалуйста, Иван.', $ivan));
        $this->assertSame('По #LOG00747 поменяйте', AiText::withoutName('Ivan, по #LOG00747 поменяйте', $ivan));

        /* Not names: left as they are. */
        $this->assertSame('Ок, спасибо', AiText::withoutName('Ок, спасибо', $ivan));
        $this->assertSame('Добрый день, статус поменяйте', AiText::withoutName('Добрый день, статус поменяйте', $ivan));

        [$text, $error] = AiText::check('Иван, по #LOG00747 тоже статус поменяй', $ivan);
        $this->assertNull($error);
        $this->assertSame('По #LOG00747 тоже статус поменяй', $text);
    }

    public function test_a_woman_is_called_with_opa_never_by_the_bare_name(): void
    {
        $zukhra = self::person('ABDURAKHMANOVA ZUKHRA XABIBULLAEVNA', marks: ['older' => true]);
        $odila = self::person('ADILOVA ODILA MAQSUD QIZI', null, 'uz', ['older' => true]);
        $anna = self::person('BELYAKOVA ANNA VLADIMIROVNA');

        $this->assertTrue(AiAddress::isWoman($zukhra));
        $this->assertTrue(AiAddress::respectful($odila));
        $this->assertSame('Зухра опа', AiAddress::callName($zukhra));
        $this->assertSame('Одила опа', AiAddress::callName($odila));

        $this->assertSame('Зухра опа, вы там? Статус по #EGS21823 пока не меняли', AiText::check('Зухра, вы там? Статус по #EGS21823 пока не меняли', $zukhra)[0]);
        $this->assertSame('И по #EGS21822 тоже, Зухра опа.', AiText::check('И по #EGS21822 тоже, Зухра.', $zukhra)[0]);
        /* Anna has no mark: no name and no "опа" (2026-12-09). */
        $this->assertSame('По #LOG00747 статус поменяйте', AiText::check('Аня, по #LOG00747 статус поменяйте', $anna)[0]);
        $this->assertSame('Шахло опа, доброе утро! Как вы?', AiText::check('Шахло опа, доброе утро! Как вы?', self::person('ASHUROVA SHAXLO ABDURAXMONOVNA', marks: ['older' => true]))[0]);

        /* No "жигар" to a woman, "ака" to her is "опа". */
        $this->assertSame('Буларга ҳам статус керак', AiText::check('Буларга ҳам статус керак, жигар', $odila)[0]);
        $this->assertSame('#EGS21855 ҳам турибди', AiText::check('Жигар, #EGS21855 ҳам турибди', $odila)[0]);
        $this->assertSame('Тамом. Текширинг', AiText::check('Тамом, жигар. Текширинг', $odila)[0]);
        $this->assertSame('Бугун ёпамиз опа', AiText::check('Бугун ёпамиз ака', $odila)[0]);
        $this->assertSame([null, 'Пустой текст'], AiText::check('Жигар', $odila));
    }

    public function test_respectful_is_vy_without_aka_older_is_aka(): void
    {
        /* Respectful only: «вы», no "ака", no name ("Суннатилла не ака, а с уважением"). */
        $sunnatilla = new OperationUser(['name' => 'TUXTAYEV SUNNATILLA KOBILOVICH', 'language' => 'uz', 'role' => 'operator', 'respectful' => true]);

        $this->assertNull(AiAddress::callName($sunnatilla));
        $this->assertSame('Буларга ҳам нарх керак', AiText::check('Суннатилла ака, буларга ҳам нарх керак', $sunnatilla)[0]);
        $this->assertSame('Нарх ёзинг', AiText::check('Суннатилла, нарх ёзинг', $sunnatilla)[0]);
        $this->assertSame('Нарх ёзиб юборинг, илтимос', AiText::check('Нарх ёзиб юборинг ака, илтимос', $sunnatilla)[0]);
        $this->assertSame('Топинг', AiText::check('Топинг жигар', $sunnatilla)[0]);

        /* A respectful woman: «вы», no "опа" either. */
        $dilobar = new OperationUser(['name' => 'XAYDAROVA DILOBAR OKTAMOVNA', 'language' => 'ru', 'role' => 'sales', 'respectful' => true]);
        $this->assertNull(AiAddress::callName($dilobar));
        $this->assertSame('Посмотрите статус, пожалуйста', AiText::check('Дилобар опа, посмотрите статус, пожалуйста', $dilobar)[0]);

        /* Older: «вы» and "Имя ака". */
        $oybek = new OperationUser(['name' => "TO'LAGANOV OYBEK SHOKIRJON O'G'LI", 'language' => 'uz', 'role' => 'operator', 'older' => true]);
        $abdukarim = new OperationUser(['name' => 'ABDUKARIM TOSHMUQUMOV', 'language' => 'uz', 'role' => 'operator', 'older' => true]);

        $this->assertTrue(AiAddress::respectful($oybek));
        $this->assertSame('Ойбек ака, нарх топилдими?', AiText::check('Ойбек, нарх топилдими?', $oybek)[0]);
        $this->assertSame('Абдукарим ака, нарх қани?', AiText::check('Абдукарим, нарх қани?', $abdukarim)[0]);
        $this->assertSame('Топинг', AiText::check('Топинг жигар', $oybek)[0]);

        /* A man on «ты»: "жигар" stays. */
        $jahongir = self::person('JALILOV JAHONGIR TOXIR OGLI', null, 'uz');
        $this->assertSame('Тез топ жигар', AiText::check('Тез топ жигар', $jahongir)[0]);
    }

    public function test_a_woman_with_no_mark_is_on_vy_without_opa_and_without_the_name(): void
    {
        /* Shohsanam: nobody marked her older, the AI wrote "опа" (owner, 2026-12-09). */
        $shohsanam = self::person('DJURAYEVA SHOXSANAM MANSURJON QIZI', null, 'uz');

        $this->assertTrue(AiAddress::isWoman($shohsanam));
        $this->assertTrue(AiAddress::respectful($shohsanam));
        $this->assertFalse(AiAddress::older($shohsanam));
        $this->assertNull(AiAddress::callName($shohsanam));

        $this->assertSame('Статусни ўзгартиринг', AiText::check('Шохсанам опа, статусни ўзгартиринг', $shohsanam)[0]);
        $this->assertSame('Бунга ҳам нарх керак', AiText::check('Бунга ҳам нарх керак, опа', $shohsanam)[0]);
        $this->assertNull(AiText::check('Статусни ўзгартир', $shohsanam)[0]);

        /* Tarasova, no mark either: "Анастасия опа, по #TLS05632 ..." went out (owner, 2026-12-10). */
        $tarasova = self::person('TARASOVA ANASTASIYA ANATOLEVNA');

        $this->assertFalse(AiAddress::older($tarasova));
        $this->assertTrue(AiAddress::respectful($tarasova));
        $this->assertNull(AiAddress::callName($tarasova));
        $this->assertSame('По #TLS05632 статус уже поменяли?', AiText::check('Анастасия опа, по #TLS05632 статус уже поменяли?', $tarasova)[0]);
        $this->assertSame('По запросу #TLS05632 статус пока не обновлён', AiText::check('Анастасия, по запросу #TLS05632 статус пока не обновлён', $tarasova)[0]);
    }

    public function test_the_texts_that_went_wrong_on_prod_2026_12_09(): void
    {
        /* "Елена, ..." went out: ELENA is "Элена" in our Cyrillic, the name was not known. */
        $elena = self::person('KIM ELENA GEORGIEVNA');
        $this->assertSame('По #EGS22484 статус пока прежний. Посмотрите, пожалуйста.', AiText::check('Елена, по #EGS22484 статус пока прежний. Посмотрите, пожалуйста.', $elena)[0]);
        $this->assertSame('Добрый день. По запросу #EGS22447 статус не менялся', AiText::check('Елена, добрый день. По запросу #EGS22447 статус не менялся', $elena)[0]);
        $this->assertSame('Елена опа, посмотрите #EGS22447', AiText::check('Елена, посмотрите #EGS22447', self::person('KIM ELENA GEORGIEVNA', marks: ['older' => true]))[0]);

        /* The name in the middle, its "опа" taken off: "Хорошо, Хосият, подождём", "Доброе утро, Шохсанам. ...". */
        $shohsanam = self::person('DJURAYEVA SHOXSANAM MANSURJON QIZI');
        $this->assertSame('Доброе утро. Подскажите, пожалуйста, по запросу #EGS22456 статус сейчас актуален?', AiText::check('Доброе утро, Шохсанам опа. Подскажите, пожалуйста, по запросу #EGS22456 статус сейчас актуален?', $shohsanam)[0]);
        $this->assertSame('Хорошо, подождём', AiText::check('Хорошо, Хосият опа, подождём', self::person('MAMADALIYEVA XOSIYAT KENJAYEVNA'))[0]);

        $xosiyat = self::person('MAMADALIYEVA XOSIYAT KENJAYEVNA', marks: ['older' => true]);
        $this->assertSame('Хорошо, Хосият опа, подождём', AiText::check('Хорошо, Хосият, подождём', $xosiyat)[0]);
        /* Called lately: the whole call goes, not only "опа". */
        $this->assertSame('Хорошо, подождём', AiText::check('Хорошо, Хосият опа, подождём', $xosiyat, ['Хосият опа, добрый день'])[0]);

        /* "ака" to a man on «ты» nobody marked older. */
        $zubayr = self::person("HUSANOV ZUBAYR BOBIR O'G'LI", null, 'uz');
        $this->assertSame('#EGS22489 да машина топдингми?', AiText::check('#EGS22489 да машина топдингми ака?', $zubayr)[0]);
        $this->assertSame('Нарх бер', AiText::check('Ака, нарх бер', $zubayr)[0]);
    }

    public function test_ty_never_goes_to_a_person_on_vy(): void
    {
        /* Sevinch, a woman with no flags: "Сев, ... глянь" went out (2026-11-24). */
        $sevinch = self::person("O'KTAMOVA SEVINCH UYG'UNOVNA", marks: ['older' => true]);

        $this->assertSame('Севинч опа', AiAddress::callName($sevinch));
        $this->assertSame([null, 'На «ты» человеку на «вы»: «глянь»'], AiText::check('Сев, и по #EGS21642 тоже глянь, статус тот же', $sevinch));
        $this->assertNull(AiText::check('Сев, ты тут? Как там с #EGS21750?', $sevinch)[0]);
        $this->assertSame('Севинч опа, и по #EGS21642 гляньте, пожалуйста', AiText::check('Сев, и по #EGS21642 гляньте, пожалуйста', $sevinch)[0]);

        $sunnatilla = new OperationUser(['name' => 'TUXTAYEV SUNNATILLA KOBILOVICH', 'language' => 'uz', 'role' => 'operator', 'respectful' => true]);
        $this->assertNull(AiText::check('Нарх бер', $sunnatilla)[0]);
        $this->assertSame('Нарх беринг, илтимос', AiText::check('Нарх беринг, илтимос', $sunnatilla)[0]);

        /* A man on «ты»: as it is. */
        $this->assertSame('Нарх бер', AiText::check('Нарх бер', self::person('JALILOV JAHONGIR TOXIR OGLI', null, 'uz'))[0]);
    }

    public function test_a_person_is_called_once_in_four_messages(): void
    {
        $zubayr = self::person("HUSANOV ZUBAYR BOBIR O'G'LI", ['uz' => 'Зуба укажоним'], 'uz');
        $rushana = self::person('SHADIYEVA RUSHANA SHAVKATOVNA', ['ru' => 'Рушана апа']);

        /* Nobody called lately: as written. */
        $this->assertSame('Бу ҳам, укажоним', AiText::check('Бу ҳам, укажоним', $zubayr, ['#EGS21100 ҳали ҳам актуал. Нарх борми?'])[0]);

        /* Called two messages ago: not now. */
        $this->assertSame('Бу ҳам', AiText::check('Бу ҳам, укажоним', $zubayr, ['Нарх борми?', 'Зуба укажоним, нарх?'])[0]);
        $this->assertSame('#EGS21876 ҳам актуал, нарх борми?', AiText::check('Зуба, #EGS21876 ҳам актуал, нарх борми?', $zubayr, ['Зуба, #EGS21100 ҳали ҳам актуал'])[0]);
        $this->assertSame('И по этим тоже статусы не меняются', AiText::check('Рушана апа, и по этим тоже статусы не меняются', $rushana, ['Рушана апа?'])[0]);

        /* A call and nothing else stays a call. */
        $this->assertSame('Рушана апа?', AiText::check('Рушана апа?', $rushana, ['Рушана апа, и эти тоже'])[0]);

        /* Four messages back is long enough. */
        $this->assertSame('Рушана апа, гляньте, пожалуйста', AiText::check('Рушана апа, гляньте, пожалуйста', $rushana, ['Статусы?', 'Как там?', 'И эти тоже', 'Рушана апа?'])[0]);

        /* "Бабуля", "Настинка" set on the card stay, once in four too. */
        $xosiyat = self::person('MAMADALIYEVA XOSIYAT KENJAYEVNA', ['ru' => 'Бабуля']);
        $this->assertSame('Бабуля, #EGS21738 тоже гляньте', AiText::check('Бабуля, #EGS21738 тоже гляньте 🙈', $xosiyat)[0]);
        $this->assertSame('#EGS21738 тоже гляньте', AiText::check('Бабуля, #EGS21738 тоже гляньте', $xosiyat, ['Бабуля, и это'])[0]);
    }

    public function test_the_same_words_do_not_go_again(): void
    {
        $jamshid = self::person('QODIROV JAMSHIDBEK SALIMJON OGLI', null, 'uz');

        $this->assertSame([null, 'Повтор недавнего: «Бу ҳам»'], AiText::check('Бу ҳам', $jamshid, ['Бу ҳам']));
        $this->assertNull(AiText::check('Буларга ҳам нарх керак #EGS21720', $jamshid, ['Нарх?', 'Буларга ҳам нарх керак #EGS21700'])[0]);
        $this->assertSame('Бу ҳам очиқ', AiText::check('Бу ҳам очиқ', $jamshid, ['Бу ҳам'])[0]);
        $this->assertNull(AiText::check('Буларга ҳам нарх керак, жигар', $jamshid, ['Нарх?', 'Буларга ҳам нарх керак'])[0]);
    }

    public function test_no_emoji_in_the_ai_text(): void
    {
        $xosiyat = self::person('MAMADALIYEVA XOSIYAT KENJAYEVNA', marks: ['older' => true]);

        $this->assertSame('Здесь тоже, пожалуйста, гляньте', AiText::check('Здесь тоже, пожалуйста, гляньте 🙈', $xosiyat)[0]);
        $this->assertSame('Хосият опа, доброе утро!', AiText::check('Хосият опа, доброе утро ☀️!', $xosiyat)[0]);
        $this->assertSame([null, 'Пустой текст'], AiText::check('🙈👍', $xosiyat));

        /* Once in a hundred it may stay, one emoji: 99 texts went before, none with one (owner, 2026-11-26). */
        $clean = array_map(static fn (int $i): string => 'Текст номер ' . $i, range(1, AiText::EMOJI_EVERY - 1));
        $this->assertSame('Вот и славно, спасибо 🙈', AiText::check('Вот и славно, спасибо 🙈🙈🙈', $xosiyat, $clean)[0]);

        $once = $clean;
        $once[50] = 'Заранее спасибо 🙈';
        $this->assertSame('Вот и славно, спасибо', AiText::check('Вот и славно, спасибо 🙈', $xosiyat, $once)[0]);
        $this->assertSame('Вот и славно, спасибо', AiText::check('Вот и славно, спасибо 🙈', $xosiyat, array_slice($clean, 0, 98))[0]);
    }

    public function test_crm_is_called_zanjeer(): void
    {
        $anna = self::person('PETROV IVAN SERGEEVICH');
        $oybek = self::person("TO'LAGANOV OYBEK SHOKIRJON O'G'LI", null, 'uz');

        $this->assertSame('Статус обновите в Занджире, пожалуйста', AiText::check('Статус обновите в CRM, пожалуйста', $anna)[0]);
        $this->assertSame('Статус Занджир показывает старый', AiText::check('Статус CRM показывает старый', $anna)[0]);
        $this->assertSame('Занджирда статусни ўзгартир', AiText::check('CRMда статусни ўзгартир', $oybek)[0]);
    }

    public function test_request_numbers_stay_as_in_the_crm(): void
    {
        $farhod = self::person('XASANOV FARXOD TAXIROVICH', ['uz' => 'Фара'], 'uz');

        [$text] = AiText::check('#ЭГС21839 ва #TLS05456 ҳам кўр', $farhod);
        $this->assertSame('#EGS21839 ва #TLS05456 ҳам кўр', $text);
    }

    public function test_a_text_ending_in_r_is_not_broken(): void
    {
        $person = self::person('JALILOV JAHONGIR TOXIR OGLI', ['uz' => 'Жигар'], 'uz');

        $this->assertSame(['Тез топ жигар', null], AiText::check('«Тез топ жигар»', $person));
        $this->assertSame(['Тамом, жигар. Текширвор', null], AiText::check('Тамом, жигар. Текширвор', $person));
    }

    public function test_the_set_address_stays(): void
    {
        $farhod = self::person('XASANOV FARXOD TAXIROVICH', ['uz' => 'Фара'], 'uz');

        $this->assertSame('Фара, нарх қани?', AiText::withoutName('Фара, нарх қани?', $farhod));

        $farhodNoAddress = self::person('XASANOV FARXOD TAXIROVICH', null, 'uz');
        $this->assertSame('Тамом, раҳмат', AiText::withoutName('Тамом, раҳмат', $farhodNoAddress));
        $this->assertSame('Нарх бервор', AiText::withoutName('Фара, нарх бервор', $farhodNoAddress));

        $oybek = self::person("TO'LAGANOV OYBEK SHOKIRJON O'G'LI", null, 'uz');
        $this->assertSame('Нарх топилдими?', AiText::withoutName('Ойбек ака, нарх топилдими?', $oybek));
    }
}
