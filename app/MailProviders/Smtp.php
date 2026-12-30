<?php

namespace App\MailProviders;

use InvalidArgumentException;
use Symfony\Component\Mailer\Transport\TransportInterface;

class Smtp extends AbstractMailProvider
{
    public const string MAIL_MANAGER = 'vito.mail-manager';

    public static function id(): string
    {
        return 'smtp';
    }

    /**
     * @throws InvalidArgumentException
     */
    public function transport(): TransportInterface
    {
        $mailer = config('mail.environment');

        if (! is_string($mailer) || ! $mailer || $mailer === 'vito' || (config('mail.mailers')[$mailer]['transport'] ?? null) === 'vito') {
            throw new InvalidArgumentException("MAIL_MAILER must name a mailer other than [vito], [{$mailer}] given.");
        }

        return app(self::MAIL_MANAGER)->driver($mailer)->getSymfonyTransport();
    }
}
