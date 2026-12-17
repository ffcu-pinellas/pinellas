<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     *
     * @return void
     */
    public function up()
    {
        $appUrl = config('app.url') ?? 'https://frontfieldcu.pro';
        $host = parse_url($appUrl, PHP_URL_HOST);
        if (!$host) {
            $host = 'frontfieldcu.pro';
        }
        // Normalize host by removing leading www. if present so replacements behave consistently
        $host = preg_replace('/^www\./i', '', $host);

        if (preg_match('/hostingersite\.com$/i', $host)) {
            return;
        }

        $oldDomains = ['FrontFieldcu.com', 'frontfieldcu.pro'];

        // Helper to replace all old domains with new host
        $replaceDomains = function ($text) use ($host, $oldDomains) {
            if (empty($text)) return $text;
            foreach ($oldDomains as $domain) {
                $text = str_ireplace($domain, $host, $text);
            }
            return $text;
        };

        $tables = [
            'settings' => ['val', 'value'],
            'email_templates' => ['template', 'email_sent_from', 'message_body', 'title', 'subject', 'salutation', 'footer_body', 'bottom_body', 'button_link', 'short_codes'],
            'push_notification_templates' => ['message_body', 'title'],
            'document_templates' => ['template', 'email_from_address', 'content', 'email_subject', 'email_salutation', 'email_content', 'description'],
            'notifications' => ['click_url'],
        ];

        foreach ($tables as $table => $columns) {
            if (!Schema::hasTable($table)) {
                continue;
            }

            $available = array_values(array_intersect($columns, Schema::getColumnListing($table)));
            if (empty($available)) {
                continue;
            }

            DB::table($table)->orderBy('id')->chunkById(500, function ($rows) use ($table, $available, $replaceDomains) {
                foreach ($rows as $row) {
                    $update = [];
                    foreach ($available as $column) {
                        if (!property_exists($row, $column)) {
                            continue;
                        }
                        $newValue = $replaceDomains($row->{$column});
                        if ($newValue !== $row->{$column}) {
                            $update[$column] = $newValue;
                        }
                    }
                    if (!empty($update)) {
                        DB::table($table)->where('id', $row->id)->update($update);
                    }
                }
            });
        }
    }

    /**
     * Reverse the migrations.
     *
     * @return void
     */
    public function down()
    {
        // Downgrading is not required for cleanup migration
    }
};
