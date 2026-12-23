<?php

namespace App\Actions\SourceControl;

use App\Models\SourceControl;
use Exception;

class CheckSourceControlConnection
{
    public function check(SourceControl $sourceControl): bool
    {
        try {
            return $sourceControl->provider()->connect();
        } catch (Exception) {
            return false;
        }
    }
}
