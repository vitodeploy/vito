<?php

namespace App\Actions\Site;

use App\Exceptions\SSHError;
use App\Models\ServerLog;
use App\Models\Site;

class ReloadPhpAfterRelease
{
    public function handle(Site $site, ?ServerLog $log = null): void
    {
        $unit = $site->php()?->handler()->unit();
        $webserver = $site->server->webserverHandler();

        if (! $unit || ! $webserver || $webserver->resolvesReleaseSymlinks()) {
            return;
        }

        try {
            $site->server->ssh()->exec(view('ssh.services.php.reload-after-release', [
                'unit' => $unit,
                'config' => '/etc/php/'.$site->php_version.'/fpm/php-fpm.conf',
            ]), 'reload-php-after-release', $site->id);
        } catch (SSHError $e) {
            report($e);
            $log?->write('PHP-FPM reload after release failed: '.$e->getMessage());
        }
    }
}
