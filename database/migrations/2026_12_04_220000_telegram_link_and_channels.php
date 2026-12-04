<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Telegram account link for each user, and an on/off switch for Telegram messages. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('telegram_chat_id', 32)->nullable()->unique();
            $table->string('telegram_username', 64)->nullable();
            $table->timestamp('telegram_linked_at')->nullable();
            $table->string('telegram_link_code', 64)->nullable()->index(); // SHA-256 of the one-time code
            $table->timestamp('telegram_link_expires_at')->nullable();
        });

        Schema::table('user_preferences', function (Blueprint $table) {
            $table->boolean('telegram_notifications')->default(true);
        });
    }

    public function down(): void
    {
        Schema::table('user_preferences', function (Blueprint $table) {
            $table->dropColumn('telegram_notifications');
        });

        Schema::table('users', function (Blueprint $table) {
            $table->dropUnique(['telegram_chat_id']);
            $table->dropIndex(['telegram_link_code']);
            $table->dropColumn(['telegram_chat_id', 'telegram_username', 'telegram_linked_at', 'telegram_link_code', 'telegram_link_expires_at']);
        });
    }
};
