<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * What Shohruh sent to a person by hand (OwnerTakeover told it from ours):
 * his text, or a voice / round video with the file kept so the panel can
 * play it and someone can write down what he said. The weekly look at how
 * he talks reads this table.
 *
 * kind:   text | voice | video_note | photo | sticker | gif | video | file | other
 * source: auto (caught from Telegram) | manual (added on the panel)
 * file:   path under storage/app of the voice or round video
 * transcript: what the voice says, written on the panel
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('telegram_owner_messages', function (Blueprint $table) {
            $table->id();

            $table->foreignId('operation_user_id')
                ->nullable()
                ->constrained('operation_users')
                ->nullOnDelete();
            /* The listener that holds the account; null = Driver Check. */
            $table->string('listener_key', 64)->nullable();
            $table->bigInteger('chat_id')->nullable();
            $table->bigInteger('message_id')->nullable();
            $table->bigInteger('reply_to_message_id')->nullable();

            $table->string('kind', 16)->index();
            $table->string('source', 8)->default('auto');
            $table->text('text')->nullable();
            $table->unsignedInteger('seconds')->nullable();
            $table->string('file')->nullable();
            $table->string('link', 500)->nullable();

            $table->text('transcript')->nullable();
            $table->timestamp('transcribed_at')->nullable();

            $table->timestamp('sent_at')->index();
            $table->timestamps();

            $table->unique(['chat_id', 'message_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('telegram_owner_messages');
    }
};
