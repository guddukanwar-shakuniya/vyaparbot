<?php

namespace App\Providers;

use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Facades\Config;
use App\Models\SmtpServerSetting;
use Illuminate\Support\Facades\Schema;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     *
     * @return void
     */
    public function register()
    {
        //
    }

    /**
     * Bootstrap any application services.
     *
     * @return void
     */
    public function boot()
    {
        try {
            if (Schema::hasTable('smtp_server_settings')) {
                $smtpSettings = SmtpServerSetting::first();
                if ($smtpSettings) {
                    Config::set('mail.mailers.smtp.host', $smtpSettings->smtp_host);
                    Config::set('mail.mailers.smtp.port', $smtpSettings->smtp_port);
                    Config::set('mail.mailers.smtp.username', $smtpSettings->username);
                    Config::set('mail.mailers.smtp.password', $smtpSettings->smtp_password);
                    Config::set('mail.mailers.smtp.encryption', $smtpSettings->smtp_encryption);
                    Config::set('mail.from.address', $smtpSettings->smtp_email);
                    Config::set('mail.from.name', env('APP_NAME', 'VyaparBot'));
                }
            }
        } catch (\Exception $e) {
            // Fallback to .env settings if database connection fails or table doesn't exist yet
            // This is handled automatically by Laravel's config/mail.php using env() calls
        }
    }
}