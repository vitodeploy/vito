<?php

use App\Facades\SSH;
use App\Models\Ssl;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->useWebserver = function (string $webserver): void {
        $this->server->webserver()->update(['name' => $webserver]);
        $this->server->refresh();
        $this->site->refresh();
    };
});

test('lets encrypt commands shell escape their inputs', function (string $webserver) {
    ($this->useWebserver)($webserver);
    SSH::fake('Successfully received certificate');
    $ssl = Ssl::factory()->create([
        'server_id' => $this->server->id,
        'site_id' => $this->site->id,
        'type' => 'letsencrypt',
        'email' => 'a`id`@example.com',
        'domains' => [$this->site->domain],
    ]);

    $this->server->webserverHandler()->setupSSL($ssl);

    SSH::assertExecutedContains("-m 'a`id`@example.com'");
    SSH::assertExecutedContains("-d '".$this->site->domain."'");
})->with(['nginx', 'apache']);

test('apache issues certificates into the shared acme webroot and reloads on renewal', function () {
    ($this->useWebserver)('apache');
    SSH::fake('Successfully received certificate');
    $ssl = Ssl::factory()->create([
        'server_id' => $this->server->id,
        'site_id' => $this->site->id,
        'type' => 'letsencrypt',
        'domains' => [$this->site->domain],
    ]);

    $this->server->webserverHandler()->setupSSL($ssl);

    SSH::assertExecutedContains("--webroot -w /var/www/vito-acme --force-renewal --noninteractive --agree-tos --deploy-hook 'systemctl reload apache2'");
});

test('caddy leaves lets encrypt to caddy', function () {
    ($this->useWebserver)('caddy');
    SSH::fake();
    $ssl = Ssl::factory()->create([
        'server_id' => $this->server->id,
        'site_id' => $this->site->id,
        'type' => 'letsencrypt',
        'domains' => [$this->site->domain],
    ]);

    $this->server->webserverHandler()->setupSSL($ssl);

    SSH::assertNotExecutedContains('certbot');
});

test('custom ssl writes the certificate without echoing it', function (string $webserver) {
    ($this->useWebserver)($webserver);
    SSH::fake('Successfully received certificate');
    $ssl = Ssl::factory()->create([
        'server_id' => $this->server->id,
        'site_id' => $this->site->id,
        'type' => 'custom',
        'certificate' => 'CERT $(id)',
        'pk' => 'KEY `id`',
    ]);

    $this->server->webserverHandler()->setupSSL($ssl);

    SSH::assertExecutedContains("printf '%s\\n' 'CERT $(id)' | sudo tee '/etc/ssl/{$ssl->id}/cert.pem' > /dev/null");
    SSH::assertExecutedContains("printf '%s\\n' 'KEY `id`' | sudo tee '/etc/ssl/{$ssl->id}/privkey.pem' > /dev/null");
    expect($ssl->refresh()->certificate_path)->toBe("/etc/ssl/{$ssl->id}/cert.pem");
})->with(['nginx', 'apache', 'caddy']);

test('removing a certificate quotes its directory', function (string $webserver) {
    ($this->useWebserver)($webserver);
    SSH::fake();
    $ssl = Ssl::factory()->create([
        'server_id' => $this->server->id,
        'site_id' => $this->site->id,
        'type' => 'custom',
        'certificate_path' => '/etc/ssl/77/cert.pem',
    ]);

    $this->server->webserverHandler()->removeSSL($ssl);

    SSH::assertExecutedContains("sudo rm -rf '/etc/ssl/77'");
})->with(['nginx', 'apache', 'caddy']);

test('custom ssl private keys are only readable by root', function () {
    SSH::fake('Successfully received certificate');
    $ssl = Ssl::factory()->create([
        'server_id' => $this->server->id,
        'site_id' => $this->site->id,
        'type' => 'custom',
    ]);

    $this->server->webserverHandler()->setupSSL($ssl);

    SSH::assertExecutedContains("sudo install -d -m 700 '/etc/ssl/{$ssl->id}'");
    SSH::assertExecutedContains("sudo chmod 600 '/etc/ssl/{$ssl->id}/privkey.pem'");
});

test('apache install disables the status page and global icons alias', function () {
    $script = view('ssh.services.webserver.apache.install-apache', ['user' => 'vito'])->render();

    expect($script)->toContain("if [ -d /var/lock/apache2 ]; then\n    sudo chown -R 'vito:vito' /var/lock/apache2\nfi")
        ->toContain('sudo a2dismod -f status autoindex')
        ->toContain("sudo sed -i 's|^\\(\\s*Alias /icons/\\)|#\\1|' /etc/apache2/mods-available/alias.conf");
});
