<?php

namespace App\Actions\Component;

use App\Enums\ComponentStatus;
use App\Enums\ComponentType;
use App\Enums\HostedDomainStatus;
use App\Enums\HostedDomainType;
use App\Enums\SslMethod;
use App\Enums\SslStatus;
use App\Models\Component;
use App\Models\Environment;
use App\Models\EnvironmentDomain;
use App\Services\Webserver\Webserver;
use Mustache\Engine;
use RuntimeException;

class SyncComponentVhost
{
    public function sync(Component $component): void
    {
        $webserver = $this->webserver($component);
        $webserver->deploySplash();
        $content = $this->generate($component);
        $path = '/etc/'.$webserver->unit().'/sites-available/component-'.$component->id;
        if ($content !== '') {
            $component->server->ssh()->write($path.'.pending', $content, 'root');
        }
        $component->server->ssh()->exec(view('ssh.components.sync-vhost', [
            'name' => $webserver->unit(), 'testCommand' => $webserver->configTestCommand(), 'file' => 'component-'.$component->id, 'remove' => $content === '',
            'nonlocalBind' => $content !== '' && $component->loadBalancerBackends()->exists(),
        ]), 'sync-component-vhost');
    }

    public function verificationKey(Environment $environment): string
    {
        return hash_hmac('sha256', 'environment:'.$environment->id, (string) config('app.key'));
    }

    public function generate(Component $component): string
    {
        $component->load('capabilities', 'environment.application');
        $loadBalancer = $component->type === ComponentType::LOAD_BALANCER;
        if (in_array($component->status, [ComponentStatus::DELETING, ComponentStatus::DELETION_FAILED], true)
            || (! $loadBalancer && ! $component->capabilities->contains(fn ($capability): bool => $capability->capability === 'web'
                && ! in_array($capability->status, [ComponentStatus::DELETING, ComponentStatus::DELETION_FAILED], true)))) {
            return '';
        }
        $webserver = $this->webserver($component);
        $automaticTls = ! $webserver->createsSiteSSLs();
        $domains = $component->domains()->where('status', HostedDomainStatus::ACTIVE)->with('ssl', 'component', 'redirectToDomain.ssl', 'redirectToDomain.component')->orderBy('id')->get();
        $data = $loadBalancer ? app(GenerateLoadBalancerConfig::class)->upstream($component) : $component->environment->application->preset()->vhostData($component);
        if (isset($data['php_socket'])) {
            $data['php_socket'] = $webserver->configGenerator()->phpSocketAddress($data['php_socket']);
        }
        $data['backend_blocks'] = $loadBalancer ? [] : app(GenerateLoadBalancerConfig::class)->backendBlocks($component);
        $data += [
            'is_component' => true,
            'primary_domain' => 'component-'.$component->id,
            'verification_key' => $this->verificationKey($component->environment),
            'server_blocks' => $data['backend_blocks'], 'redirect_blocks' => [], 'force_ssl_domains' => [], 'http_verification_domains' => [],
        ];
        foreach ($domains as $domain) {
            if ($domain->type === HostedDomainType::REDIRECT && $domain->redirectToDomain?->status !== HostedDomainStatus::ACTIVE) {
                continue;
            }
            $certificate = $this->hasCertificate($domain);
            $automatic = $automaticTls && $domain->ssl_method === SslMethod::LETSENCRYPT && $domain->ssl_id === null && ! str_starts_with($domain->host, '*.');
            $tls = $certificate || $automatic;
            $force = $domain->force_ssl && $tls;
            $block = [
                'domains' => [['name' => $domain->host, 'address' => ($tls ? 'https://' : 'http://').$domain->host]],
                'listen_80' => ! $force,
                'listen_443' => $certificate,
                'has_tls' => $certificate,
                'ssl_certificate_path' => $certificate ? $domain->ssl->certificate_path : '',
                'ssl_certificate_key_path' => $certificate ? $domain->ssl->pk_path : '',
            ];
            if ($force) {
                $data['force_ssl_domains'][] = ['name' => $domain->host];
                $data['http_verification_domains'][] = ['address' => 'http://'.$domain->host];
            }
            if ($domain->type === HostedDomainType::REDIRECT) {
                $target = $domain->redirectToDomain;
                $targetTls = $this->hasCertificate($target) || ($automaticTls && $target->ssl_method === SslMethod::LETSENCRYPT && $target->ssl_id === null);
                $block['redirect_target'] = $target->host;
                $block['redirect_scheme'] = $target->force_ssl && $targetTls ? 'https' : 'http';
            }
            $key = $domain->type === HostedDomainType::REDIRECT ? 'redirect_blocks' : 'server_blocks';
            $data[$key][] = $block;
            if ($tls && ! $force && $automaticTls) {
                $block['domains'] = [['name' => $domain->host, 'address' => 'http://'.$domain->host]];
                $block['has_tls'] = false;
                $data[$key][] = $block;
            }
        }
        if ($data['server_blocks'] === [] && $data['redirect_blocks'] === []) {
            return '';
        }
        $data['has_force_ssl_redirect'] = $data['force_ssl_domains'] !== [];
        $data['has_http_verification'] = $data['http_verification_domains'] !== [];
        $template = $webserver->configGenerator()->defaultTemplate();

        return format_webserver_config((new Engine(['escape' => fn ($value) => $value]))->render($template, $data));
    }

    private function webserver(Component $component): Webserver
    {
        $webserver = $component->server->webserverHandler();
        if (! $webserver?->supportsComponents()) {
            throw new RuntimeException('The component needs a supported webserver.');
        }

        return $webserver;
    }

    public function hasCertificate(EnvironmentDomain $domain): bool
    {
        $ssl = $domain->ssl;

        return $domain->ssl_method !== SslMethod::NONE && $ssl !== null && $ssl->status === SslStatus::CREATED
            && $ssl->site_id === null && $ssl->server_id === $domain->component->server_id
            && $ssl->environment_id === ($domain->ssl_method === SslMethod::CUSTOM ? null : $domain->environment_id)
            && $ssl->certificate_path && $ssl->pk_path && $ssl->expires_at?->isFuture()
            && is_array($ssl->domains) && $ssl->domains !== [] && $ssl->coversDomain($domain->host);
    }
}
