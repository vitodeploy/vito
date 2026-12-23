<?php

namespace App\SourceControlProviders;

interface HasSshHostname extends SourceControlProvider
{
    public function getSshHostname(): string;
}
