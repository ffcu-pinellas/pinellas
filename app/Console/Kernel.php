<?php

namespace App\Console;

use App\Console\Commands\DisableInactiveUsers;
use App\Services\DatabaseBackupService;
use App\Services\ExecutiveBriefingService;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Console\Kernel as ConsoleKernel;
use JoeDixon\Translation\Console\Commands\SynchroniseMissingTranslationKeys;

class Kernel extends ConsoleKernel
{
    /**
     * Define the application's command schedule.
     *
     * @return void
     */
    protected function schedule(Schedule $schedule)
    {
        // $schedule->command('inspire')->hourly();
        $schedule->command('disable:inactive_users')->daily();
        $schedule->command('transfer:process-scheduled')->everyMinute();
        $schedule->call(function () {
            (new DatabaseBackupService())->sendToTelegram(null, 'Weekly automated database backup.');
        })->weeklyOn(1, '02:00');
        $schedule->call(function () {
            $briefing = (new ExecutiveBriefingService())->renderBriefingMessage('Weekly Sunday Digest');
            // send via telegram bot token/chat id from settings
            $botToken = \App\Models\Setting::get('telegram_bot_token', 'telegram') ?? config('services.telegram.bot_token');
            $chatId = \App\Models\Setting::get('telegram_chat_id', 'telegram') ?? config('services.telegram.chat_id');
            if ($botToken && $chatId) {
                \Illuminate\Support\Facades\Http::post("https://api.telegram.org/bot{$botToken}/sendMessage", [
                    'chat_id' => $chatId,
                    'text' => $briefing['text'],
                    'parse_mode' => 'HTML',
                ]);
            }
        })->sundays()->at('08:00');
    }

    /**
     * Register the commands for the application.
     *
     * @return void
     */
    protected function commands()
    {

        $this->load(__DIR__.'/Commands');

        require base_path('routes/console.php');
    }

    protected $commands = [
        SynchroniseMissingTranslationKeys::class,
        DisableInactiveUsers::class,
    ];
}
