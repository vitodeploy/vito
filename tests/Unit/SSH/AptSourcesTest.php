<?php

use App\Enums\OperatingSystem;
use App\Exceptions\SSHCommandError;
use App\SSH\OS\AptRepositories;
use App\SSH\OS\AptSources;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

/**
 * @param  array<string, string>  $files
 * @return list<array<string, mixed>>
 */
function vitoPestUnitSshAptSourcesTestRows(array $files): array
{
    $output = '';
    foreach ($files as $path => $content) {
        $output .= "VITO_APT_FILE|{$path}|".hash('sha256', $content)."\n";
        $output .= implode("\n", array_map(fn (string $line): string => '|'.$line, explode("\n", $content)))."\n\n";
    }

    return AptRepositories::parse($output)['repositories'];
}

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function vitoPestUnitSshAptSourcesTestRow(string $line, string $file = '/etc/apt/sources.list.d/php.list', array $overrides = []): array
{
    return [...vitoPestUnitSshAptSourcesTestRows([$file => $line])[0], ...$overrides];
}

test('every installed catalogue entry pins https keys, fingerprints and a keyring', function () {
    foreach (AptSources::SOURCES as $id => $entry) {
        if ($entry['legacy']) {
            continue;
        }

        expect($entry['key_urls'])->not->toBeEmpty("{$id} has no key urls")
            ->and($entry['fingerprints'])->not->toBeEmpty("{$id} has no fingerprints")
            ->and($entry['keyring'])->toMatch('/\A\/(usr\/share\/keyrings|etc\/apt\/keyrings)\/[a-z0-9.-]+\.gpg\z/');

        foreach ($entry['key_urls'] as $url) {
            expect($url)->toStartWith('https://');
        }
        foreach ($entry['fingerprints'] as $fingerprint) {
            expect($fingerprint)->toMatch('/\A[A-F0-9]{40}\z/');
        }
    }
});

test('php targets sury', function () {
    expect(AptSources::target('php'))->toBe('php-sury')
        ->and(AptSources::target('mysql'))->toBe('mysql');
});

test('the ondrej ppa is never rendered', function () {
    AptSources::render('php-ondrej', OperatingSystem::UBUNTU24);
})->throws(SSHCommandError::class);

test('versioned sources need a valid version', function (?string $version) {
    AptSources::render('nodejs', OperatingSystem::UBUNTU24, $version);
})->throws(SSHCommandError::class)->with([
    'missing' => [null],
    'injected' => ['22; rm -rf /'],
    'too long' => ['123'],
]);

test('renders sources for the server os', function () {
    expect(AptSources::render('mysql', OperatingSystem::DEBIAN13, '8.4'))
        ->toMatchArray(['uri' => 'http://repo.mysql.com/apt/debian', 'suite' => 'trixie', 'components' => 'mysql-8.4-lts'])
        ->and(AptSources::render('postgresql', OperatingSystem::UBUNTU24)['suite'])->toBe('noble-pgdg')
        ->and(AptSources::render('mariadb', OperatingSystem::UBUNTU22, '11.8')['uri'])->toBe('https://dlm.mariadb.com/repo/mariadb-server/11.8/repo/ubuntu');
});

test('identifies legacy ppa and add-apt-repository uris', function (string $uri) {
    expect(AptSources::identify(['uris' => [$uri]]))->toBe('php-ondrej');
})->with([
    'legacy host' => ['http://ppa.launchpad.net/ondrej/php/ubuntu'],
    'add-apt-repository' => ['https://ppa.launchpadcontent.net/ondrej/php/ubuntu/'],
]);

test('the key install script filters by the accepted list in awk', function () {
    $script = view('ssh.os.apt-key-install', AptSources::escape(AptSources::render('mysql', OperatingSystem::UBUNTU24, '8.4')))->render();

    expect($script)->toContain('--with-colons --list-keys 2>/dev/null |')
        ->and($script)->toContain("-v accepted='BCA43417C3B485DD128EC6D4B7B3B788A8D3785C'")
        ->and($script)->toContain("--proto '=https'")
        ->and($script)->toContain("'https://repo.mysql.com/RPM-GPG-KEY-mysql-2025'")
        ->and($script)->toMatch('/VITO_APT_MSG\|[^\n]+\n\s*echo VITO_SSH_ERROR/')
        ->and($script)->not->toContain('trap');
});

test('the present check needs the selected version for versioned sources', function (string $id, ?string $version, string $match) {
    $script = view('ssh.os.ensure-apt-source', AptSources::escape(AptSources::render($id, OperatingSystem::UBUNTU24, $version)))->render();

    expect($script)->toContain("-v req={$match} ");
})->with([
    'nodejs uri' => ['nodejs', '22', "'deb.nodesource.com/node_22.x'"],
    'mysql component' => ['mysql', '8.4', "'mysql-8.4-lts'"],
    'unversioned' => ['postgresql', null, "''"],
]);

test('lookalike hosts and paths are not identified as a managed source', function (string $uri, ?string $id) {
    expect(AptSources::identify(['uris' => [$uri]]))->toBe($id);
})->with([
    'official' => ['https://deb.nodesource.com/node_22.x', 'nodejs'],
    'host case' => ['https://Deb.NodeSource.com/node_22.x', 'nodejs'],
    'lookalike host' => ['https://deb.nodesource.com.evil.test/node_22.x', null],
    'lookalike path' => ['https://packages.sury.org/php-evil/', null],
]);

test('the present check honours architecture restrictions and refuses a conflicting signed-by', function () {
    $script = view('ssh.os.ensure-apt-source', AptSources::escape(AptSources::render('mysql', OperatingSystem::UBUNTU24, '8.4')))->render();

    expect($script)
        ->toContain('-v native="$NATIVE_ARCH"')
        ->toContain('tolower($1) == "architectures:"')
        ->toContain('else if (field == "architectures:") archs = archs " " $0')
        ->toContain('else if (field == "uris:") uris = uris " " $0')
        ->toContain('else if (field == "suites:") suites = suites " " $0')
        ->toContain('else if (field == "components:") comps = comps " " $0')
        ->toContain('else if (field == "types:") types = types " " $0')
        ->toContain('else if (field == "enabled:") enabled = enabled $1')
        ->toContain('else if (field == "trusted:") trusted = trusted $1')
        ->toContain('[ -z "$FOUND_KEY" ] || [ "$FOUND_KEY" = "KEY "\'/usr/share/keyrings/mysql-archive-keyring.gpg\' ] || KEY_CONFLICT=1')
        ->toContain('elif [ -n "$KEY_CONFLICT" ]; then')
        ->not->toContain('REUSE_KEY')
        ->toContain('if (x == ms[i] || index(x, ms[i] "/") == 1) return 1');
    expect(view('ssh.os.apt-sources')->render())->toContain('[ "$(sudo stat -L -c %s "$f")" -le 65536 ] || echo "VITO_APT_TRUNCATED|$f"');
});

test('the source check installs nothing and copies sources instead of linking them', function () {
    $script = view('ssh.os.apt-key-install', [...AptSources::escape(AptSources::render('postgresql', OperatingSystem::UBUNTU24)), 'installGpg' => false])->render();

    expect($script)->not->toContain('install -y gnupg')
        ->and($script)->toContain('VITO_APT_MSG|gpg is not installed');
});

test('php from sury stops before writing a source on releases sury does not publish', function () {
    $script = view('ssh.os.ensure-apt-source', AptSources::escape(AptSources::render('php-sury', OperatingSystem::UBUNTU24)))->render();

    expect($script)->toContain("elif [ \"\$VITO_CODENAME\" = 'focal' ]; then")
        ->and(strpos($script, "= 'focal' ]"))->toBeLessThan(strpos($script, 'sudo tee'));
});

test('the toggle script stages the rewrite and stops when it fails', function () {
    $script = view('ssh.os.apt-repository-toggle', ['file' => "'/etc/apt/sources.list.d/a.sources'", 'hash' => "'h'", 'format' => 'sources', 'line' => 1, 'endLine' => 4, 'enabledLine' => 3, 'enabled' => false])->render();

    expect($script)->toContain("VITO_TARGET=$(sudo readlink -f '/etc/apt/sources.list.d/a.sources')")
        ->and($script)->toContain('VITO_TMP=$(sudo mktemp "$VITO_TARGET.vito-XXXXXX")')
        ->and($script)->toContain('Vito could not rewrite the repository file.')
        ->and($script)->toContain('sudo mv -f "$VITO_TMP" "$VITO_TARGET"');
});

test('the ppa script stops when add-apt-repository fails', function () {
    $script = view('ssh.os.apt-repository-add-ppa', ['ppa' => "'ppa:someone/typo'"])->render();

    expect($script)->toContain("sudo add-apt-repository -y -n 'ppa:someone/typo' < /dev/null || { echo 'VITO_APT_MSG|");
});

test('every ondrej ppa row is outdated', function () {
    $rows = vitoPestUnitSshAptSourcesTestRows([
        '/etc/apt/sources.list.d/ondrej.list' => "deb https://ppa.launchpadcontent.net/ondrej/php/ubuntu/ noble main\ndeb http://ppa.launchpad.net/ondrej/php/ubuntu noble main",
    ]);

    foreach ($rows as $row) {
        expect(AptSources::describe($row, [], OperatingSystem::UBUNTU24))
            ->toMatchArray(['managed' => 'php-ondrej', 'refreshable' => false, 'outdated' => ['Vito now installs PHP from packages.sury.org.']]);
    }
});

test('an ondrej row without a keyring is not refreshable and a disabled deb-src row is not outdated', function () {
    $rows = vitoPestUnitSshAptSourcesTestRows([
        '/etc/apt/sources.list.d/ondrej-ubuntu-php-jammy.list' => "deb https://ppa.launchpadcontent.net/ondrej/php/ubuntu/ jammy main\n# deb-src https://ppa.launchpadcontent.net/ondrej/php/ubuntu/ jammy main",
    ]);

    expect(AptSources::describe($rows[0], [], OperatingSystem::UBUNTU22)['refreshable'])->toBeFalse()
        ->and(AptSources::describe($rows[1], [], OperatingSystem::UBUNTU22)['outdated'])->toBe([]);
});

test('sury is current', function (OperatingSystem $os, string $line) {
    $description = AptSources::describe(vitoPestUnitSshAptSourcesTestRow($line), [], $os);

    expect($description)->toMatchArray(['managed' => 'php-sury', 'refreshable' => true, 'outdated' => []]);
})->with([
    'ubuntu 24' => [OperatingSystem::UBUNTU24, 'deb [signed-by=/usr/share/keyrings/sury-php-archive-keyring.gpg] https://packages.sury.org/php/ noble main'],
    'debian 12' => [OperatingSystem::DEBIAN12, 'deb [signed-by=/usr/share/keyrings/sury-php-archive-keyring.gpg] https://packages.sury.org/php/ bookworm main'],
    'no trailing slash' => [OperatingSystem::UBUNTU24, 'deb [signed-by=/usr/share/keyrings/sury-php-archive-keyring.gpg] https://packages.sury.org/php noble main'],
    'host case' => [OperatingSystem::UBUNTU24, 'deb [signed-by=/usr/share/keyrings/sury-php-archive-keyring.gpg] https://Packages.Sury.org/php/ noble main'],
]);

test('sury with a legacy uri, a wrong suite or a broken foreign key is outdated', function (string $line, array $overrides, array $keys, string $reason) {
    $description = AptSources::describe(vitoPestUnitSshAptSourcesTestRow($line, overrides: $overrides), $keys, OperatingSystem::UBUNTU24);

    expect($description['outdated'])->toHaveCount(1)
        ->and($description['outdated'][0])->toContain($reason);
})->with([
    'legacy uri' => ['deb [signed-by=/usr/share/keyrings/sury-php-archive-keyring.gpg] http://packages.sury.org/php/ noble main', [], [], 'is not the one Vito uses'],
    'suite' => ['deb [signed-by=/usr/share/keyrings/sury-php-archive-keyring.gpg] https://packages.sury.org/php/ jammy main', [], [], 'Suite jammy does not match this server (noble).'],
    'foreign keyring with a key error' => ['deb [signed-by=/etc/apt/keyrings/php.gpg] https://packages.sury.org/php/ noble main', ['key_error' => 'expired'], [], 'not in the keyring Vito manages'],
]);

test('sury with a foreign keyring and no key problem is current but not refreshable', function () {
    $description = AptSources::describe(vitoPestUnitSshAptSourcesTestRow('deb [signed-by=/etc/apt/keyrings/php.gpg] https://packages.sury.org/php/ noble main'), [], OperatingSystem::UBUNTU24);

    expect($description)->toMatchArray(['refreshable' => false, 'outdated' => []]);
});

test('key status follows the keyring and the apt errors', function (?string $keyring, ?int $hours, ?string $error, string $status, ?int $days) {
    $path = '/usr/share/keyrings/sury-php-archive-keyring.gpg';
    $row = vitoPestUnitSshAptSourcesTestRow("deb [signed-by={$path}] https://packages.sury.org/php/ noble main", overrides: ['key_error' => $error]);
    $keys = $keyring === null ? [] : [$path => ['status' => $keyring, 'fingerprints' => [], 'expires_at' => $hours !== null ? now()->addHours($hours)->toIso8601String() : null]];

    expect(AptSources::describe($row, $keys, OperatingSystem::UBUNTU24)['key'])->toMatchArray(['status' => $status, 'days' => $days]);
})->with([
    'missing keyring' => ['missing', null, null, 'missing', null],
    'unreadable keyring' => ['unreadable', null, null, 'unknown', null],
    'no expiry' => ['ok', null, null, 'ok', null],
    'expires in 29 days' => ['ok', 29 * 24 + 1, null, 'expiring', 29],
    'expires in 31 days' => ['ok', 31 * 24 + 1, null, 'ok', 31],
    'expired' => ['ok', -24, null, 'expired', 0],
    'apt reports an expired key' => [null, null, 'expired', 'expired', null],
    'not dumped' => [null, null, null, 'unknown', null],
]);

test('the live codename overrides the stored os codename', function () {
    $row = vitoPestUnitSshAptSourcesTestRow('deb [signed-by=/usr/share/keyrings/sury-php-archive-keyring.gpg] https://packages.sury.org/php/ resolute main');

    expect(AptSources::describe($row, [], OperatingSystem::UBUNTU24)['outdated'])->toBe(['Suite resolute does not match this server (noble).'])
        ->and(AptSources::describe($row, [], OperatingSystem::UBUNTU24, 'resolute')['outdated'])->toBe([])
        ->and(AptSources::render('postgresql', OperatingSystem::UBUNTU24, null, 'resolute')['suite'])->toBe('resolute-pgdg')
        ->and(AptSources::render('postgresql', OperatingSystem::UBUNTU24, null, 'bad name')['suite'])->toBe('noble-pgdg');
});

test('versions come from the repository path whatever the scheme or host', function (string $id, string $line, ?string $version) {
    expect(AptSources::version($id, vitoPestUnitSshAptSourcesTestRow($line, '/etc/apt/sources.list.d/repo.list'), OperatingSystem::UBUNTU24))->toBe($version);
})->with([
    'nodesource http' => ['nodejs', 'deb http://deb.nodesource.com/node_22.x nodistro main', '22'],
    'nodesource https' => ['nodejs', 'deb https://deb.nodesource.com/node_20.x/ nodistro main', '20'],
    'mariadb mirror' => ['mariadb', 'deb https://mirror.mariadb.org/repo/mariadb-server/11.4/repo/ubuntu noble main', '11.4'],
    'mysql components' => ['mysql', 'deb http://repo.mysql.com/apt/ubuntu noble mysql-8.0', null],
    'mysql lts' => ['mysql', 'deb https://repo.mysql.com/apt/ubuntu/ noble mysql-8.4-lts', '8.4'],
    'no version' => ['nodejs', 'deb https://deb.nodesource.com/node_lts.x nodistro main', null],
]);
