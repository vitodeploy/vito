<?php

namespace App\MailProviders;

use App\Models\MailProvider as MailProviderModel;

abstract class AbstractMailProvider implements MailProvider
{
    public function __construct(protected MailProviderModel $mailProvider) {}

    public function validationRules(array $input): array
    {
        return [];
    }
}
