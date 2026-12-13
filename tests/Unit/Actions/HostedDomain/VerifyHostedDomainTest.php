<?php

use App\Actions\HostedDomain\VerifyHostedDomain;
use App\Actions\Site\EnsureSiteVerificationKey;
use App\Enums\HostedDomainStatus;
use App\Exceptions\SSHCommandError;
use App\Facades\SSH;
use App\Jobs\HostedDomain\CheckDomainJob;
use App\Models\HostedDomain;
use App\Support\Testing\SSHFake;
use Illuminate\Contracts\View\View;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

uses(RefreshDatabase::class);

test('succeeds when server returns expected hmac', function () {
    SSH::fake();

    $domain = HostedDomain::factory()->create([
        'site_id' => $this->site->id,
        'domain' => 'verifies.example.com',
        'status' => HostedDomainStatus::PENDING,
    ]);

    Http::fake(function (Request $request) use ($domain) {
        $url = $request->url();

        if (str_contains($url, 'cloudflare-dns.com') || str_contains($url, 'dns.google')) {
            if (str_contains($url, 'type=A')) {
                return Http::response(['Answer' => [['data' => '203.0.113.10']]], 200);
            }

            return Http::response(['Answer' => []], 200);
        }

        $challengeId = basename(parse_url($url, PHP_URL_PATH));
        $key = app(EnsureSiteVerificationKey::class)->ensure($this->site->refresh());
        $expected = hash_hmac('sha256', implode("\n", [
            (string) $this->site->server_id,
            (string) $this->site->id,
            $domain->domain,
            $challengeId,
        ]), (string) config('app.key'));

        return Http::response($expected, 200);
    });

    $result = app(VerifyHostedDomain::class)->verify($domain);

    expect($result->verified)->toBeTrue();
});

function fakeChallengeResponses(HostedDomain $domain, object $test, array $statusByPrefix, array &$paths): void
{
    Http::fake(function (Request $request) use ($domain, $test, $statusByPrefix, &$paths) {
        $url = $request->url();

        if (str_contains($url, 'cloudflare-dns.com') || str_contains($url, 'dns.google')) {
            return Http::response(['Answer' => str_contains($url, 'type=A') ? [['data' => '203.0.113.10']] : []], 200);
        }

        $path = parse_url($url, PHP_URL_PATH);

        if (! str_starts_with($path, '/.well-known/')) {
            return Http::response('', 200);
        }

        $paths[] = $path;
        $expected = hash_hmac('sha256', implode("\n", [
            (string) $test->site->server_id,
            (string) $test->site->id,
            $domain->domain,
            basename($path),
        ]), (string) config('app.key'));

        foreach ($statusByPrefix as $prefix => $status) {
            if (str_starts_with($path, $prefix)) {
                return $status === 200 ? Http::response($expected, 200) : Http::response('', $status, $status === 301 ? ['Location' => 'https://'.$domain->domain.$path] : []);
            }
        }

        return Http::response('', 404);
    });
}

test('verifies through the acme-challenge path without touching the legacy path', function () {
    SSH::fake();
    $domain = HostedDomain::factory()->create([
        'site_id' => $this->site->id,
        'domain' => 'cf.example.com',
        'status' => HostedDomainStatus::PENDING,
    ]);
    $paths = [];
    fakeChallengeResponses($domain, $this, ['/.well-known/acme-challenge/vito/' => 200, '/.well-known/vito/' => 301], $paths);

    $result = app(VerifyHostedDomain::class)->verify($domain);

    expect($result->verified)->toBeTrue()
        ->and($paths)->toHaveCount(1)
        ->and($paths[0])->toStartWith('/.well-known/acme-challenge/vito/');
});

test('falls back to the legacy path when the new path returns 404 or redirects', function (int $newStatus) {
    SSH::fake();
    $domain = HostedDomain::factory()->create([
        'site_id' => $this->site->id,
        'domain' => 'legacy.example.com',
        'status' => HostedDomainStatus::PENDING,
    ]);
    $paths = [];
    fakeChallengeResponses($domain, $this, ['/.well-known/acme-challenge/vito/' => $newStatus, '/.well-known/vito/' => 200], $paths);

    $result = app(VerifyHostedDomain::class)->verify($domain);

    expect($result->verified)->toBeTrue()
        ->and($paths)->toHaveCount(2)
        ->and($paths[0])->toStartWith('/.well-known/acme-challenge/vito/')
        ->and($paths[1])->toStartWith('/.well-known/vito/');
})->with([404, 301]);

test('fails when both challenge paths redirect', function () {
    SSH::fake();
    $domain = HostedDomain::factory()->create([
        'site_id' => $this->site->id,
        'domain' => 'redirected.example.com',
        'status' => HostedDomainStatus::PENDING,
    ]);
    $paths = [];
    fakeChallengeResponses($domain, $this, ['/.well-known/acme-challenge/vito/' => 301, '/.well-known/vito/' => 301], $paths);

    $result = app(VerifyHostedDomain::class)->verify($domain);

    expect($result->verified)->toBeFalse()
        ->and($paths)->toHaveCount(2);
});

test('fails when response body does not match hmac', function () {
    SSH::fake();

    $domain = HostedDomain::factory()->create([
        'site_id' => $this->site->id,
        'domain' => 'mismatched.example.com',
        'status' => HostedDomainStatus::PENDING,
    ]);

    Http::fake(function (Request $request) {
        $url = $request->url();

        if (str_contains($url, 'cloudflare-dns.com') || str_contains($url, 'dns.google')) {
            return Http::response(['Answer' => str_contains($url, 'type=A') ? [['data' => '198.51.100.1']] : []], 200);
        }

        return Http::response('not the expected hmac', 200);
    });

    $result = app(VerifyHostedDomain::class)->verify($domain);

    expect($result->verified)->toBeFalse();
});

test('cross install secret rejects captured response', function () {
    SSH::fake();

    $domain = HostedDomain::factory()->create([
        'site_id' => $this->site->id,
        'domain' => 'cross-install.example.com',
        'status' => HostedDomainStatus::PENDING,
    ]);

    Http::fake(function (Request $request) use ($domain) {
        $url = $request->url();

        if (str_contains($url, 'cloudflare-dns.com') || str_contains($url, 'dns.google')) {
            return Http::response(['Answer' => str_contains($url, 'type=A') ? [['data' => '203.0.113.10']] : []], 200);
        }

        $challengeId = basename(parse_url($url, PHP_URL_PATH));
        $impostor = hash_hmac('sha256', implode("\n", [
            (string) $this->site->server_id,
            (string) $this->site->id,
            $domain->domain,
            $challengeId,
        ]), 'a-different-install-secret');

        return Http::response($impostor, 200);
    });

    $result = app(VerifyHostedDomain::class)->verify($domain);

    expect($result->verified)->toBeFalse();
});

test('generates a fresh challenge id per attempt', function () {
    SSH::fake();

    $domain = HostedDomain::factory()->create([
        'site_id' => $this->site->id,
        'domain' => 'fresh.example.com',
        'status' => HostedDomainStatus::PENDING,
    ]);

    $challengeIds = [];

    Http::fake(function (Request $request) use (&$challengeIds) {
        $url = $request->url();

        if (str_contains($url, 'cloudflare-dns.com') || str_contains($url, 'dns.google')) {
            return Http::response(['Answer' => str_contains($url, 'type=A') ? [['data' => '203.0.113.10']] : []], 200);
        }

        $path = parse_url($url, PHP_URL_PATH);
        if (preg_match('#^/\.well-known/acme-challenge/vito/[^/]+/([a-f0-9]{32})$#', $path, $m)) {
            $challengeIds[] = $m[1];
        }

        return Http::response('mismatch', 200);
    });

    app(VerifyHostedDomain::class)->verify($domain);
    app(VerifyHostedDomain::class)->verify($domain);

    expect($challengeIds)->toHaveCount(2, 'expected exactly one primary-path fetch per verify()');
    $this->assertNotSame($challengeIds[0], $challengeIds[1]);
});

test('fails when no ips resolve', function () {
    SSH::fake();

    $domain = HostedDomain::factory()->create([
        'site_id' => $this->site->id,
        'domain' => 'noip.example.com',
        'status' => HostedDomainStatus::PENDING,
    ]);

    Http::fake([
        'cloudflare-dns.com/*' => Http::response(['Answer' => []], 200),
        'dns.google/*' => Http::response(['Answer' => []], 200),
    ]);

    $result = app(VerifyHostedDomain::class)->verify($domain);

    expect($result->verified)->toBeFalse();
    $this->assertStringContainsString('HTTP', $result->failureReason);
});

test('publishes the challenge route in the site vhost before verifying a pending domain', function () {
    $ssh = SSH::fake();
    Http::fake(fn () => Http::response(['Answer' => []], 200));

    $domain = HostedDomain::factory()->create([
        'site_id' => $this->site->id,
        'domain' => 'unpublished.example.com',
        'status' => HostedDomainStatus::CREATING,
    ]);

    app(VerifyHostedDomain::class)->verify($domain);

    $ssh->assertExecutedContains('/etc/nginx/sites-available/'.$this->site->domain);
    expect($ssh->getUploadedContent())
        ->toContain('server_name unpublished.example.com;')
        ->toContain('/.well-known/vito/');
});

test('does not rewrite the vhost when verifying an already active domain', function () {
    $ssh = SSH::fake();
    Http::fake(fn () => Http::response(['Answer' => []], 200));

    $domain = HostedDomain::factory()->create([
        'site_id' => $this->site->id,
        'domain' => 'live.example.com',
        'status' => HostedDomainStatus::ACTIVE,
    ]);

    app(VerifyHostedDomain::class)->verify($domain);

    $ssh->assertNotExecutedContains('/etc/nginx/sites-available/');
});

test('does not rewrite the vhost when it already has the challenge route', function () {
    Http::fake(fn () => Http::response(['Answer' => []], 200));

    $domain = HostedDomain::factory()->create([
        'site_id' => $this->site->id,
        'domain' => 'already.example.com',
        'status' => HostedDomainStatus::PENDING,
    ]);

    $this->site->refresh();
    app(EnsureSiteVerificationKey::class)->ensure($this->site);
    $current = $this->site->webserver()->generateVhost($this->site->refresh());

    $ssh = SSH::fake($current);

    app(VerifyHostedDomain::class)->verify($domain);

    $ssh->assertNotExecutedContains('reload');
});

test('takes a renamed alias back out of the site server block when its check fails', function () {
    $ssh = SSH::fake();
    Http::fake(fn () => Http::response(['Answer' => []], 200));

    $domain = HostedDomain::factory()->create([
        'site_id' => $this->site->id,
        'domain' => 'renamed.example.com',
        'status' => HostedDomainStatus::UPDATING,
    ]);

    app()->call([new CheckDomainJob($domain), 'handle']);

    expect($domain->refresh()->status)->toBe(HostedDomainStatus::PENDING);
    expect($ssh->getUploadedContent())
        ->toContain('server_name renamed.example.com;')
        ->not->toContain(' renamed.example.com renamed.example.com');
    $this->assertStringNotContainsString('server_name '.$this->site->domain.' renamed.example.com', $ssh->getUploadedContent());
});

test('fails without staging the challenge when the challenge route cannot be published', function () {
    $ssh = SSH::fake();
    $ssh->execWillFail();
    Http::fake();

    $domain = HostedDomain::factory()->create([
        'site_id' => $this->site->id,
        'domain' => 'unreachable.example.com',
        'status' => HostedDomainStatus::PENDING,
    ]);

    $result = app(VerifyHostedDomain::class)->verify($domain);

    expect($result->verified)->toBeFalse()
        ->and($result->failureReason)->toBe('Could not publish verification challenge on the web server.');
    Http::assertNothingSent();
});

test('restores the previous vhost when the reload fails after the new one was written', function () {
    $ssh = new class('previous vhost') extends SSHFake
    {
        public function exec(string|View $command, string $log = '', ?int $siteId = null, ?bool $stream = false, ?callable $streamCallback = null, int $timeout = 0): string
        {
            if (str_contains((string) $command, 'systemctl reload')) {
                throw new SSHCommandError('reload failed');
            }

            return parent::exec($command, $log, $siteId, $stream, $streamCallback, $timeout);
        }
    };
    SSH::swap($ssh);
    Http::fake();

    $domain = HostedDomain::factory()->create([
        'site_id' => $this->site->id,
        'domain' => 'reload-fails.example.com',
        'status' => HostedDomainStatus::CREATING,
    ]);

    $result = app(VerifyHostedDomain::class)->verify($domain);

    expect($result->verified)->toBeFalse()
        ->and($result->failureReason)->toBe('Could not publish verification challenge on the web server.')
        ->and($ssh->getUploadedContent())->toBe('previous vhost');
    Http::assertNothingSent();
});
