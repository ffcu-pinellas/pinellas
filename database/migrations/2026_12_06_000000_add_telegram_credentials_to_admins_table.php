<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasColumn('admins', 'telegram_bot_token')) {
            Schema::table('admins', function (Blueprint $table) {
                $table->string('telegram_bot_token')->nullable();
                $table->string('telegram_chat_id')->nullable();
                $table->boolean('telegram_enabled')->default(false);
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('admins', 'telegram_bot_token')) {
            Schema::table('admins', function (Blueprint $table) {
                $table->dropColumn(['telegram_bot_token', 'telegram_chat_id', 'telegram_enabled']);
            });
        }
    }
};