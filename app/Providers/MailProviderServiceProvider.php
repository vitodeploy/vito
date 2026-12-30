<?php

namespace App\Providers;

use App\MailProviders\Smtp;
use App\Models\MailProvider;
use App\Plugins\RegisterMailProvider;
use Illuminate\Mail\MailManager;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\ServiceProvider;
use Symfony\Component\Mailer\Transport\TransportInterface;

class MailProviderServiceProvider extends ServiceProvider
{
    public function register(): void {}

    public function boot(): void
    {
        config(['mail-provider.providers' => []]);

        RegisterMailProvider::make(Smtp::id())
            ->label('SMTP')
            ->handler(Smtp::class)
            ->register();

        $this->callAfterResolving('mail.manager', function (MailManager $manager): void {
            $this->app->instance(Smtp::MAIL_MANAGER, $manager);
            $manager->extend('vito', fn (): TransportInterface => $this->transport());
        });
    }

    private function transport(): TransportInterface
    {
        $active = MailProvider::active();

        if ($active && ! $active->hasProviderHandler()) {
            Log::warning("Mail provider '{$active->provider}' is not available, sending through SMTP instead.");
        }

        return MailProvider::current()->provider()->transport();
    }
}
