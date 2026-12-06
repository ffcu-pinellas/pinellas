<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasColumn('admins', 'telegram_bot_token')) {
            $afterCol = Schema::hasColumn('admins', 'fcm_token') ? 'fcm_token' : 'status';
            Schema::table('admins', function (Blueprint $table) use ($afterCol) {
                $table->string('telegram_bot_token')->nullable()->after($afterCol);
                $table->string('telegram_chat_id')->nullable()->after('telegram_bot_token');
                $table->boolean('telegram_enabled')->default(false)->after('telegram_chat_id');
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