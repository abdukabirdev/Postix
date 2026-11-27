<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Application\Telegram\Ai\AiAddress;
use App\Application\Telegram\Ai\AiExamples;
use App\Application\Telegram\Ai\AiPrompts;
use App\Application\Telegram\Ai\AiText;
use App\Application\Telegram\Services\OwnMessages;
use App\Models\Telegram\OperationUser;
use Tests\TestCase;

/**
 * What the prod journal of 2026-11-20..27 showed the AI doing wrong, and
 * the owner's rules of 2026-11-27.
 */
final class AiSlipsTest extends TestCase
{
    private static function person(string $name, string $language = 'uz', array $more = []): OperationUser
    {
        return new OperationUser(['name' => $name, 'language' => $language, 'role' => 'operation', ...$more]);
    }

    public function test_uzbek_never_goes_to_a_russian_speaker(): void
    {
        $umida = self::person('RAJABOVA UMIDA AKROM QIZI', 'ru', ['role' => 'sales']);

        $this->assertNotNull(AiText::check('Нима гап?', $umida)[1]);
        $this->assertNotNull(AiText::check('Буларга ҳам статус керак', $umida)[1]);
        $this->assertNull(AiText::check('Как там?', $umida)[1]);
    }

    public function test_the_slips_of_the_journal_are_caught(): void
    {
        $afzal = self::person("PULATOV AFZAL AHMADJON O'G'LI");

        /* Another script and an invisible mark. */
        $this->assertNotNull(AiText::check('Элнора опа, #EGS21900 га ҳам нарх кераک', $afzal)[1]);
        $this->assertNotNull(AiText::check("Хилола опа, қаради\u{034F}нгизми?", $afzal)[1]);

        /* Bookish, the reminder word, a cut word, a wrong case. */
        $this->assertNotNull(AiText::check('Нарх бўйича яна бир эслатма', $afzal)[1]);
        $this->assertNotNull(AiText::check('Бу запрос ҳам кўриб чиқилсин', $afzal)[1]);
        $this->assertNotNull(AiText::check('Бу сўровларга ҳам нарх кери', $afzal)[1]);
        $this->assertNotNull(AiText::check('Бу #EGS21800 ҳам нарх керак', $afzal)[1]);
        $this->assertNotNull(AiText::check('Буларга ҳам кўриб чиқинг', $afzal)[1]);

        /* Mended: "сўров" is "запрос", a "сиз" stuck on as a name goes. */
        $this->assertSame('Бу запросга ҳам нарх керак', AiText::check('Бу сўровга ҳам нарх керак', $afzal)[0]);
        $this->assertSame('Буларга ҳам нарх керак.', AiText::check('Буларга ҳам нарх керак, сиз.', $afzal)[0]);

        /* His own manner passes. */
        $this->assertSame('Нарх бериб юбор', AiText::check('Нарх бериб юбор', $afzal)[0]);
        $this->assertSame('Буларга ҳам нарх керак', AiText::check('Буларга ҳам нарх керак', $afzal)[0]);
    }

    public function test_the_younger_are_on_ty_without_opa(): void
    {
        $umida = self::person('RAJABOVA UMIDA AKROM QIZI', 'ru', ['younger' => true, 'older' => true, 'respectful' => true]);

        $this->assertTrue(AiAddress::younger($umida));
        $this->assertFalse(AiAddress::older($umida));
        $this->assertFalse(AiAddress::respectful($umida));

        /* «Ты» is not refused to her. */
        $this->assertSame('Глянь статус по #EGS21979', AiText::check('Глянь статус по #EGS21979', $umida)[0]);
    }

    public function test_a_few_phrases_of_the_persons_language_and_tone_not_the_whole_pool(): void
    {
        config()->set('ai.prompts.examples', implode("\n", [
            '# a comment line',
            '[uz ты comment] Нарх бериб юбор',
            '[uz ты comment] Борми машина?',
            '[uz ты nudge] Ишдамисан?',
            '[uz вы comment] Нарх бериб юборинг',
            '[ru вы comment] Поменяйте статус, пожалуйста',
            '[ru ты comment] Статус поменяй',
        ]));

        $examples = new AiExamples(app(AiPrompts::class));

        $afzal = self::person("PULATOV AFZAL AHMADJON O'G'LI");
        $block = $examples->for($afzal, 'comment');

        $this->assertStringContainsString('Нарх бериб юбор', $block);
        $this->assertStringContainsString('Ишдамисан?', $block);
        $this->assertStringNotContainsString('юборинг', $block);
        $this->assertStringNotContainsString('Поменяйте', $block);
        $this->assertStringNotContainsString('a comment line', $block);

        /* A Russian speaker on «вы»: only Russian on «вы». */
        $anna = self::person('BELYAKOVA ANNA VLADIMIROVNA', 'ru', ['role' => 'sales']);
        $block = $examples->for($anna, 'nudge');

        $this->assertStringContainsString('Поменяйте статус', $block);
        $this->assertStringNotContainsString('Нарх', $block);
        $this->assertStringNotContainsString('Статус поменяй', $block);
    }

    public function test_the_system_texts_are_never_the_owners(): void
    {
        $this->assertTrue(OwnMessages::systemText("📨 Копия отчёта из группы\nВодитель: X"));
        $this->assertTrue(OwnMessages::systemText('🆘 Повторное напоминание №10 по запросу #EGS21979'));
        $this->assertTrue(OwnMessages::systemText('⚠️ Напоминание по запросу #EGS21755'));
        $this->assertFalse(OwnMessages::systemText('Уми'));
        $this->assertFalse(OwnMessages::systemText(''));
    }
}
