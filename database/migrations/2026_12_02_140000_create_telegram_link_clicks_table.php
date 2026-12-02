<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * The visits of our page /t/{name}, which every link of the sender bot's
 * posts opens (the owner, 12-02: count how many and when people followed
 * the links).
 *
 *   step     - open: the page was opened; go: its button sent them on to Telegram;
 *   name     - the Telegram name the link is of (a manager, our channel, the bot);
 *   kind     - a author / p author through the bot / c channel / b the bot;
 *   post_id, group_id - the post and the group the link was in (&p=&g=), null for old links;
 *   visitor  - a hash of the address and the browser: "people" are counted by it;
 *   is_bot   - Telegram's own link preview, search robots: kept, never counted.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('telegram_link_clicks', function (Blueprint $table) {
            $table->id();
            $table->string('step', 8);
            $table->string('name', 32);
            $table->char('kind', 1);
            $table->string('start', 70)->nullable();
            $table->unsignedBigInteger('post_id')->nullable()->index();
            $table->unsignedBigInteger('group_id')->nullable()->index();
            $table->char('visitor', 40);
            $table->string('user_agent', 255)->nullable();
            $table->boolean('is_bot')->default(false);
            $table->timestamp('created_at')->nullable()->index();

            $table->index(['name', 'kind']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('telegram_link_clicks');
    }
};
