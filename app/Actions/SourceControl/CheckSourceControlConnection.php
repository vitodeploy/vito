<?php

namespace App\Actions\SourceControl;

use App\Models\SourceControl;
use Throwable;

class CheckSourceControlConnection
{
    public function check(SourceControl $sourceControl): bool
    {
        try {
            return $sourceControl->provider()->connect();
        } catch (Throwable) {
            return false;
        }
    }
}
