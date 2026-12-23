<?php

namespace App\Actions\SiteStats;

use App\Models\Site;
use App\Services\Webserver\Webserver;
use Exception;

class RenderSiteStatsConf
{
    /**
     * @throws Exception
     */
    public function render(Site $site, ?Webserver $webserver = null, ?int $retentionMonths = null): string
    {
        $domain = $this->safeDomain($site);
        $log = ($webserver ?? $site->server->webserverHandler())?->siteAccessLog($domain) ?? throw new Exception('The webserver does not provide site access logs.');
        $retention = $retentionMonths ?? (int) ($site->server->service('log_analysis')?->type_data['data_retention'] ?? 12);

        $vars = [
            'SITE_ID' => (string) $site->id,
            'DOMAIN' => $domain,
            'LOG_FORMAT' => $log['format'],
            'LIVE_LOG' => $log['path'],
            'LOG_GLOB' => $log['glob'],
            'RETENTION_MONTHS' => (string) $retention,
            'SSH_USER' => $this->safeSshUser($site),
        ];

        $lines = [];
        foreach ($vars as $key => $value) {
            $lines[] = $key.'='.escapeshellarg($value);
        }

        return implode("\n", $lines)."\n";
    }

    private function safeDomain(Site $site): string
    {
        $domain = (string) $site->domain;

        if (! preg_match('/^[A-Za-z0-9.\-]+$/', $domain)) {
            throw new Exception('Unsafe site domain for stats processing.');
        }

        return $domain;
    }

    private function safeSshUser(Site $site): string
    {
        $user = (string) $site->server->getSshUser();

        if (! preg_match('/^[A-Za-z0-9_.\-]+$/', $user)) {
            throw new Exception('Unsafe SSH user for stats processing.');
        }

        return $user;
    }
}
