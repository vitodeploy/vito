<?php

namespace App\Helpers;

use phpseclib3\Exception\UnableToConnectException;
use phpseclib3\Net\SFTP as PhpseclibSFTP;
use Throwable;

class SFTP
{
    public function connect(string $host, int $port, string $username, string $password): bool
    {
        try {
            $sftp = new PhpseclibSFTP(str_contains($host, ':') ? '['.trim($host, '[]').']' : $host, $port);

            return $sftp->login($username, $password);
        } catch (UnableToConnectException $e) {
            throw $e;
        } catch (Throwable) {
            return false;
        }
    }
}
