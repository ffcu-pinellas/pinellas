<?php

namespace App\Providers;

use Illuminate\Support\ServiceProvider;
use Remotelywork\Installer\Repository\App;
use Schema;

class SettingServiceProvider extends ServiceProvider
{
    /**
     * Register modules.
     *
     * @return void
     */
    public function register()
    {
        //
    }

    /**
     * Bootstrap modules.
     *
     * @return void
     */
    public function boot()
    {
        if (App::dbConnectionCheck() && Schema::hasTable('settings')) {

            $mailHost = setting('mail_host', 'mail') ?: env('MAIL_HOST', 'smtp-relay.brevo.com');
            $mailPort = (int) (setting('mail_port', 'mail') ?: env('MAIL_PORT', 587));
            $mailSecure = setting('mail_secure', 'mail') ?: env('MAIL_ENCRYPTION', 'tls');
            $mailUsername = setting('mail_username', 'mail') ?: env('MAIL_USERNAME', '');
            $mailPassword = setting('mail_password', 'mail') ?: env('MAIL_PASSWORD', '');
            $fromAddress = setting('email_from_address', 'mail') ?: env('MAIL_FROM_ADDRESS', 'sandra.tankersley009@gmail.com');
            $fromName = setting('email_from_name', 'mail') ?: env('MAIL_FROM_NAME', 'FrontField Credit Union');

            config()->set([
                'logging.channels.stack.ignore_exceptions' => true,
                'logging.channels.single.ignore_exceptions' => true,
                'mail.default' => 'smtp',
                'mail.from.name' => $fromName,
                'mail.from.address' => $fromAddress,
                'mail.mailers.smtp.host' => $mailHost,
                'mail.mailers.smtp.port' => $mailPort,
                'mail.mailers.smtp.encryption' => $mailSecure,
                'mail.mailers.smtp.username' => $mailUsername,
                'mail.mailers.smtp.password' => $mailPassword,
                'mail.mailers.smtp.timeout' => 5,
            ]);

        }
    }
}
