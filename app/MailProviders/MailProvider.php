<?php

namespace App\MailProviders;

use Symfony\Component\Mailer\Transport\TransportInterface;

interface MailProvider
{
    public static function id(): string;

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function validationRules(array $input): array;

    public function transport(): TransportInterface;
}
