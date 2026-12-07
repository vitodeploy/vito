<?php

use App\Actions\Component\CreateComponent;
use App\Actions\SiteStats\RenderSiteStatsConf;
use App\Actions\Webserver\AbstractGenerateConfig;
use App\Enums\HostedDomainStatus;
use App\Enums\SiteStatus;
use App\Enums\SslMethod;
use App\Enums\SslStatus;
use App\Facades\SSH;
use App\Http\Resources\SiteResource;
use App\Models\Application;
use App\Models\Environment;
use App\Models\HostedDomain;
use App\Models\Site;
use App\Models\Ssl;
use App\Plugins\RegisterServiceType;
use App\Services\Webserver\AbstractWebserver;
use App\SiteTypes\PHPBlank;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;

uses(RefreshDatabase::class);

class PluginWebserverTestConfig extends AbstractGenerateConfig
{
    public function defaultTemplate(): string
    {
        return "plugin-vhost {{primary_domain}}{{#is_php}} {{php_socket}}{{/is_php}}\n";
    }

    public function phpSocketAddress(string $path): string
    {
        return 'plugin:'.$path;
    }

    protected function buildServerBlockKeys(bool $hasSsl, string $sslCertPath, string $sslKeyPath, Site $site): array
    {
        return ['listen_80' => true, 'listen_443' => $hasSsl];
    }

    protected function buildPhpSocket(Site $site): string
    {
        return $this->phpSocketAddress("/run/php/php{$site->php_version}-fpm.sock");
    }

    protected function buildLoadBalancerData(Site $site): array
    {
        return [];
    }

    protected function buildRedirectEntry(object $redirect, bool $isProxy): array
    {
        return [];
    }

    protected function transformDomains(array $domains, bool $httpOnly): array
    {
        return $domains;
    }

    protected function enrichServerBlock(array $block, array $data): array
    {
        return $block;
    }

    protected function buildRedirectBlock(HostedDomain $hd, string $primaryDomain, Site $site): array
    {
        return [];
    }
}

class PluginWebserverTestWebserver extends AbstractWebserver
{
    public static function id(): string
    {
        return 'pluginweb';
    }

    public function unit(): string
    {
        return 'pluginweb';
    }

    public function basicAuthDir(): ?string
    {
        return null;
    }

    public function configGenerator(): AbstractGenerateConfig
    {
        return app(PluginWebserverTestConfig::class);
    }

    public function generateVhost(Site $site, ?string $template = null): string
    {
        return $this->configGenerator()->generate($site, $template ?? $site->vhost_template);
    }

    public function createVHost(Site $site): void
    {
        $this->service->server->ssh()->exec('pluginweb-create-vhost '.$site->domain, 'pluginweb-create-vhost');
    }

    public function updateVHost(Site $site, ?string $vhost = null, bool $restart = false): void
    {
        $this->service->server->ssh()->write('/etc/pluginweb/'.$site->domain, $this->generateVhost($site, $vhost), 'root');
    }

    public function getVHost(Site $site): string
    {
        return $this->service->server->ssh()->exec('pluginweb-get-vhost', 'pluginweb-get-vhost');
    }

    public function deleteSite(Site $site): void
    {
        $this->service->server->ssh()->exec('pluginweb-delete-site', 'pluginweb-delete-site');
    }

    public function setupSSL(Ssl $ssl): void
    {
        $this->service->server->ssh()->exec('pluginweb-setup-ssl', 'pluginweb-setup-ssl');
    }

    public function removeSSL(Ssl $ssl): void
    {
        $this->service->server->ssh()->exec('pluginweb-remove-ssl', 'pluginweb-remove-ssl');
    }

    public function deploySplash(): void
    {
        $this->service->server->ssh()->exec('pluginweb-deploy-splash', 'pluginweb-deploy-splash');
    }
}

beforeEach(function () {
    RegisterServiceType::make('pluginweb')
        ->type('webserver')
        ->label('Plugin Web')
        ->handler(PluginWebserverTestWebserver::class)
        ->register();

    $this->server->webserver()->update(['name' => 'pluginweb']);
    $this->server->refresh();
    $this->site->refresh();
});

test('plugin webserver creates sites', function () {
    SSH::fake();
    $this->actingAs($this->user);

    $this->post(route('sites.store', ['server' => $this->server]), [
        'type' => PHPBlank::id(),
        'domain' => 'plugin.example.com',
        'php_version' => '8.2',
        'web_directory' => 'public',
        'user' => 'pluginuser',
    ])->assertSessionDoesntHaveErrors();

    $this->assertDatabaseHas('sites', ['domain' => 'plugin.example.com', 'status' => SiteStatus::READY->value]);
    SSH::assertExecutedContains('pluginweb-create-vhost plugin.example.com');
});

test('plugin webserver vhost template can be read previewed and saved', function () {
    SSH::fake();
    $this->actingAs($this->user);
    HostedDomain::factory()->primary()->create(['site_id' => $this->site->id, 'domain' => $this->site->domain]);
    $route = ['server' => $this->server->id, 'site' => $this->site];

    $this->get(route('site-settings.vhost-template', $route))
        ->assertOk()
        ->assertJsonPath('template', (new PluginWebserverTestConfig)->defaultTemplate());

    $preview = $this->postJson(route('site-settings.vhost-preview', $route), [
        'template' => (new PluginWebserverTestConfig)->defaultTemplate(),
    ])->assertOk()->json('vhost');
    expect($preview)->toContain('plugin-vhost '.$this->site->domain.' plugin:/run/php/');

    $this->put(route('site-settings.update-vhost-template', $route), ['template' => 'custom {{primary_domain}}'])
        ->assertSessionDoesntHaveErrors();

    SSH::assertExecutedContains("> '/etc/pluginweb/{$this->site->domain}'");
    expect(SSH::getUploadedContent())->toContain('custom '.$this->site->domain);
});

test('plugin webserver issues site ssl', function () {
    SSH::fake(vitoPestFeatureWebserverPluginWebserverTestCertificate(['secure.example.com', $this->site->domain]));
    $this->actingAs($this->user);

    $domain = HostedDomain::factory()->create([
        'site_id' => $this->site->id,
        'domain' => 'secure.example.com',
        'status' => HostedDomainStatus::PENDING,
        'ssl_method' => SslMethod::LETSENCRYPT,
    ]);

    $this->post(route('hosted-domains.force-activate', [
        'server' => $this->server->id,
        'site' => $this->site->id,
        'hostedDomain' => $domain->id,
    ]))->assertSessionDoesntHaveErrors();

    SSH::assertExecutedContains('pluginweb-setup-ssl');
    $domain->refresh();
    expect($domain->ssl_id)->not->toBeNull()
        ->and($domain->error)->toBeNull()
        ->and($domain->ssl->status)->toBe(SslStatus::CREATED);
});

test('plugin webserver gets safe capability defaults', function () {
    SSH::fake();
    $this->actingAs($this->user);
    $route = ['server' => $this->server->id, 'site' => $this->site];

    expect((new SiteResource($this->site))->toArray(request())['webserver_supports_basic_auth'])->toBeFalse();

    $this->patch(route('site-settings.update-basic-auth', $route), [
        'enabled' => true,
        'users' => [['username' => 'alice', 'password' => 'secret123']],
    ])->assertSessionHasErrors('enabled');

    $this->patch(route('site-settings.update-basic-auth', $route), ['enabled' => false, 'users' => []])
        ->assertSessionDoesntHaveErrors();

    expect(fn () => app(RenderSiteStatsConf::class)->render($this->site))->toThrow(Exception::class);
    $this->post(route('site-settings.enable-stats', $route))->assertSessionHasErrors('stats');

    $application = Application::factory()->create(['project_id' => $this->server->project_id, 'runtime' => 'custom']);
    $environment = Environment::factory()->for($application)->create();
    expect(fn () => app(CreateComponent::class)->create($environment, [
        'name' => 'Edge', 'server_id' => $this->server->id, 'type' => 'load_balancer', 'user' => 'untrusted', 'capabilities' => [],
    ]))->toThrow(ValidationException::class);
});

/**
 * @param  list<string>  $domains
 */
function vitoPestFeatureWebserverPluginWebserverTestCertificate(array $domains): string
{
    $config = tempnam(sys_get_temp_dir(), 'openssl');
    file_put_contents($config, "[req]\ndistinguished_name = req_dn\nreq_extensions = v3_req\n\n[req_dn]\n\n[v3_req]\nsubjectAltName = ".implode(',', array_map(fn (string $domain) => 'DNS:'.$domain, $domains))."\n");

    $key = openssl_pkey_new(['private_key_bits' => 2048, 'config' => $config]);
    $csr = openssl_csr_new(['CN' => $domains[0]], $key, ['config' => $config]);
    $cert = openssl_csr_sign($csr, null, $key, 90, ['config' => $config, 'x509_extensions' => 'v3_req']);
    openssl_x509_export($cert, $pem);
    unlink($config);

    return $pem;
}
