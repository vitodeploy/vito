<?php

namespace App\Services\Webserver;

use App\Actions\Site\EnsureSiteVerificationKey;
use App\Actions\Webserver\AbstractGenerateConfig;
use App\Actions\Webserver\GenerateCaddyConfig;
use App\DTOs\ServiceLog;
use App\Enums\ComponentType;
use App\Enums\SslMethod;
use App\Exceptions\SSHError;
use App\Models\Site;
use App\Models\Ssl;
use App\Services\HasLogs;
use App\SSH\OS\AptSources;
use Illuminate\Contracts\View\View;

class Caddy extends AbstractWebserver implements HasLogs
{
    public static function id(): string
    {
        return 'caddy';
    }

    public function siteDefaults(): array
    {
        return [
            'ssl_enabled' => true,
            'force_ssl' => true,
        ];
    }

    public function canConfigureSSL(): bool
    {
        return false;
    }

    public function allowedSslMethods(): ?array
    {
        return [SslMethod::LETSENCRYPT->value, SslMethod::CUSTOM->value];
    }

    public function defaultSslMethod(): SslMethod
    {
        return SslMethod::LETSENCRYPT;
    }

    public function unit(): string
    {
        return 'caddy';
    }

    /**
     * @throws SSHError
     */
    public function install(): void
    {
        $this->service->server->ssh()
            ->setLog($this->service->log)
            ->exec(
                view('ssh.services.webserver.caddy.install-caddy', [
                    'aptSource' => AptSources::view($this->service->server, 'caddy'),
                ]),
                'install-caddy'
            );

        $this->service->server->ssh()->write(
            '/etc/caddy/Caddyfile',
            view('ssh.services.webserver.caddy.caddy'),
            'root'
        );

        $this->service->server->ssh()->write(
            '/etc/systemd/system/caddy.service',
            view('ssh.services.webserver.caddy.caddy-systemd'),
            'root'
        );

        $this->service->server->ssh()->exec('sudo systemctl daemon-reload', 'reload-systemctl');

        $this->deploySplash();

        $this->service->server->systemd()->restart('caddy');
        event('service.installed', $this->service);
        $this->service->server->os()->cleanup();
    }

    /**
     * @throws SSHError
     */
    public function uninstall(): void
    {
        $this->service->server->ssh()->exec(
            view('ssh.services.webserver.caddy.uninstall-caddy'),
            'uninstall-caddy'
        );
        event('service.uninstalled', $this->service);
        $this->service->server->os()->cleanup();
    }

    /**
     * @throws SSHError
     */
    public function createVHost(Site $site): void
    {
        $ssh = $this->service->server->ssh($site->user);

        $ssh->exec(
            view('ssh.services.webserver.caddy.create-path', [
                'path' => $site->path,
            ]),
            'create-path',
            $site->id
        );

        $this->service->server->ssh()->write(
            '/etc/caddy/sites-available/'.$site->domain,
            $this->generateVhost($site),
            'root'
        );

        $this->service->server->ssh()->exec(
            view('ssh.services.webserver.caddy.create-vhost', [
                'domain' => $site->domain,
            ]),
            'create-vhost',
            $site->id
        );
    }

    public function configGenerator(): AbstractGenerateConfig
    {
        return app(GenerateCaddyConfig::class);
    }

    public function generateVhost(Site $site, ?string $template = null): string
    {
        app(EnsureSiteVerificationKey::class)->ensure($site);

        return $this->configGenerator()->generate($site, $template);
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

        $this->service->server->ssh()->write(
            '/etc/caddy/sites-available/'.$site->domain,
            $vhost,
            'root'
        );

        if ($restart) {
            $this->service->server->systemd()->restart('caddy');

            return;
        }

        $this->service->server->systemd()->reload('caddy');
    }

    /**
     * @throws SSHError
     */
    public function getVHost(Site $site): string
    {
        return $this->service->server->ssh()->exec(
            view('ssh.services.webserver.caddy.get-vhost', [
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
            'sudo mkdir -p /var/www/vito-splash',
            'create-vito-splash-dir'
        );

        $ssh->write(
            '/var/www/vito-splash/index.html',
            view('ssh.services.webserver.vito-splash'),
            'root'
        );

        $ssh->write(
            '/etc/caddy/sites-enabled/000-default.caddy',
            view('ssh.services.webserver.caddy.default-vhost'),
            'root'
        );
    }

    public function versionCommand(): ?string
    {
        return 'caddy version | grep -oE \'[0-9]+\.[0-9]+\.[0-9]+\'';
    }

    public function logs(): array
    {
        $logs = [
            new ServiceLog(
                key: 'caddy:error',
                serviceLabel: 'Caddy',
                label: 'Error log',
                source: ServiceLog::SOURCE_FILE,
                target: '/var/log/caddy/errors.log',
            ),
        ];

        $this->service->server->loadMissing('components.capabilities');
        foreach ($this->service->server->components->sortBy('id') as $component) {
            if ($component->type !== ComponentType::LOAD_BALANCER && ! $component->capabilities->contains('capability', 'web')) {
                continue;
            }
            $logs[] = new ServiceLog(
                key: 'caddy:component:'.$component->id.':access',
                serviceLabel: 'Caddy',
                label: $component->name.' access log (component #'.$component->id.')',
                source: ServiceLog::SOURCE_FILE,
                target: '/var/log/caddy/component-'.$component->id.'-access.log',
            );
        }

        return $logs;
    }

    public function supportsBasicAuth(): bool
    {
        return true;
    }

    public function supportsComponents(): bool
    {
        return true;
    }

    public function configTestCommand(): ?string
    {
        return 'sudo caddy validate --config /etc/caddy/Caddyfile';
    }

    public function siteAccessLog(string $domain): ?array
    {
        return [
            'format' => 'CADDY',
            'path' => "/var/log/caddy/{$domain}-access.log",
            'glob' => "/var/log/caddy/{$domain}-access*.log*",
        ];
    }

    protected function letsEncryptCommand(Ssl $ssl): ?View
    {
        return null;
    }

    public function resolvesReleaseSymlinks(): bool
    {
        return true;
    }
}
