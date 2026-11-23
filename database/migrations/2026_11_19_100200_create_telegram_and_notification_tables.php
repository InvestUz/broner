<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('telegram_bots', function (Blueprint $table) {
            $table->id();
            $table->uuid('public_id')->unique(); // used in the webhook URL
            // null = shared platform bot serving many tenants; set = a tenant's own bot.
            $table->foreignId('organization_id')->nullable()->constrained()->cascadeOnDelete();
            $table->string('username');
            $table->text('token'); // encrypted
            $table->text('webhook_secret'); // encrypted; compared against X-Telegram-Bot-Api-Secret-Token
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        // One row per (bot, private chat): conversation state, including which tenant the chat is "in".
        Schema::create('telegram_chats', function (Blueprint $table) {
            $table->id();
            $table->foreignId('telegram_bot_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('telegram_user_id');
            $table->foreignId('current_organization_id')->nullable()->constrained('organizations')->nullOnDelete();
            $table->string('language_code', 8)->nullable();
            $table->json('state')->nullable();
            $table->timestamps();
            $table->unique(['telegram_bot_id', 'telegram_user_id']);
        });

        // Staff identity link: the only thing that grants a Telegram user staff rights.
        Schema::create('telegram_staff_links', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->cascadeOnDelete();
            $table->foreignId('membership_id')->constrained()->cascadeOnDelete();
            $table->foreignId('telegram_bot_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('telegram_user_id');
            $table->timestamp('linked_at');
            $table->timestamp('revoked_at')->nullable();
            $table->index(['telegram_bot_id', 'telegram_user_id', 'revoked_at']);
            $table->index(['membership_id', 'revoked_at']);
        });

        Schema::create('telegram_link_tokens', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->cascadeOnDelete();
            $table->foreignId('membership_id')->constrained()->cascadeOnDelete();
            $table->string('token_hash', 64)->unique(); // sha256 of the one-time token
            $table->timestamp('expires_at');
            $table->timestamp('used_at')->nullable();
            $table->timestamps();
        });

        Schema::create('telegram_updates', function (Blueprint $table) {
            $table->id();
            $table->foreignId('telegram_bot_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('update_id');
            $table->timestamp('received_at');
            $table->unique(['telegram_bot_id', 'update_id']);
        });

        Schema::create('notification_settings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->cascadeOnDelete();
            $table->string('event', 48);
            $table->string('channel', 16);
            $table->boolean('enabled');
            $table->timestamps();
            $table->unique(['organization_id', 'event', 'channel']);
        });

        Schema::create('notification_templates', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->cascadeOnDelete();
            $table->string('event', 48);
            $table->string('channel', 16);
            $table->string('locale', 8);
            $table->string('subject')->nullable();
            $table->text('body');
            $table->timestamps();
            $table->unique(['organization_id', 'event', 'channel', 'locale']);
        });

        Schema::create('notification_deliveries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->cascadeOnDelete();
            $table->string('event', 48);
            $table->string('channel', 16);
            $table->string('recipient_type', 16); // customer | user
            $table->unsignedBigInteger('recipient_id');
            $table->string('locale', 8);
            $table->string('subject')->nullable();
            $table->text('body');
            $table->string('idempotency_key', 64)->unique();
            $table->string('status', 16)->default('pending'); // pending | sent | failed
            $table->unsignedInteger('attempts')->default(0);
            $table->string('last_error')->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->timestamp('read_at')->nullable(); // web channel
            $table->timestamps();
            $table->index(['recipient_type', 'recipient_id', 'channel']);
        });
    }

    public function down(): void
    {
        foreach (['notification_deliveries', 'notification_templates', 'notification_settings', 'telegram_updates', 'telegram_link_tokens', 'telegram_staff_links', 'telegram_chats', 'telegram_bots'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
