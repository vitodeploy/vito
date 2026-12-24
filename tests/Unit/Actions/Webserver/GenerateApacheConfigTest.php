<?php

use App\Enums\HostedDomainStatus;
use App\Enums\HostedDomainType;
use App\Enums\SslStatus;
use App\Facades\SSH;
use App\Models\HostedDomain;
use App\Models\Redirect;
use App\Models\Ssl;
use App\Services\Webserver\Apache;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->server->webserver()?->update(['name' => Apache::id()]);
    $this->site->refresh();

    HostedDomain::factory()->primary()->create([
        'site_id' => $this->site->id,
        'domain' => $this->site->domain,
    ]);
});

test('php site generates virtualhost with fpm handler', function () {
    $vhost = $this->site->webserver()->generateVhost($this->site);

    $this->assertStringContainsString('<VirtualHost *:80>', $vhost);
    $this->assertStringContainsString('ServerName '.$this->site->domain, $vhost);
    $this->assertStringContainsString('DocumentRoot '.$this->site->getWebDirectoryPath(), $vhost);
    $this->assertStringContainsString('<FilesMatch \.php$>', $vhost);
    $this->assertStringContainsString('SetHandler "proxy:unix:', $vhost);
    $this->assertStringContainsString('|fcgi://localhost"', $vhost);
    $this->assertStringContainsString('RewriteCond %{DOCUMENT_ROOT}%{REQUEST_URI} !-f', $vhost);
    $this->assertStringContainsString('RewriteCond %{DOCUMENT_ROOT}%{REQUEST_URI} !-d', $vhost);
    $this->assertStringContainsString('RewriteRule ^ /index.php [L]', $vhost);
    $this->assertStringContainsString('RewriteCond %{REQUEST_URI} !^/\.well-known/acme-challenge/', $vhost);
    $this->assertStringContainsString('<Location "/.well-known/acme-challenge/">', $vhost);
});

test('acme challenge remains public when basic auth enabled', function () {
    $this->site->type_data = [
        'basic_auth' => [
            'enabled' => true,
            'users' => [
                ['username' => 'alice', 'apr1' => '$apr1$saltxxxx$hashhashhashhashhashhh', 'bcrypt' => '$2y$10$bcrypthashhere'],
            ],
        ],
    ];
    $this->site->save();

    $vhost = $this->site->webserver()->generateVhost($this->site);

    $authPos = strpos($vhost, 'Require valid-user');
    $acmePos = strpos($vhost, '<Location "/.well-known/acme-challenge/">');

    $this->assertNotFalse($authPos);
    $this->assertNotFalse($acmePos);
    $this->assertGreaterThan($authPos, $acmePos, 'ACME exemption must come after the auth Location so it wins for that path.');
});

test('reverse proxy excludes acme challenge from proxy', function () {
    $this->site->update([
        'type' => 'nodejs',
        'port' => 3000,
    ]);
    $this->site->refresh();

    $vhost = $this->site->webserver()->generateVhost($this->site);

    $this->assertStringContainsString('ProxyPass /.well-known/acme-challenge/ !', $vhost);
});

test('basic auth adds auth directives and acme exemption', function () {
    $this->site->type_data = [
        'basic_auth' => [
            'enabled' => true,
            'users' => [
                ['username' => 'alice', 'apr1' => '$apr1$saltxxxx$hashhashhashhashhashhh', 'bcrypt' => '$2y$10$bcrypthashhere'],
            ],
        ],
    ];
    $this->site->save();

    $vhost = $this->site->webserver()->generateVhost($this->site);

    $this->assertStringContainsString('AuthType Basic', $vhost);
    $this->assertStringContainsString('AuthName "'.$this->site->domain.'"', $vhost);
    $this->assertStringContainsString('AuthUserFile /etc/apache2/auth/site-'.$this->site->id.'.htpasswd', $vhost);
    $this->assertStringContainsString('Require valid-user', $vhost);
    $this->assertStringContainsString('<Location "/.well-known/acme-challenge/">', $vhost);
});

test('reverse proxy site generates proxypass', function () {
    $this->site->update([
        'type' => 'nodejs',
        'port' => 3000,
    ]);
    $this->site->refresh();

    $vhost = $this->site->webserver()->generateVhost($this->site);

    $this->assertStringContainsString('ProxyPass / http://localhost:3000/', $vhost);
    $this->assertStringContainsString('ProxyPassReverse / http://localhost:3000/', $vhost);
});

test('force ssl redirect serves and exempts verification challenge', function () {
    $ssl = Ssl::factory()->create([
        'server_id' => $this->server->id,
        'site_id' => $this->site->id,
        'status' => SslStatus::CREATED,
        'type' => 'letsencrypt',
        'domains' => [$this->site->domain],
    ]);

    $this->site->hostedDomains()->update(['ssl_id' => $ssl->id]);

    $this->site->update([
        'ssl_enabled' => true,
        'force_ssl' => true,
        'verification_key' => 'forcedKey55',
    ]);
    $this->site->refresh();

    $vhost = $this->site->webserver()->generateVhost($this->site);

    $this->assertStringContainsString(
        "RewriteCond %{REQUEST_URI} !^/\\.well-known/vito/\n    RewriteRule ^ https://%{SERVER_NAME}%{REQUEST_URI} [L,R=301]",
        $vhost,
        'The force-SSL redirect must exempt the verification path so port-80 verification is not 301-redirected.'
    );
    $this->assertStringContainsString(
        'Alias "/.well-known/vito/forcedKey55" "/var/lib/vito/verify/forcedKey55"',
        $vhost
    );
    $this->assertStringContainsString(
        "RewriteCond %{REQUEST_URI} !^/\\.well-known/vito/\n    RewriteCond %{THE_REQUEST} \"^\\S+ (/[^?\\s]*)\"\n    RewriteRule ^ https://%{SERVER_NAME}%1 [L,R=301,NE]",
        $vhost,
        'The force-SSL redirect must reuse the raw request path so encoded characters such as %3F survive.'
    );
});

test('php settings render as an escaped php value directive', function () {
    $this->site->type_data = [
        'php' => [
            'max_upload_size' => 64,
            'memory_limit' => 256,
        ],
    ];
    $this->site->save();

    $vhost = $this->site->webserver()->generateVhost($this->site);

    $this->assertStringContainsString('ProxyFCGISetEnvIf "true" PHP_VALUE "upload_max_filesize=64M\npost_max_size=64M\nmemory_limit=256M"', $vhost);
    $this->assertDoesNotMatchRegularExpression('/PHP_VALUE "[^"]*\n/', $vhost);
});

test('php value directive is omitted without php settings', function () {
    $vhost = $this->site->webserver()->generateVhost($this->site);

    $this->assertStringNotContainsString('PHP_VALUE', $vhost);
});

test('redirects render as rewrite rules ahead of the front controller', function () {
    Redirect::factory()->create([
        'site_id' => $this->site->id,
        'from' => '/ws',
        'to' => 'http://127.0.0.1:6001',
        'mode' => Redirect::MODE_PROXY,
        'websocket' => true,
    ]);
    Redirect::factory()->create([
        'site_id' => $this->site->id,
        'from' => '/api',
        'to' => 'http://127.0.0.1:7000',
        'mode' => Redirect::MODE_PROXY,
        'websocket' => false,
    ]);
    Redirect::factory()->create([
        'site_id' => $this->site->id,
        'from' => '/old',
        'to' => 'https://example.com/new',
        'mode' => 301,
        'websocket' => false,
    ]);
    $this->site->refresh();

    $vhost = $this->site->webserver()->generateVhost($this->site);
    $frontController = strpos($vhost, 'RewriteRule ^ /index.php [L]');

    $rules = [
        "RewriteCond %{HTTP:Upgrade} =websocket [NC]\n    RewriteCond %{REQUEST_URI} !^/\\.well-known/(acme-challenge|vito)/\n    RewriteRule \"^(/ws(?:/.*)?)$\" ws://127.0.0.1:6001$1 \"[P,L,B=?]\"",
        'RewriteRule "^(/ws(?:/.*)?)$" http://127.0.0.1:6001$1 "[P,L,B=?]"',
        'ProxyPassReverse "/" "http://127.0.0.1:6001/"',
        'RewriteRule "^(/api(?:/.*)?)$" http://127.0.0.1:7000$1 "[P,L,B=?]"',
        'RewriteRule "^/old$" https://example.com/new [R=301,L,NE]',
    ];

    expect($frontController)->not->toBeFalse();
    foreach ($rules as $rule) {
        $position = strpos($vhost, $rule);
        expect($position)->not->toBeFalse()->toBeLessThan($frontController);
    }

    $this->assertStringContainsString('SSLProxyEngine On', $vhost);
    $this->assertStringNotContainsString('RewriteRule "^(/api(?:/.*)?)$" ws://', $vhost);
    $this->assertStringContainsString("<LocationMatch \"^/api(/.*)?$\">\n        ProxyPreserveHost Off", $vhost);
    $this->assertStringNotContainsString('ProxyPass "/', $vhost);
    $this->assertStringNotContainsString('Redirect 301', $vhost);
});

test('redirect paths are regex quoted and targets are escaped for mod_rewrite', function () {
    Redirect::factory()->create([
        'site_id' => $this->site->id,
        'from' => '/feed.xml',
        'to' => 'https://example.com/a%20b$1#install',
        'mode' => 302,
        'websocket' => false,
    ]);
    Redirect::factory()->create([
        'site_id' => $this->site->id,
        'from' => '/app/',
        'to' => 'http://127.0.0.1:8080/',
        'mode' => Redirect::MODE_PROXY,
        'websocket' => false,
    ]);
    $this->site->refresh();

    $vhost = $this->site->webserver()->generateVhost($this->site);

    $this->assertStringContainsString("RewriteCond %{REQUEST_URI} !^/\\.well-known/(acme-challenge|vito)/\n    RewriteRule \"^/feed\\.xml$\"", $vhost);
    $this->assertStringContainsString('RewriteRule "^/feed\.xml$" https://example.com/a\%20b\$1#install [R=302,L,NE]', $vhost);
    $this->assertStringContainsString('RewriteRule "^/app(/.*)?$" http://127.0.0.1:8080$1 "[P,L,B=?]"', $vhost);
});

test('every vhost serves the acme challenge from the shared acme webroot', function () {
    $ssl = Ssl::factory()->create([
        'server_id' => $this->server->id,
        'site_id' => $this->site->id,
        'status' => SslStatus::CREATED,
        'type' => 'letsencrypt',
        'domains' => [$this->site->domain],
    ]);
    $this->site->hostedDomains()->update(['ssl_id' => $ssl->id]);
    HostedDomain::factory()->create([
        'site_id' => $this->site->id,
        'domain' => 'pending.example.com',
        'status' => HostedDomainStatus::PENDING,
    ]);
    HostedDomain::factory()->create([
        'site_id' => $this->site->id,
        'domain' => 'old.example.com',
        'type' => HostedDomainType::REDIRECT,
        'status' => HostedDomainStatus::ACTIVE,
    ]);
    $this->site->update(['ssl_enabled' => true, 'force_ssl' => true, 'verification_key' => 'acmeKey1']);
    $this->site->refresh();

    $vhost = $this->site->webserver()->generateVhost($this->site);
    $alias = 'Alias /.well-known/acme-challenge/ /var/www/vito-acme/.well-known/acme-challenge/';

    expect(substr_count($vhost, $alias))->toBe(substr_count($vhost, '<VirtualHost '));
    $this->assertStringContainsString("RewriteCond %{REQUEST_URI} !^/\\.well-known/acme-challenge/\n    RewriteCond %{REQUEST_URI} !^/\\.well-known/vito/\n    RewriteRule ^ - [R=404,L]", $vhost);
});

test('load balancer members honour weight and backup', function () {
    $this->site->update(['type' => 'load-balancer', 'type_data' => ['method' => 'least-connections']]);
    $this->site->loadBalancerServers()->create(['ip' => '10.0.0.1', 'port' => 80, 'weight' => 5, 'backup' => false]);
    $this->site->loadBalancerServers()->create(['ip' => '10.0.0.2', 'port' => 80, 'weight' => null, 'backup' => true]);
    $this->site->refresh();

    $vhost = $this->site->webserver()->generateVhost($this->site);

    $this->assertStringContainsString('BalancerMember "http://10.0.0.1:80" loadfactor=5', $vhost);
    $this->assertStringContainsString('BalancerMember "http://10.0.0.2:80" status=+H', $vhost);
    $this->assertStringContainsString('ProxySet lbmethod=bybusyness', $vhost);
});

test('proxy redirect targets keep their query after the forwarded path', function () {
    Redirect::factory()->create([
        'site_id' => $this->site->id,
        'from' => '/api',
        'to' => 'http://127.0.0.1:7000/base?token=x',
        'mode' => Redirect::MODE_PROXY,
        'websocket' => true,
    ]);
    $this->site->refresh();

    $vhost = $this->site->webserver()->generateVhost($this->site);

    $this->assertStringContainsString('RewriteRule "^/api(/.*)?$" http://127.0.0.1:7000/base$1?token=x "[P,L,QSA,B=?]"', $vhost);
    $this->assertStringContainsString('RewriteRule "^/api(/.*)?$" ws://127.0.0.1:7000/base$1?token=x "[P,L,QSA,B=?]"', $vhost);
    $this->assertStringContainsString('ProxyPassReverse "/api/" "http://127.0.0.1:7000/base/"', $vhost);
});

test('nginx style regex redirect paths become apache rewrite conditions', function () {
    Redirect::factory()->create([
        'site_id' => $this->site->id,
        'from' => '~ ^/app(s)?/',
        'to' => 'http://0.0.0.0:8089',
        'mode' => Redirect::MODE_PROXY,
        'websocket' => true,
    ]);
    $this->site->refresh();

    $vhost = $this->site->webserver()->generateVhost($this->site);

    expect($vhost)->toContain("RewriteCond %{REQUEST_URI} \"^/app(s)?/\"\n    RewriteRule \"^(.*)$\" ws://0.0.0.0:8089$1 \"[P,L,B=?]\"")
        ->toContain("RewriteCond %{REQUEST_URI} \"^/app(s)?/\"\n    RewriteRule \"^(.*)$\" http://0.0.0.0:8089$1 \"[P,L,B=?]\"")
        ->toContain('<LocationMatch "^/app(s)?/">')
        ->toContain('ProxyPassReverse "/" "http://0.0.0.0:8089/"');
});

test('case insensitive regex redirects match without case', function () {
    Redirect::factory()->create([
        'site_id' => $this->site->id,
        'from' => '~* ^/Legacy\\.html$',
        'to' => 'https://example.com/new',
        'mode' => 301,
    ]);
    $this->site->refresh();

    $vhost = $this->site->webserver()->generateVhost($this->site);

    expect($vhost)->toContain("RewriteCond %{REQUEST_URI} \"^/Legacy\\.html$\" [NC]\n    RewriteRule \"^(.*)$\" https://example.com/new [R=301,L,NE]");
});

test('isolated sites cannot override apache config from htaccess', function (bool $isolated, string $override, string $symlinks) {
    $this->site->update(['user' => $isolated ? 'isolated' : $this->server->getSshUser()]);
    $this->site->refresh();

    $vhost = $this->site->webserver()->generateVhost($this->site);

    expect($this->site->isIsolated())->toBe($isolated);
    $this->assertStringContainsString("Options -Indexes {$symlinks}\n        AllowOverride {$override}", $vhost);
})->with([[true, 'None', '-FollowSymLinks +SymLinksIfOwnerMatch'], [false, 'All', '+FollowSymLinks']]);

test('proxy redirects reverse map locations with matching slashes', function (string $from, string $to, string $reverse) {
    Redirect::factory()->create([
        'site_id' => $this->site->id,
        'from' => $from,
        'to' => $to,
        'mode' => Redirect::MODE_PROXY,
        'websocket' => false,
    ]);
    $this->site->refresh();

    $vhost = $this->site->webserver()->generateVhost($this->site);

    $this->assertStringContainsString($reverse, $vhost);
})->with([
    ['/api', 'http://127.0.0.1:7000/', 'ProxyPassReverse "/api/" "http://127.0.0.1:7000/"'],
    ['/', 'http://127.0.0.1:3000', 'ProxyPassReverse "/" "http://127.0.0.1:3000/"'],
    ['/api/', 'http://x.test', 'ProxyPassReverse "/" "http://x.test/"'],
]);

test('octane and reverse proxy rules escape only the query separator', function (string $type, array $typeData) {
    $this->site->update(['type' => $type, 'port' => 3000, 'type_data' => $typeData]);
    $this->site->refresh();

    $vhost = $this->site->webserver()->generateVhost($this->site);

    expect($vhost)->toContain('/$1 "[P,L,B=?]"')
        ->not->toContain('B=?#%')
        ->not->toContain('nocanon')
        ->not->toContain('AllowEncodedSlashes');
})->with([['laravel', ['octane' => true, 'octane_port' => 8000]], ['nodejs', []]]);

test('vhost denies dotfiles forwards the scheme and raises the fcgi timeout', function () {
    $this->site->update(['type_data' => array_replace($this->site->type_data ?? [], ['php' => ['max_execution_time' => 900, 'max_upload_size' => 4096]])]);
    $this->site->refresh();

    $vhost = $this->site->webserver()->generateVhost($this->site);

    $this->assertStringContainsString("<LocationMatch \"/\\.(?!well-known(/|$))\">\n        Require all denied", $vhost);
    $this->assertStringNotContainsString('X-Forwarded-Proto', $vhost);
    $this->assertStringContainsString('ProxyTimeout 900', $vhost);
    $this->assertStringContainsString('LimitRequestBody 0', $vhost);
    $this->assertStringContainsString('CGIPassAuth On', $vhost);
});

test('load balancer weights above 100 keep their ratio', function () {
    $this->site->update(['type' => 'load-balancer', 'type_data' => ['method' => 'round-robin']]);
    foreach ([100, 200, 400] as $i => $weight) {
        $this->site->loadBalancerServers()->create(['ip' => '10.0.0.'.($i + 1), 'port' => 80, 'weight' => $weight, 'backup' => false]);
    }
    $this->site->refresh();

    $vhost = $this->site->webserver()->generateVhost($this->site);

    $this->assertStringContainsString('BalancerMember "http://10.0.0.1:80" loadfactor=25', $vhost);
    $this->assertStringContainsString('BalancerMember "http://10.0.0.2:80" loadfactor=50', $vhost);
    $this->assertStringContainsString('BalancerMember "http://10.0.0.3:80" loadfactor=100', $vhost);
});

test('apache vhost updates are staged enabled config tested and restored on failure', function () {
    SSH::fake();
    $path = '/etc/apache2/sites-available/'.$this->site->domain.'.conf';

    $this->site->webserver()->updateVHost($this->site, 'custom vhost');

    $script = collect(SSH::getExecutedCommands())->first(fn (string $command) => str_contains($command, 'sudo flock -x /etc/apache2/.vito-vhost.lock bash -se'));
    expect($script)->not->toBeNull()
        ->and($script)->toMatch('#sudo mv -f \''.preg_quote($path, '#').'\.vito-staged-[a-z0-9]{12}\' \''.preg_quote($path, '#').'\'#')
        ->and($script)->toContain('sudo a2ensite '.escapeshellarg($this->site->domain.'.conf'))
        ->and($script)->toContain('trap restore ERR')
        ->and($script)->toContain('if [ "$was_enabled" = 0 ]; then')
        ->and($script)->toContain('if [ "$was_active" = 1 ] && ! sudo systemctl is-active --quiet apache2; then')
        ->and($script)->toContain("sudo apachectl configtest\nsudo systemctl reload apache2\nsleep 2\nsudo systemctl is-active --quiet apache2")
        ->and($script)->toMatch('#sudo mv -f \''.preg_quote($path, '#').'\.vito-backup-[a-z0-9]{12}\' \''.preg_quote($path, '#').'\'#');
    expect(SSH::getUploadedContent())->toContain('custom vhost');
});

test('backslashes in literal redirect paths survive apache quoted arguments', function () {
    Redirect::factory()->create([
        'site_id' => $this->site->id,
        'from' => '/a\\b',
        'to' => 'http://127.0.0.1:8080',
        'mode' => Redirect::MODE_PROXY,
        'websocket' => false,
    ]);
    $this->site->refresh();

    $vhost = $this->site->webserver()->generateVhost($this->site);

    expect($vhost)->toContain('RewriteRule "^(/a\\\\b(?:/.*)?)$"')
        ->toContain('<LocationMatch "^/a\\\\\\\\b(/.*)?$">');
});

test('octane sites proxy php files instead of serving their source', function () {
    $this->site->update(['type' => 'laravel', 'type_data' => ['octane' => true, 'octane_port' => 8000]]);
    $this->site->refresh();

    $vhost = $this->site->webserver()->generateVhost($this->site);

    expect($vhost)->toContain("RewriteCond %{REQUEST_URI} \\.php$ [OR]\n    RewriteCond %{DOCUMENT_ROOT}%{REQUEST_URI} !-f");
});

test('apache redirects follow nginx location precedence', function () {
    foreach ([['/api', 'http://127.0.0.1:7000', Redirect::MODE_PROXY], ['~ ^/api/v[0-9]+/', 'http://127.0.0.1:7200', Redirect::MODE_PROXY], ['/api/v2', 'http://127.0.0.1:7100', Redirect::MODE_PROXY], ['/api/old', 'https://example.com/new', 301]] as [$from, $to, $mode]) {
        Redirect::factory()->create(['site_id' => $this->site->id, 'from' => $from, 'to' => $to, 'mode' => $mode, 'websocket' => false]);
    }
    $this->site->refresh();

    $vhost = $this->site->webserver()->generateVhost($this->site);

    $exact = strpos($vhost, 'RewriteRule "^/api/old$"');
    $regex = strpos($vhost, 'RewriteRule "^(.*)$" http://127.0.0.1:7200');
    $longer = strpos($vhost, 'RewriteRule "^(/api/v2(?:/.*)?)$"');
    $shorter = strpos($vhost, 'RewriteRule "^(/api(?:/.*)?)$"');
    expect($exact)->toBeLessThan($regex)
        ->and($regex)->toBeLessThan($longer)
        ->and($longer)->toBeLessThan($shorter);
});

test('regex redirects without a space after the modifier are still regexes', function () {
    Redirect::factory()->create([
        'site_id' => $this->site->id,
        'from' => '~^/app(s)?/',
        'to' => 'http://0.0.0.0:8089',
        'mode' => Redirect::MODE_PROXY,
        'websocket' => false,
    ]);
    $this->site->refresh();

    $vhost = $this->site->webserver()->generateVhost($this->site);

    expect($vhost)->toContain("RewriteCond %{REQUEST_URI} \"^/app(s)?/\"\n    RewriteRule \"^(.*)$\" http://0.0.0.0:8089$1 \"[P,L,B=?]\"");
});

test('proxy redirects follow nginx path forwarding and upstream handling', function () {
    Redirect::factory()->create(['site_id' => $this->site->id, 'from' => '/api', 'to' => 'https://127.0.0.1:8443', 'mode' => Redirect::MODE_PROXY, 'websocket' => true]);
    Redirect::factory()->create(['site_id' => $this->site->id, 'from' => '/docs', 'to' => 'http://127.0.0.1:9000/manual', 'mode' => Redirect::MODE_PROXY, 'websocket' => false]);
    $this->site->refresh();

    $vhost = $this->site->webserver()->generateVhost($this->site);

    expect($vhost)->toContain('RewriteRule "^(/api(?:/.*)?)$" https://127.0.0.1:8443$1 "[P,L,B=?]"')
        ->toContain('RewriteRule "^/docs(/.*)?$" http://127.0.0.1:9000/manual$1 "[P,L,B=?]"')
        ->toContain("SSLProxyVerify none\n    SSLProxyCheckPeerName off\n    SSLProxyCheckPeerExpire off")
        ->toContain("<LocationMatch \"^/api(/.*)?$\">\n        ProxyPreserveHost On\n        RequestHeader set X-Forwarded-Proto \"http\"")
        ->toContain("<LocationMatch \"^/docs(/.*)?$\">\n        ProxyPreserveHost Off");
});

test('reverse proxy sites pass the incoming forwarded scheme through like nginx and fill it in when missing', function () {
    $this->site->update(['type' => 'nodejs', 'port' => 3000]);
    $this->site->refresh();

    expect($this->site->webserver()->generateVhost($this->site))
        ->toContain(
            'RequestHeader set X-Forwarded-Proto "expr=%{REQUEST_SCHEME}" "expr=%{HTTP:X-Forwarded-Proto} !~ /^https?$/"',
            'RequestHeader unset X-Forwarded-Host',
            'RequestHeader set X-Real-IP "expr=%{REMOTE_ADDR}"',
            'RequestHeader set X-Real-IP "%{VITO_VISITOR_IP}e" env=VITO_VISITOR_IP',
        )
        ->not->toContain('RequestHeader set X-Forwarded-Proto "http');
});

test('load balancer sites set the forwarded scheme', function () {
    $this->site->update(['type' => 'load-balancer', 'type_data' => ['method' => 'round-robin']]);
    $this->site->refresh();

    expect($this->site->webserver()->generateVhost($this->site))->toContain('RequestHeader set X-Forwarded-Proto "http"');
});

test('less specific proxy locations come first so the most specific one wins', function () {
    Redirect::factory()->create(['site_id' => $this->site->id, 'from' => '/api', 'to' => 'http://127.0.0.1:7000', 'mode' => Redirect::MODE_PROXY, 'websocket' => true]);
    Redirect::factory()->create(['site_id' => $this->site->id, 'from' => '/api/v2', 'to' => 'https://external.example.com', 'mode' => Redirect::MODE_PROXY, 'websocket' => false]);
    $this->site->refresh();

    $vhost = $this->site->webserver()->generateVhost($this->site);

    expect(strpos($vhost, '<LocationMatch "^/api(/.*)?$">'))->toBeLessThan(strpos($vhost, '<LocationMatch "^/api/v2(/.*)?$">'))
        ->and(strpos($vhost, 'RewriteRule "^(/api/v2(?:/.*)?)$"'))->toBeLessThan(strpos($vhost, 'RewriteRule "^(/api(?:/.*)?)$"'));
});

test('nginx exact and prefix-priority modifiers map onto apache rules', function () {
    Redirect::factory()->create(['site_id' => $this->site->id, 'from' => '~ ^/static/.*\.js$', 'to' => 'http://127.0.0.1:9100', 'mode' => Redirect::MODE_PROXY, 'websocket' => false]);
    Redirect::factory()->create(['site_id' => $this->site->id, 'from' => '^~ /static', 'to' => 'http://127.0.0.1:9000', 'mode' => Redirect::MODE_PROXY, 'websocket' => false]);
    Redirect::factory()->create(['site_id' => $this->site->id, 'from' => '= /health', 'to' => 'http://127.0.0.1:9200', 'mode' => Redirect::MODE_PROXY, 'websocket' => false]);
    $this->site->refresh();

    $vhost = $this->site->webserver()->generateVhost($this->site);

    $exact = strpos($vhost, 'RewriteRule "^(/health)$" http://127.0.0.1:9200$1');
    $prefix = strpos($vhost, 'RewriteRule "^(/static(?:/.*)?)$" http://127.0.0.1:9000$1');
    $regex = strpos($vhost, 'RewriteRule "^(.*)$" http://127.0.0.1:9100$1');
    expect($vhost)->toContain('<LocationMatch "^/health$">');
    expect($exact)->not->toBeFalse()
        ->and($exact)->toBeLessThan($prefix)
        ->and($prefix)->toBeLessThan($regex);
});

test('a shorter prefix-priority redirect yields to a longer plain prefix like nginx', function () {
    Redirect::factory()->create(['site_id' => $this->site->id, 'from' => '^~ /static', 'to' => 'http://127.0.0.1:9000', 'mode' => Redirect::MODE_PROXY, 'websocket' => false]);
    Redirect::factory()->create(['site_id' => $this->site->id, 'from' => '/static/js', 'to' => 'http://127.0.0.1:9100', 'mode' => Redirect::MODE_PROXY, 'websocket' => false]);
    $this->site->refresh();

    $vhost = $this->site->webserver()->generateVhost($this->site);

    expect($vhost)->toContain("RewriteCond %{REQUEST_URI} \"!^/static/js(/|$)\"\n    RewriteRule \"^(/static(?:/.*)?)$\" http://127.0.0.1:9000\$1");
    expect($vhost)->toContain('<LocationMatch "^(?!/static/js(/|$))/static(/.*)?$">');
});

test('apache load balancers tunnel websockets through a ws balancer', function () {
    $this->site->update(['type' => 'load-balancer', 'type_data' => ['method' => 'round-robin']]);
    $this->site->loadBalancerServers()->create(['ip' => '10.0.0.1', 'port' => 80, 'weight' => null, 'backup' => false]);
    $this->site->refresh();

    expect($this->site->webserver()->generateVhost($this->site))
        ->toContain('BalancerMember "ws://10.0.0.1:80"')
        ->toMatch('#RewriteCond %\{HTTP:Upgrade\} =websocket \[NC\]\n    RewriteCond [^\n]+\n    RewriteRule \^/\?\(\.\*\) "balancer://[^"]+-ws/\$1"#')
        ->not->toContain('upgrade=websocket');
});
