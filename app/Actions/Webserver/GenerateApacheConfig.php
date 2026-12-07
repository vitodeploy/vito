<?php

namespace App\Actions\Webserver;

use App\Enums\LoadBalancerMethod;
use App\Models\HostedDomain;
use App\Models\Site;

class GenerateApacheConfig extends AbstractGenerateConfig
{
    /** @var array<int, string> Collected during server block building */
    private array $forceSSLDomains = [];

    public function defaultTemplate(): string
    {
        return file_get_contents(resource_path('views/ssh/services/webserver/apache/vhost.mustache'));
    }

    protected function buildServerBlockKeys(bool $hasSsl, string $sslCertPath, string $sslKeyPath, Site $site): array
    {
        return [
            'listen_80' => $hasSsl ? ! $site->force_ssl : true,
            'listen_443' => $hasSsl,
            'ssl_certificate_path' => $sslCertPath,
            'ssl_certificate_key_path' => $sslKeyPath,
        ];
    }

    protected function buildPhpSocket(Site $site): string
    {
        if ($site->isIsolated()) {
            return $this->phpSocketAddress("/run/php/php{$site->php_version}-fpm-{$site->user}.sock");
        }

        return $this->phpSocketAddress("/var/run/php/php{$site->php_version}-fpm.sock");
    }

    public function phpSocketAddress(string $path): string
    {
        return 'unix:'.$path.'|fcgi://localhost';
    }

    protected function buildLoadBalancerData(Site $site): array
    {
        $balancerName = preg_replace('/[^A-Za-z0-9]/', '', $site->domain).'_balancer';
        $isLoadBalancer = $site->type === 'load-balancer';

        $data = [
            'balancer_name' => $balancerName,
            'lb_method' => 'byrequests',
            'lb_sticky' => false,
            'lb_servers' => [],
        ];

        if ($isLoadBalancer) {
            $method = $site->type_data['method'] ?? LoadBalancerMethod::ROUND_ROBIN->value;
            $data['lb_method'] = match ($method) {
                LoadBalancerMethod::LEAST_CONNECTIONS->value => 'bybusyness',
                default => 'byrequests',
            };

            $data['lb_sticky'] = $method === LoadBalancerMethod::IP_HASH->value;
            $maxWeight = (int) $site->loadBalancerServers->max('weight');
            $scale = $maxWeight > 100 ? 100 / $maxWeight : 1;
            $data['lb_servers'] = $site->loadBalancerServers->map(fn ($s) => [
                'address' => $s->ip.':'.$s->port,
                'route' => 'node'.$s->id,
                'loadfactor' => $s->weight ? max(1, (int) round($s->weight * $scale)) : null,
                'backup' => (bool) $s->backup,
            ])->all();
        }

        return $data;
    }

    protected function buildRedirectEntry(object $redirect, bool $isProxy): array
    {
        $to = $isProxy ? rtrim($redirect->to, '/') : $redirect->to;

        return [
            'from' => $redirect->from,
            'from_regex' => preg_quote($isProxy ? rtrim($redirect->from, '/') : $redirect->from, '#'),
            'to' => $this->escapeSubstitution($to),
            'reverse_from' => rtrim($redirect->from, '/').'/',
            'reverse_to' => rtrim($redirect->to, '/').'/',
            'mode' => $redirect->mode,
            'is_proxy' => $isProxy,
            'is_websocket' => $isProxy && (bool) $redirect->websocket,
            'ws_to' => $this->escapeSubstitution((string) preg_replace('#^http#', 'ws', $to)),
        ];
    }

    private function limitRequestBody(int $megabytes): string
    {
        $bytes = $megabytes * 1048576;

        return (string) ($bytes > 2147483647 ? 0 : $bytes);
    }

    private function escapeSubstitution(string $value): string
    {
        return addcslashes($value, '\\$%');
    }

    protected function transformDomains(array $domains, bool $httpOnly): array
    {
        return $domains;
    }

    protected function enrichServerBlock(array $block, array $data): array
    {
        $names = array_map(fn (array $domain) => $domain['name'], $block['domains']);

        $block['server_name'] = $names[0] ?? $data['primary_domain'];
        $block['server_aliases'] = array_map(fn (string $name) => ['name' => $name], array_slice($names, 1));
        $block['balancer_name'] = $data['balancer_name'];
        $block['lb_method'] = $data['lb_method'];
        $block['lb_sticky'] = $data['lb_sticky'];
        $block['lb_servers'] = $data['lb_servers'];
        $block['proxy_timeout'] = $data['php_max_execution_time'] !== null && (int) $data['php_max_execution_time'] > 300
            ? (int) $data['php_max_execution_time']
            : false;
        $block['has_limit_request_body'] = $data['php_max_upload_size'] !== null;
        $block['limit_request_body'] = $data['php_max_upload_size'] !== null
            ? $this->limitRequestBody((int) $data['php_max_upload_size'])
            : '';

        return $block;
    }

    protected function buildRedirectBlock(HostedDomain $hd, string $primaryDomain, Site $site): array
    {
        $hasSsl = $hd->ssl_id && $hd->ssl;
        $redirectScheme = $site->ssl_enabled ? 'https' : 'http';

        return [
            'listen_80' => true,
            'listen_443' => (bool) $hasSsl,
            'ssl_certificate_path' => $hasSsl ? $hd->ssl->certificate_path : '',
            'ssl_certificate_key_path' => $hasSsl ? $hd->ssl->pk_path : '',
            'server_name' => $hd->domain,
            'redirect_target' => $primaryDomain,
            'redirect_scheme' => $redirectScheme,
        ];
    }

    protected function buildData(Site $site): array
    {
        $this->forceSSLDomains = [];

        $data = parent::buildData($site);
        $data['php_value_string'] = str_replace("\n", '\n', $data['php_value_string']);

        $pendingNames = array_column($data['pending_verification_domains'], 'name');
        $data['pending_server_name'] = $pendingNames[0] ?? '';
        $data['pending_server_aliases'] = array_map(fn (string $name) => ['name' => $name], array_slice($pendingNames, 1));

        return $data;
    }

    protected function finalizeData(array $data, Site $site): array
    {
        if ($site->force_ssl && $site->ssl_enabled) {
            foreach ($data['server_blocks'] as $block) {
                if ($block['listen_443'] ?? false) {
                    foreach ($block['domains'] as $domain) {
                        $this->forceSSLDomains[] = $domain['name'];
                    }
                }
            }
        }

        $this->forceSSLDomains = array_values(array_unique($this->forceSSLDomains));

        $data['vhosts'] = $this->expandVhosts($data['server_blocks']);
        $data['redirect_vhosts'] = $this->expandVhosts($data['redirect_blocks']);

        $data['has_force_ssl_redirect'] = ! empty($this->forceSSLDomains);
        $data['force_ssl_server_name'] = $this->forceSSLDomains[0] ?? '';
        $data['force_ssl_aliases'] = array_map(fn (string $name) => ['name' => $name], array_slice($this->forceSSLDomains, 1));
        $data['web_root'] = $site->getWebDirectoryPath();
        $data['allow_override'] = $site->isIsolated() ? 'None' : 'All';
        $data['symlink_option'] = $site->isIsolated() ? 'SymLinksIfOwnerMatch' : 'FollowSymLinks';

        return $data;
    }

    protected function formatConfig(string $config): string
    {
        $lines = explode("\n", trim($config));
        $formatted = [];
        $lastWasEmpty = false;

        foreach ($lines as $line) {
            $line = rtrim($line);
            $isEmpty = trim($line) === '';

            if ($isEmpty && $lastWasEmpty) {
                continue;
            }

            $formatted[] = $line;
            $lastWasEmpty = $isEmpty;
        }

        return implode("\n", $formatted)."\n";
    }

    /**
     * Expand brace-style server blocks into one entry per listen port.
     *
     * @param  array<int, array<string, mixed>>  $blocks
     * @return array<int, array<string, mixed>>
     */
    private function expandVhosts(array $blocks): array
    {
        $vhosts = [];

        foreach ($blocks as $block) {
            if ($block['listen_80'] ?? false) {
                $vhosts[] = ['listen_port' => 80, 'has_ssl' => false, 'scheme' => 'http'] + $block;
            }

            if ($block['listen_443'] ?? false) {
                $vhosts[] = ['listen_port' => 443, 'has_ssl' => true, 'scheme' => 'https'] + $block;
            }
        }

        return $vhosts;
    }
}
