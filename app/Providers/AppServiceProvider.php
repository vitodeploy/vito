<?php

namespace App\Providers;

use App\Actions\Component\SyncLoadBalancerBackends;
use App\Actions\EnvironmentAttachment\SyncEnvironmentResourceAccess;
use App\Actions\GitHook\SyncRepositoryGitHook;
use App\Actions\Server\AppKeys;
use App\Events\SiteCreatedEvent;
use App\Events\SiteDeletedEvent;
use App\Events\SocketEvent;
use App\Helpers\FTP;
use App\Helpers\Notifier;
use App\Helpers\SFTP;
use App\Helpers\SSH;
use App\Http\Middleware\TrimStrings;
use App\Listeners\HandleSiteCreatedStats;
use App\Listeners\HandleSiteDeletedStats;
use App\Listeners\SocketEventListener;
use App\Models\NetworkServer;
use App\Models\PersonalAccessToken;
use App\Models\Project;
use Illuminate\Foundation\Http\Middleware\ConvertEmptyStringsToNull;
use Illuminate\Http\Resources\Json\ResourceCollection;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\ServiceProvider;
use Laravel\Sanctum\Sanctum;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        app(AppKeys::class)->load();
    }

    public function boot(): void
    {
        $this->freezeScreenshotTime();

        ResourceCollection::withoutWrapping();

        TrimStrings::skipWhen(fn ($request): bool => $request->is('applications/*/environments/*/variables*'));
        ConvertEmptyStringsToNull::skipWhen(fn ($request): bool => $request->is('applications/*/environments/*/variables*'));

        $this->app->bind('ssh', fn (): SSH => new SSH);
        $this->app->bind('notifier', fn (): Notifier => new Notifier);
        $this->app->bind('ftp', fn (): FTP => new FTP);
        $this->app->bind('sftp', fn (): SFTP => new SFTP);

        Sanctum::usePersonalAccessTokenModel(PersonalAccessToken::class);

        if (config('app.force_https')) {
            URL::forceHttps();
        }

        Event::listen('eloquent.deleting: '.Project::class, fn (Project $project) => app(SyncRepositoryGitHook::class)->disableProject($project));
        Event::listen('eloquent.saved: '.NetworkServer::class, fn (NetworkServer $member) => app(SyncLoadBalancerBackends::class)->membershipChanged($member));
        Event::listen('eloquent.saved: '.NetworkServer::class, fn (NetworkServer $member) => app(SyncEnvironmentResourceAccess::class)->membershipChanged($member));
        Event::listen(SocketEvent::class, SocketEventListener::class);
        Event::listen(SiteCreatedEvent::class, HandleSiteCreatedStats::class);
        Event::listen(SiteDeletedEvent::class, HandleSiteDeletedStats::class);
    }

    public function freezeScreenshotTime(): void
    {
        if ($this->app->environment('screenshots') && config('app.screenshots_now')) {
            Date::setTestNow(config('app.screenshots_now'));
        }
    }
}
