<?php

namespace App\Listeners;

use App\Events\SiteCreatedEvent;
use App\Jobs\Site\WriteSiteStatsConfJob;

class HandleSiteCreatedStats
{
    public function handle(SiteCreatedEvent $event): void
    {
        $site = $event->site;
        if ($site->server->service('log_analysis') && $site->server->webserverHandler()?->siteAccessLog($site->domain) !== null) {
            dispatch(new WriteSiteStatsConfJob($site));
        }
    }
}
