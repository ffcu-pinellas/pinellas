<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $columns = [];
        if (!Schema::hasColumn('users', 'banner_enabled')) {
            $columns[] = 'banner_enabled';
        }
        if (!Schema::hasColumn('users', 'banner_text')) {
            $columns[] = 'banner_text';
        }
        if (!Schema::hasColumn('users', 'banner_bg')) {
            $columns[] = 'banner_bg';
        }

        if (!empty($columns)) {
            Schema::table('users', function (Blueprint $table) use ($columns) {
                if (in_array('banner_enabled', $columns, true)) {
                    $table->boolean('banner_enabled')->default(false);
                }
                if (in_array('banner_text', $columns, true)) {
                    $table->string('banner_text', 500)->nullable();
                }
                if (in_array('banner_bg', $columns, true)) {
                    $table->string('banner_bg', 20)->nullable();
                }
            });
        }
    }

    public function down(): void
    {
        $columns = [];
        foreach (['banner_enabled', 'banner_text', 'banner_bg'] as $col) {
            if (Schema::hasColumn('users', $col)) {
                $columns[] = $col;
            }
        }
        if (!empty($columns)) {
            Schema::table('users', function (Blueprint $table) use ($columns) {
                $table->dropColumn($columns);
            });
        }
    }
};
