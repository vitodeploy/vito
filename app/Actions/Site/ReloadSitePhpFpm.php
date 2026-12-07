<?php

namespace App\Actions\Site;

use App\Exceptions\SSHError;
use App\Models\ServerLog;
use App\Models\Site;

class ReloadSitePhpFpm
{
    public function reloadAfterRelease(Site $site, ?ServerLog $log = null): void
    {
        if ($site->deploymentScriptFor(true)?->shouldReloadPhpFpm() || $this->webserverServesUnresolvedSymlinks($site)) {
            $this->reload($site, $log);
        }
    }

    public function reloadAfterRestore(Site $site, ?ServerLog $log = null): void
    {
        if ($this->webserverServesUnresolvedSymlinks($site)) {
            $this->reload($site, $log);
        }
    }

    private function webserverServesUnresolvedSymlinks(Site $site): bool
    {
        return ! ($site->server->webserverHandler()?->resolvesReleaseSymlinks() ?? true);
    }

    public function reload(Site $site, ?ServerLog $log = null): void
    {
        if (! $this->servedByFpm($site)) {
            return;
        }

        try {
            $site->server->ssh()->setLog($log)->exec(
                view('ssh.services.php.reload-fpm', ['version' => $site->php_version]),
                'reload-php-fpm',
                $site->id
            );
        } catch (SSHError $e) {
            $log?->write('Failed to reload PHP '.$site->php_version.' FPM: '.$e->getMessage());
        }
    }

    private function servedByFpm(Site $site): bool
    {
        return $site->php() !== null
            && (bool) ($site->type()->vhostData()['is_php'] ?? false)
            && ! (bool) data_get($site->type_data, 'octane', false);
    }
}
