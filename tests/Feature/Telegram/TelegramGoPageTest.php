<?php

declare(strict_types=1);

namespace Tests\Feature\Telegram;

use App\Application\Telegram\Services\SenderBotLinks;
use Tests\TestCase;

/** The page the sender bot's buttons open: who it is and a button to Telegram. */
final class TelegramGoPageTest extends TestCase
{
    public function test_links_go_through_our_site(): void
    {
        $this->assertSame('https://postixai.uz/t/egs_channel?k=c', SenderBotLinks::site('https://t.me/egs_channel', 'c'));
        $this->assertSame('https://postixai.uz/t/our_bot?k=p&start=p12', SenderBotLinks::site('https://t.me/our_bot?start=p12', 'p'));
        $this->assertSame('https://postixai.uz/t/our_bot?k=b&start=', SenderBotLinks::site('https://t.me/our_bot?start', 'b'));
        $this->assertSame('tg://user?id=5', SenderBotLinks::site('tg://user?id=5', 'a'), 'no t.me name: as it is');
        $this->assertSame('https://example.com/x', SenderBotLinks::site('https://example.com/x', 'a'));
    }

    public function test_the_page_shows_who_and_opens_telegram(): void
    {
        $this->get('/t/egs_channel?k=c')
            ->assertOk()
            ->assertSee('@egs_channel')
            ->assertSee('Boshqa yuklar')
            ->assertSee('href="https://t.me/egs_channel"', false);

        $this->get('/t/our_bot?k=p&start=p12')->assertOk()->assertSee('href="https://t.me/our_bot?start=p12"', false);
        $this->get('/t/our_bot?k=b&start=')->assertOk()->assertSee('href="https://t.me/our_bot?start"', false);
    }

    public function test_only_telegram_names_and_safe_start_values(): void
    {
        $this->get('/t/ab')->assertNotFound();
        $this->get('/t/our_bot?start=' . urlencode('"><script>'))->assertOk()->assertSee('href="https://t.me/our_bot"', false);
    }
}
