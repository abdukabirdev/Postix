<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Private messages to the admins of groups (advertising offers), written by
 * a listener switched on for "outreach" and queued by the developer through
 * POST /api/telegram/outreach/messages (OutreachController).
 *
 * One row is one message to one person. `kind` first = the first message of
 * a campaign to that person (counts against the daily limit of new people),
 * followup = a later message in a talk that is already going.
 *
 * `groups` - the groups the offer is about: [{id, title, username, members}].
 * `source` - where the contact was found: admin | creator | about | pinned | other.
 *
 * status: pending | sending | sent | failed | cancelled. The person's answer
 * (replied_at, last_reply_*) is written by the listener when it comes.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('telegram_outreach_messages', function (Blueprint $table) {
            $table->id();

            $table->unsignedBigInteger('telegram_account_id');
            $table->string('campaign', 64);
            $table->string('kind', 16)->default('first');

            $table->bigInteger('target_user_id')->nullable();
            $table->string('target_username', 64)->nullable();
            $table->string('target_name', 255)->nullable();
            $table->string('source', 16)->nullable();

            $table->json('groups')->nullable();
            $table->text('text');
            $table->string('note', 500)->nullable();

            $table->string('status', 16)->default('pending');
            $table->unsignedTinyInteger('attempts')->default(0);
            $table->string('error', 500)->nullable();
            $table->bigInteger('telegram_message_id')->nullable();
            $table->timestamp('sent_at')->nullable();

            $table->timestamp('replied_at')->nullable();
            $table->timestamp('last_reply_at')->nullable();
            $table->text('last_reply_text')->nullable();
            $table->unsignedInteger('replies')->default(0);

            $table->timestamps();

            $table->index(['telegram_account_id', 'status']);
            $table->index(['campaign', 'target_user_id']);
            $table->index(['campaign', 'target_username']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('telegram_outreach_messages');
    }
};
