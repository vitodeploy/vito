<?php

namespace App\Actions\SourceControl;

use App\Exceptions\AddressNotAllowed;
use App\Models\SourceControl;
use Exception;

class CheckSourceControlConnection
{
    public function check(SourceControl $sourceControl): bool
    {
        try {
            return $sourceControl->provider()->connect();
        } catch (AddressNotAllowed $e) {
            throw $e;
        } catch (Exception) {
            return false;
        }
    }
}
