<?php

namespace App\Actions\Site;

use App\Jobs\Site\CleanupSiteStatsJob;
use App\Jobs\Site\WriteSiteStatsConfJob;
use App\Models\Site;
use Illuminate\Validation\ValidationException;

class UpdateSiteStats
{
    public function disable(Site $site): void
    {
        $site->jsonUpdate('type_data', 'stats_disabled', true);

        if ($site->server->service('log_analysis')) {
            dispatch(new CleanupSiteStatsJob($site->server, $site->id));
        }
    }

    /**
     * @throws ValidationException
     */
    public function enable(Site $site): void
    {
        if ($site->server->webserverHandler()?->siteAccessLog($site->domain) === null) {
            throw ValidationException::withMessages(['stats' => 'The webserver does not provide site access logs.']);
        }

        $site->jsonForget('type_data', 'stats_disabled');

        if ($site->server->service('log_analysis')) {
            dispatch(new WriteSiteStatsConfJob($site));
        }
    }
}
