<?php

namespace App\Services\Webserver;

use App\Actions\Site\EnsureSiteVerificationKey;
use App\Actions\Webserver\AbstractGenerateConfig;
use App\Actions\Webserver\GenerateApacheConfig;
use App\DTOs\ServiceLog;
use App\Enums\LoadBalancerMethod;
use App\Exceptions\SSHError;
use App\Models\Site;
use App\Services\HasLogs;
use Illuminate\Support\Str;

class Apache extends AbstractWebserver implements HasLogs
{
    public static function id(): string
    {
        return 'apache';
    }

    public function unit(): string
    {
        return 'apache2';
    }

    public function basicAuthDir(): ?string
    {
        return '/etc/apache2/auth';
    }

    /**
     * @throws SSHError
     */
    public function install(): void
    {
        $this->service->server->ssh()
            ->setLog($this->service->log)
            ->exec(
                view('ssh.services.webserver.apache.install-apache', [
                    'user' => $this->service->server->getSshUser(),
                ]),
                'install-apache'
            );

        $this->deploySplash();

        $this->service->server->systemd()->restart($this->unit());
        event('service.installed', $this->service);
        $this->service->server->os()->cleanup();
    }

    /**
     * @throws SSHError
     */
    public function uninstall(): void
    {
        $this->service->server->ssh()->exec(
            view('ssh.services.webserver.apache.uninstall-apache'),
            'uninstall-apache'
        );
        event('service.uninstalled', $this->service);
        $this->service->server->os()->cleanup();
    }

    public function configGenerator(): AbstractGenerateConfig
    {
        return app(GenerateApacheConfig::class);
    }

    public function generateVhost(Site $site, ?string $template = null): string
    {
        app(EnsureSiteVerificationKey::class)->ensure($site);

        return $this->configGenerator()->generate($site, $template);
    }

    /**
     * @throws SSHError
     */
    public function createVHost(Site $site): void
    {
        $ssh = $this->service->server->ssh($site->user);

        $ssh->exec(
            view('ssh.services.webserver.apache.create-path', [
                'path' => $site->path,
            ]),
            'create-path',
            $site->id
        );

        $this->service->server->ssh()->write(
            '/etc/apache2/sites-available/'.$site->domain.'.conf',
            $this->generateVhost($site),
            'root'
        );

        $this->service->server->ssh()->exec(
            view('ssh.services.webserver.apache.create-vhost', [
                'domain' => $site->domain,
            ]),
            'create-vhost',
            $site->id
        );
    }

    /**
     * @throws SSHError
     */
    public function updateVHost(Site $site, ?string $vhost = null, bool $restart = false): void
    {
        if (! $vhost && ! $site->vhost_generation_enabled) {
            return;
        }

        if (! $vhost) {
            $vhost = $this->generateVhost($site);
        }

        $path = '/etc/apache2/sites-available/'.$site->domain.'.conf';
        $suffix = Str::lower(Str::random(12));
        $staged = $path.'.vito-staged-'.$suffix;
        $ssh = $this->service->server->ssh();

        $ssh->write($staged, $vhost, 'root');
        $ssh->exec(view('ssh.services.webserver.apache.update-vhost', [
            'path' => $path,
            'staged' => $staged,
            'backup' => $path.'.vito-backup-'.$suffix,
            'domain' => $site->domain,
            'restart' => $restart,
        ]), 'update-vhost', $site->id);
    }

    /**
     * @throws SSHError
     */
    public function getVHost(Site $site): string
    {
        return $this->service->server->ssh()->exec(
            view('ssh.services.webserver.apache.get-vhost', [
                'domain' => $site->domain,
            ]),
        );
    }

    /**
     * @throws SSHError
     */
    public function deploySplash(): void
    {
        $ssh = $this->service->server->ssh();

        $ssh->exec(
            'sudo a2dissite 000-default default-ssl 2>/dev/null || true',
            'disable-os-default-site'
        );

        $ssh->exec(
            'sudo mkdir -p /var/www/vito-splash',
            'create-vito-splash-dir'
        );

        $ssh->write(
            '/var/www/vito-splash/index.html',
            view('ssh.services.webserver.vito-splash'),
            'root'
        );

        $ssh->write(
            '/etc/apache2/conf-available/vito-default.conf',
            view('ssh.services.webserver.apache.default-vhost'),
            'root'
        );

        $ssh->exec(
            'sudo a2enconf vito-default',
            'enable-default-vhost'
        );
    }

    public function versionCommand(): ?string
    {
        return 'apachectl -v 2>&1 | grep -oE \'Apache/[0-9]+\.[0-9]+\.[0-9]+\' | cut -d/ -f2';
    }

    public function logs(): array
    {
        $logs = [
            new ServiceLog(
                key: 'apache:error',
                serviceLabel: 'Apache',
                label: 'Error log',
                source: ServiceLog::SOURCE_FILE,
                target: '/var/log/apache2/error.log',
            ),
        ];

        $sites = $this->service->server->relationLoaded('sites')
            ? $this->service->server->sites->sortBy('id')
            : $this->service->server->sites()->orderBy('id')->get(['id', 'domain']);

        foreach ($sites as $site) {
            $logs[] = new ServiceLog(
                key: 'apache:site:'.$site->id.':error',
                serviceLabel: 'Apache',
                label: $site->domain.' error log',
                source: ServiceLog::SOURCE_FILE,
                target: '/var/log/apache2/'.$site->domain.'-error.log',
            );
        }

        return $logs;
    }

    /**
     * @return list<string>
     */
    public function loadBalancerMethods(): array
    {
        return [LoadBalancerMethod::ROUND_ROBIN->value, LoadBalancerMethod::LEAST_CONNECTIONS->value];
    }

    public function supportsBasicAuth(): bool
    {
        return true;
    }

    public function siteAccessLog(string $domain): ?array
    {
        return [
            'format' => 'COMBINED',
            'path' => "/var/log/apache2/{$domain}-access.log",
            'glob' => "/var/log/apache2/{$domain}-access.log*",
        ];
    }
}
