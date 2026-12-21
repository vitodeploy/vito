<?php

namespace App\Services\Webserver;

use App\Actions\Webserver\AbstractGenerateConfig;
use App\Enums\SslMethod;
use App\Models\Site;
use App\Models\Ssl;
use App\Services\ServiceInterface;

interface Webserver extends ServiceInterface
{
    public function configGenerator(): AbstractGenerateConfig;

    public function basicAuthDir(): ?string;

    public function generateVhost(Site $site, ?string $template = null): string;

    public function createVHost(Site $site): void;

    public function updateVHost(Site $site, ?string $vhost = null, bool $restart = false): void;

    public function getVHost(Site $site): string;

    public function deleteSite(Site $site): void;

    public function deploySplash(): void;

    public function setupSSL(Ssl $ssl): void;

    public function removeSSL(Ssl $ssl): void;

    public function createsSiteSSLs(): bool;

    /** @return array<string, mixed> */
    public function siteDefaults(): array;

    public function canConfigureSSL(): bool;

    /** @return array<string>|null */
    public function allowedSslMethods(): ?array;

    public function defaultSslMethod(): SslMethod;

    public function resolvesReleaseSymlinks(): bool;

    /**
     * @return list<string>
     */
    public function loadBalancerMethods(): array;

    public function supportsBasicAuth(): bool;

    public function supportsComponents(): bool;

    public function supportsWeightedBackends(): bool;

    public function configTestCommand(): ?string;

    /** @return array{format: string, path: string, glob: string}|null */
    public function siteAccessLog(string $domain): ?array;
}
