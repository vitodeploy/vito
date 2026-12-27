<?php

use App\Enums\OperatingSystem;
use App\Facades\SSH;
use App\Models\Server;
use App\SSH\OS\AptRepositories;
use App\SSH\OS\AptSources;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;

uses(RefreshDatabase::class);

function vitoPestUnitSshAptRepositoriesParserTestOutput(array $files, string $update = '', bool $stale = false): string
{
    $output = $stale ? AptRepositories::STALE."\n" : '';

    foreach ($files as $path => $content) {
        $output .= "VITO_APT_FILE|{$path}|".hash('sha256', $content)."\n";
        $output .= implode("\n", array_map(fn (string $line): string => '|'.$line, explode("\n", rtrim($content, "\n"))))."\n\n";
    }

    $output .= "VITO_APT_UPDATE\n";
    if ($update !== '') {
        $output .= implode("\n", array_map(fn (string $line): string => '|'.$line, explode("\n", $update)))."\n";
    }

    return $output."\n";
}

const VITO_APT_PARSER_UBUNTU_SOURCES = <<<'TXT'
## Ubuntu sources have moved to the deb822 format.

Types: deb
URIs: http://archive.ubuntu.com/ubuntu/
Suites: noble noble-updates
Components: main restricted universe
Signed-By: /usr/share/keyrings/ubuntu-archive-keyring.gpg

# Security updates
Types: deb
URIs: http://security.ubuntu.com/ubuntu/
Suites: noble-security
Components: main restricted
Signed-By: /usr/share/keyrings/ubuntu-archive-keyring.gpg
TXT;

const VITO_APT_PARSER_PPA_SOURCES = <<<'TXT'
Types: deb
URIs: https://ppa.launchpadcontent.net/ondrej/php/ubuntu/
Suites: noble
Components: main
Enabled: no
Signed-By:
 -----BEGIN PGP PUBLIC KEY BLOCK-----
 .
 mQINBGTZ
 -----END PGP PUBLIC KEY BLOCK-----
TXT;

const VITO_APT_PARSER_DEBIAN_LIST = <<<'TXT'
deb http://deb.debian.org/debian bookworm main contrib
# deb-src http://deb.debian.org/debian bookworm main
# See the wiki for details
deb http://security.debian.org/debian-security bookworm-security main
TXT;

const VITO_APT_PARSER_PHP_LIST = 'deb [signed-by=/usr/share/keyrings/sury-php-archive-keyring.gpg arch=amd64] https://packages.sury.org/php/ bookworm main';

test('parses ubuntu deb822 sources with comments, inline keys and disabled stanzas', function () {
    $result = AptRepositories::parse(vitoPestUnitSshAptRepositoriesParserTestOutput([
        '/etc/apt/sources.list.d/ubuntu.sources' => VITO_APT_PARSER_UBUNTU_SOURCES,
        '/etc/apt/sources.list.d/ondrej-ubuntu-php-noble.sources' => VITO_APT_PARSER_PPA_SOURCES,
    ]));

    expect($result['repositories'])->toHaveCount(3)
        ->and($result['files'])->toBe([
            '/etc/apt/sources.list.d/ubuntu.sources' => hash('sha256', VITO_APT_PARSER_UBUNTU_SOURCES),
            '/etc/apt/sources.list.d/ondrej-ubuntu-php-noble.sources' => hash('sha256', VITO_APT_PARSER_PPA_SOURCES),
        ]);

    [$archive, $security, $ppa] = $result['repositories'];

    expect($archive)->toMatchArray([
        'file' => '/etc/apt/sources.list.d/ubuntu.sources',
        'format' => 'sources',
        'line' => 3,
        'end_line' => 7,
        'field_line' => 3,
        'enabled_line' => null,
        'types' => ['deb'],
        'uris' => ['http://archive.ubuntu.com/ubuntu/'],
        'suites' => ['noble', 'noble-updates'],
        'components' => ['main', 'restricted', 'universe'],
        'architectures' => [],
        'signed_by' => '/usr/share/keyrings/ubuntu-archive-keyring.gpg',
        'enabled' => true,
        'owner' => ['kind' => 'system', 'label' => null, 'distro' => true],
    ])
        ->and($security)->toMatchArray(['line' => 9, 'end_line' => 14, 'field_line' => 10, 'suites' => ['noble-security']])
        ->and($ppa)->toMatchArray([
            'line' => 1,
            'end_line' => 10,
            'field_line' => 1,
            'enabled_line' => 5,
            'enabled' => false,
            'signed_by' => 'inline key',
            'owner' => ['kind' => 'service', 'label' => 'PHP', 'distro' => false],
        ]);
});

test('parses legacy one-line sources with options and commented entries', function () {
    $result = AptRepositories::parse(vitoPestUnitSshAptRepositoriesParserTestOutput([
        '/etc/apt/sources.list' => VITO_APT_PARSER_DEBIAN_LIST,
        '/etc/apt/sources.list.d/php.list' => VITO_APT_PARSER_PHP_LIST,
    ]));

    expect($result['repositories'])->toHaveCount(4);
    [$main, $source, $security, $php] = $result['repositories'];

    expect($main)->toMatchArray([
        'format' => 'list',
        'line' => 1,
        'end_line' => 1,
        'field_line' => 1,
        'enabled_line' => null,
        'types' => ['deb'],
        'uris' => ['http://deb.debian.org/debian'],
        'suites' => ['bookworm'],
        'components' => ['main', 'contrib'],
        'enabled' => true,
        'owner' => ['kind' => 'system', 'label' => null, 'distro' => true],
    ])
        ->and($source)->toMatchArray(['line' => 2, 'types' => ['deb-src'], 'enabled' => false])
        ->and($security)->toMatchArray(['line' => 4, 'suites' => ['bookworm-security']])
        ->and($php)->toMatchArray([
            'file' => '/etc/apt/sources.list.d/php.list',
            'uris' => ['https://packages.sury.org/php/'],
            'architectures' => ['amd64'],
            'signed_by' => '/usr/share/keyrings/sury-php-archive-keyring.gpg',
            'owner' => ['kind' => 'service', 'label' => 'PHP', 'distro' => false],
        ]);
});

test('labels debian 13, vito, mise and unknown repositories', function () {
    $result = AptRepositories::parse(vitoPestUnitSshAptRepositoriesParserTestOutput([
        '/etc/apt/sources.list.d/debian.sources' => "Types: deb deb-src\nURIs: https://deb.debian.org/debian\nSuites: trixie\nComponents: main",
        '/etc/apt/sources.list.d/vito-acme.sources' => "Types: deb\nURIs: https://apt.acme.test/\nSuites: stable\nComponents: main\nArchitectures: amd64 arm64\nSigned-By: /etc/apt/keyrings/vito-acme.gpg",
        '/etc/apt/sources.list.d/mise.list' => 'deb [signed-by=/etc/apt/keyrings/mise.gpg] https://mise.jdx.dev/deb stable main',
        '/etc/apt/sources.list.d/other.list' => 'deb https://example.test/apt stable main',
        '/etc/apt/sources.list' => 'deb https://example.test/apt stable main',
    ]));

    expect(array_column($result['repositories'], 'owner'))->toBe([
        ['kind' => 'system', 'label' => null, 'distro' => true],
        ['kind' => 'custom', 'label' => null, 'distro' => false],
        ['kind' => 'service', 'label' => 'mise', 'distro' => false],
        ['kind' => 'other', 'label' => null, 'distro' => false],
        ['kind' => 'system', 'label' => null, 'distro' => false],
    ])
        ->and($result['repositories'][0]['types'])->toBe(['deb', 'deb-src'])
        ->and($result['repositories'][1]['architectures'])->toBe(['amd64', 'arm64']);
});

test('maps apt errors to repositories', function (string $update) {
    $result = AptRepositories::parse(vitoPestUnitSshAptRepositoriesParserTestOutput([
        '/etc/apt/sources.list.d/php.list' => VITO_APT_PARSER_PHP_LIST,
        '/etc/apt/sources.list.d/broken.list' => "deb https://broken.test/apt stable main\ndeb https://nokey.test/apt stable main\ndeb https://norelease.test/apt stable main",
    ], $update));

    [$php, $broken, $noKey, $noRelease] = $result['repositories'];

    expect($php['errors'])->toBe([])
        ->and($broken['errors'])->toBe(["Could not resolve 'broken.test'"])
        ->and($noKey['errors'])->toHaveCount(1)
        ->and($noKey['errors'][0])->toContain('NO_PUBKEY')
        ->and($noRelease['errors'])->toHaveCount(1)
        ->and($noRelease['errors'][0])->toContain('does not have a Release file')
        ->and($result['general_errors'])->toHaveCount(1)
        ->and($result['general_errors'][0])->toContain('Something unrelated')
        ->and($result['incomplete'])->toBeFalse()
        ->and($result['unreadable'])->toBeFalse();
})->with([
    'apt 2.x' => [implode("\n", [
        'Hit:1 https://packages.sury.org/php bookworm InRelease',
        'Err:2 https://broken.test/apt stable InRelease',
        "  Could not resolve 'broken.test'",
        "W: GPG error: https://nokey.test/apt stable InRelease: The following signatures couldn't be verified because the public key is not available: NO_PUBKEY ABCDEF",
        "E: The repository 'https://norelease.test/apt stable Release' does not have a Release file.",
        "W: Failed to fetch https://broken.test/apt/dists/stable/InRelease  Could not resolve 'broken.test'",
        'W: Some index files failed to download. They have been ignored, or old ones used instead.',
        'E: Something unrelated went wrong',
    ])],
    'apt 3.x' => [implode("\n", [
        'Hit:1 https://packages.sury.org/php bookworm InRelease',
        'Err:2 https://broken.test/apt stable InRelease',
        "  Could not resolve 'broken.test'",
        "Warning: GPG error: https://nokey.test/apt stable InRelease: The following signatures couldn't be verified because the public key is not available: NO_PUBKEY ABCDEF",
        "Error: The repository 'https://norelease.test/apt stable Release' does not have a Release file.",
        "Warning: Failed to fetch https://broken.test/apt/dists/stable/InRelease  Could not resolve 'broken.test'",
        'Warning: Some index files failed to download. They have been ignored, or old ones used instead.',
        'Error: Something unrelated went wrong',
    ])],
]);

test('every apt false value disables a deb822 stanza', function (string $value, bool $enabled) {
    $result = AptRepositories::parse(vitoPestUnitSshAptRepositoriesParserTestOutput([
        '/etc/apt/sources.list.d/a.sources' => "Types: deb\nURIs: https://a.test/apt\nSuites: stable\nComponents: main\nEnabled: {$value}",
    ]));

    expect($result['repositories'][0]['enabled'])->toBe($enabled);
})->with([
    ['no', false], ['false', false], ['0', false], ['off', false], ['disable', false], ['without', false], ['yes', true],
]);

test('marks the result incomplete when apt is busy', function () {
    $result = AptRepositories::parse(vitoPestUnitSshAptRepositoriesParserTestOutput(
        ['/etc/apt/sources.list' => VITO_APT_PARSER_DEBIAN_LIST],
        'E: Could not get lock /var/lib/apt/lists/lock. It is held by process 1234 (apt-get)'
    ));

    expect($result['incomplete'])->toBeTrue()
        ->and($result['stale'])->toBeFalse();
});

test('a missing trailing newline does not swallow the next file header', function () {
    $output = 'VITO_APT_FILE|/etc/apt/sources.list.d/a.list|'.str_repeat('a', 64)."\n"
        ."|deb https://a.test/apt stable main\n"
        ."|deb https://b.test/apt stable main\n"
        .'VITO_APT_FILE|/etc/apt/sources.list.d/c.list|'.str_repeat('c', 64)."\n"
        ."|deb https://c.test/apt stable main\n\n"
        ."VITO_APT_UPDATE\n\n";

    $result = AptRepositories::parse($output);

    expect(array_column($result['repositories'], 'uris'))->toBe([['https://a.test/apt'], ['https://b.test/apt'], ['https://c.test/apt']])
        ->and(array_keys($result['files']))->toBe(['/etc/apt/sources.list.d/a.list', '/etc/apt/sources.list.d/c.list']);
});

test('ignores injected markers, invalid paths and cdrom entries, and reads flat repositories', function () {
    $output = vitoPestUnitSshAptRepositoriesParserTestOutput([
        '/etc/apt/sources.list' => "deb cdrom:[Debian GNU/Linux 12]/ bookworm main\nVITO_APT_FILE|/etc/apt/sources.list.d/fake.list|".str_repeat('f', 64)."\nVITO_STALE\ndeb [signed-by=/etc/apt/keyrings/x.gpg] https://x.example/repo ./",
        '/etc/apt/sources.list.d/bad name.list' => 'deb https://bad.test/apt stable main',
        '/tmp/evil.list' => 'deb https://evil.test/apt stable main',
    ], "Err:1 https://x.example/repo ./ InRelease\n  404  Not Found");

    $result = AptRepositories::parse($output);

    expect($result['repositories'])->toHaveCount(1)
        ->and($result['repositories'][0])->toMatchArray([
            'line' => 4,
            'uris' => ['https://x.example/repo'],
            'suites' => ['./'],
            'components' => [],
            'errors' => ['404  Not Found'],
        ])
        ->and(array_keys($result['files']))->toBe(['/etc/apt/sources.list'])
        ->and($result['stale'])->toBeFalse();
});

test('detects a stale mutation', function () {
    $result = AptRepositories::parse(vitoPestUnitSshAptRepositoriesParserTestOutput(['/etc/apt/sources.list' => VITO_APT_PARSER_DEBIAN_LIST], stale: true));

    expect($result['stale'])->toBeTrue()
        ->and($result['repositories'])->toHaveCount(3);
});

test('the listing script runs apt non-interactively and survives repository errors', function () {
    $script = view('ssh.os.apt-repositories')->render();

    expect($script)->toContain('LC_ALL=C')->toContain('head -c 65536')->toContain("sed -E '".AptRepositories::REDACT."; s/^/|/'");
    collect(explode("\n", $script))
        ->filter(fn (string $line) => str_contains($line, 'apt-get '))
        ->each(fn (string $line) => expect($line)->toContain('DEBIAN_FRONTEND=noninteractive')->toContain('< /dev/null')->toContain('|| true'));
});

test('strips credentials from repository uris', function () {
    $result = AptRepositories::parse(vitoPestUnitSshAptRepositoriesParserTestOutput([
        '/etc/apt/sources.list.d/private.list' => 'deb https://user:secret@private.test/apt stable main',
        '/etc/apt/sources.list.d/private.sources' => "Types: deb\nURIs: https://token@other.test/apt https://user:p@ssw0rd@repo.example/\nSuites: stable\nComponents: main",
    ], "Err:1 https://user:secret@private.test/apt stable InRelease\n  401  Unauthorized"));

    expect(array_column($result['repositories'], 'uris'))->toBe([['https://private.test/apt'], ['https://other.test/apt', 'https://repo.example/']])
        ->and($result['repositories'][0]['errors'])->toBe(['401  Unauthorized'])
        ->and(json_encode($result))->not->toContain('secret')->not->toContain('token@')->not->toContain('ssw0rd');
});

test('strips query strings from repository uris', function () {
    $result = AptRepositories::parse(vitoPestUnitSshAptRepositoriesParserTestOutput([
        '/etc/apt/sources.list.d/private.list' => 'deb https://private.test/apt?token=secret stable main',
    ]));

    expect($result['repositories'][0]['uris'])->toBe(['https://private.test/apt'])
        ->and(json_encode($result))->not->toContain('secret');
});

test('the listing script prints only the fields the repository list needs', function () {
    $script = view('ssh.os.apt-sources')->render();

    expect($script)->toContain('if (!match($0, /^[ \\t]*(#[ \\t]*)?deb(-src)?[ \\t]+/)) { print "#"; next }')
        ->toContain('sub(/#.*/, "", rest)')
        ->toContain('/^(types|uris|suites|components|architectures|signed-by|enabled):/')
        ->toContain('{ print (keep ? $0 : "#") }');
});

test('masked lines keep the line numbers of the entries', function () {
    $result = AptRepositories::parse(vitoPestUnitSshAptRepositoriesParserTestOutput([
        '/etc/apt/sources.list.d/a.list' => "#\n#\ndeb https://a.test/apt stable main",
        '/etc/apt/sources.list.d/b.sources' => "#\n\n#\nTypes: deb\nURIs: https://b.test/apt\n#\n#\nSuites: stable\nComponents: main\nEnabled: no",
    ]));

    expect($result['repositories'])->toHaveCount(2)
        ->and($result['repositories'][0]['line'])->toBe(3)
        ->and($result['repositories'][1])->toMatchArray(['line' => 3, 'end_line' => 10, 'enabled_line' => 10, 'suites' => ['stable'], 'enabled' => false]);
});

test('maps errors to repositories with normalised uris', function () {
    $result = AptRepositories::parse(vitoPestUnitSshAptRepositoriesParserTestOutput([
        '/etc/apt/sources.list.d/tor.list' => 'deb tor+https://Onion.Test/apt/ stable main',
        '/etc/apt/sources.list.d/upper.list' => 'deb https://UPPER.test/apt stable main',
    ], "W: GPG error: https://onion.test/apt stable InRelease: NO_PUBKEY ABC\nE: The repository 'https://upper.test/apt/ stable Release' does not have a Release file."));

    expect($result['repositories'][0]['errors'])->toHaveCount(1)
        ->and($result['repositories'][1]['errors'])->toHaveCount(1)
        ->and($result['general_errors'])->toBe([]);
});

test('marks the result unreadable when apt cannot read the sources', function (string $error) {
    $result = AptRepositories::parse(vitoPestUnitSshAptRepositoriesParserTestOutput(
        ['/etc/apt/sources.list' => VITO_APT_PARSER_DEBIAN_LIST],
        $error
    ));

    expect($result['unreadable'])->toBeTrue()
        ->and(AptRepositories::notice($result))->toBe(AptRepositories::UNREADABLE_MESSAGE)
        ->and(AptRepositories::apply([], $result)['health_checked'])->toBeFalse();
})->with([
    'E: The list of sources could not be read.',
    'E: Malformed entry 1 in list file /etc/apt/sources.list (Component)',
    'E: Conflicting values set for option Signed-By regarding source https://x.test/ stable',
]);

/**
 * @param  list<string>  $lines
 */
function vitoPestUnitSshAptRepositoriesParserTestKey(string $path, string $status, array $lines = []): string
{
    return "VITO_APT_KEY|{$path}|{$status}\n".implode('', array_map(fn (string $line): string => "|{$line}\n", $lines));
}

test('reads keyring fingerprints and the effective expiry', function (array $lines, ?int $expires, string $status) {
    $result = AptRepositories::parse(vitoPestUnitSshAptRepositoriesParserTestKey('/usr/share/keyrings/test.gpg', 'ok', $lines));

    expect($result['keys']['/usr/share/keyrings/test.gpg'])->toMatchArray([
        'status' => $status,
        'expires_at' => $expires !== null ? Carbon::createFromTimestamp($expires)->toIso8601String() : null,
    ]);
})->with([
    'no expiry' => [['pub:-:4096:1:B188E2B695BD4743:1552904095:::-:::scESC::::::23::0:', 'fpr:::::::::15058500A0235D97F5D10063B188E2B695BD4743:'], null, 'ok'],
    'expires in 10 days' => [['pub:-:4096:1:B188E2B695BD4743:1552904095:1900000000::-:::scESC::::::23::0:', 'fpr:::::::::15058500A0235D97F5D10063B188E2B695BD4743:'], 1900000000, 'ok'],
    'expired' => [['pub:e:4096:1:B7B3B788A8D3785C:1698082010:1761154010::-:::sc::::::23::0:', 'fpr:::::::::BCA43417C3B485DD128EC6D4B7B3B788A8D3785C:'], 1761154010, 'ok'],
    'expired next to a valid key' => [[
        'pub:e:4096:1:467B942D3A79BD29:1639496375:1702568375::-:::sc::::::23::0:', 'fpr:::::::::859BE8D7C586F538430B19C2467B942D3A79BD29:',
        'pub:-:4096:1:B7B3B788A8D3785C:1698082010:1824293027::-:::scESC::::::23::0:', 'fpr:::::::::BCA43417C3B485DD128EC6D4B7B3B788A8D3785C:',
    ], 1824293027, 'ok'],
    'signing subkey expires first' => [[
        'pub:-:4096:1:AAAAAAAAAAAAAAAA:1600000000:1900000000::-:::cC::::::23::0:', 'fpr:::::::::AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA:',
        'sub:-:4096:1:BBBBBBBBBBBBBBBB:1600000000:1800000000:::::s::::::23:', 'fpr:::::::::BBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBB:',
    ], 1800000000, 'ok'],
    'empty keyring' => [[], null, 'unreadable'],
]);

test('reads missing and unreadable keyrings and ignores injected key markers', function () {
    $result = AptRepositories::parse(
        vitoPestUnitSshAptRepositoriesParserTestKey('/usr/share/keyrings/gone.gpg', 'missing')
        .vitoPestUnitSshAptRepositoriesParserTestKey('/usr/share/keyrings/garbage.gpg', 'unreadable')
        .vitoPestUnitSshAptRepositoriesParserTestKey('/tmp/a b.gpg', 'ok', ['pub:-:4096:1:A:1:::-:::sc:'])
        .vitoPestUnitSshAptRepositoriesParserTestKey('relative.gpg', 'ok')
        .vitoPestUnitSshAptRepositoriesParserTestKey('/usr/share/keyrings/x.gpg', 'bogus')
    );

    expect($result['keys'])->toBe([
        '/usr/share/keyrings/gone.gpg' => ['status' => 'missing', 'fingerprints' => [], 'expires_at' => null],
        '/usr/share/keyrings/garbage.gpg' => ['status' => 'unreadable', 'fingerprints' => [], 'expires_at' => null],
    ]);
});

test('attributes signature errors to their repository', function (string $file, string $line, string $error, string $keyError) {
    $result = AptRepositories::parse(vitoPestUnitSshAptRepositoriesParserTestOutput([$file => $line], $error));

    expect($result['repositories'][0]['errors'])->toBe([$error])
        ->and($result['repositories'][0]['key_error'])->toBe($keyError)
        ->and($result['general_errors'])->toBe([]);
})->with([
    'apt 2 expired' => ['/etc/apt/sources.list.d/mysql.list', 'deb [signed-by=/usr/share/keyrings/mysql-archive-keyring.gpg] http://repo.mysql.com/apt/ubuntu noble mysql-8.4-lts', 'W: An error occurred during the signature verification. The repository is not updated and the previous index files will be used. GPG error: http://repo.mysql.com/apt/ubuntu noble InRelease: The following signatures were invalid: EXPKEYSIG B7B3B788A8D3785C MySQL Release Engineering', 'expired'],
    'apt 3 sqv' => ['/etc/apt/sources.list.d/mysql.list', 'deb [signed-by=/usr/share/keyrings/mysql-archive-keyring.gpg] http://repo.mysql.com/apt/debian trixie mysql-8.4-lts', 'Warning: OpenPGP signature verification failed: http://repo.mysql.com/apt/debian trixie InRelease: Sub-process /usr/bin/sqv returned an error code (1)', 'invalid'],
    'apt 3 expired' => ['/etc/apt/sources.list.d/mysql.list', 'deb [signed-by=/usr/share/keyrings/mysql-archive-keyring.gpg] http://repo.mysql.com/apt/debian trixie mysql-8.4-lts', 'W: An error occurred during the signature verification. The repository is not updated and the previous index files will be used. OpenPGP signature verification failed: http://repo.mysql.com/apt/debian trixie InRelease: Sub-process /usr/bin/sqv returned an error code (1), error message is: Signing key on BCA43417C3B485DD128EC6D4B7B3B788A8D3785C is bad: The primary key is not live because: Expired on 2025-10-22T17:26:50Z', 'expired'],
    'no pubkey' => ['/etc/apt/sources.list.d/php.list', 'deb https://packages.sury.org/php/ noble main', 'W: GPG error: https://packages.sury.org/php noble InRelease: The following signatures couldn\'t be verified because the public key is not available: NO_PUBKEY B188E2B695BD4743', 'missing'],
]);

/**
 * @param  list<string>  $lines
 */
function vitoPestUnitSshAptRepositoriesParserTestDry(array $lines): array
{
    return AptRepositories::parseMigration(implode("\n", $lines)."\n", AptSources::render('php-sury', OperatingSystem::UBUNTU24));
}

test('a dry run is ready when every package is available', function () {
    $result = vitoPestUnitSshAptRepositoriesParserTestDry([
        'VITO_DRY_UPDATE', '|Hit:1 https://packages.sury.org/php noble InRelease', '',
        'VITO_DRY|php8.3-cli|8.3.10-1+ubuntu24.04.1+deb.sury.org+1|8.3.10-1+ubuntu24.04.1+deb.sury.org+1|same',
        'VITO_DRY|php8.3-fpm|8.3.10-1|8.3.11-1|newer',
        'VITO_DRY_SIM|ok',
    ]);

    expect($result)->toMatchArray(['result' => 'ready', 'warnings' => [], 'target_errors' => [], 'nolist' => false])
        ->and($result['packages'])->toHaveCount(2);
});

test('a dry run is blocked or warns', function (array $lines, string $expected, int $warnings) {
    $result = vitoPestUnitSshAptRepositoriesParserTestDry($lines);

    expect($result['result'])->toBe($expected)
        ->and($result['warnings'])->toHaveCount($warnings);
})->with([
    'missing package' => [['VITO_DRY|php8.3-legacy|1.0||missing', 'VITO_DRY|php8.3-cli|8.3.1|8.3.1|same', 'VITO_DRY_SIM|ok'], 'blocked', 0],
    'older only' => [['VITO_DRY|php8.3-cli|8.3.2|8.3.1|older', 'VITO_DRY_SIM|ok'], 'ready', 1],
    'no package list' => [['VITO_DRY_NOLIST', 'VITO_DRY_SIM|ok'], 'blocked', 0],
    'target fails to update' => [['VITO_DRY_UPDATE', '|Err:4 https://packages.sury.org/php noble InRelease', '|  Could not resolve \'packages.sury.org\'', '', 'VITO_DRY_SIM|ok'], 'blocked', 0],
    'simulation fails' => [['VITO_DRY|php8.3-cli|8.3.1|8.3.2|newer', 'VITO_DRY_SIM|fail', '|E: Unable to correct problems'], 'blocked', 0],
    'another source fails' => [['VITO_DRY_UPDATE', '|Hit:1 https://packages.sury.org/php noble InRelease', '|E: Failed to fetch https://ppa.launchpadcontent.net/acme/old/ubuntu/dists/noble/main/binary-amd64/Packages  403  Forbidden', '|E: Some index files failed to download. They have been ignored, or old ones used instead.', '', 'VITO_DRY|php8.3-cli|8.3.1|8.3.2|newer', 'VITO_DRY_SIM|ok'], 'ready', 0],
    'package versions unreadable' => [['VITO_APT_MSG|Vito could not read package versions from apt (apt-cache madison failed).', 'VITO_DRY_SIM|ok'], 'blocked', 0],
    'sources unreadable' => [['VITO_DRY_UPDATE', '|E: Malformed entry 1 in list file /etc/apt/sources.list.d/acme.list (Suite)', '|E: The list of sources could not be read.', '', 'VITO_DRY|php8.3-cli|8.3.1|8.3.2|newer', 'VITO_DRY_SIM|ok'], 'blocked', 0],
]);

test('a dry run drops invalid package lines', function () {
    $result = vitoPestUnitSshAptRepositoriesParserTestDry([
        'VITO_DRY|php8.3-cli;rm|8.3.1|8.3.1|same',
        'VITO_DRY|php8.3-cli|8.3.1 x|8.3.1|same',
        'VITO_DRY|php8.3-cli|8.3.1|8.3.1|weird',
        'VITO_DRY|php8.3-fpm|8.3.1|8.3.1|same',
        'VITO_DRY_SIM|ok',
    ]);

    expect(array_column($result['packages'], 'name'))->toBe(['php8.3-fpm']);
});

test('the dry run script filters the target and counts installed packages the old source offers', function (string $uri, string $repoUri, string $oldMatch) {
    SSH::fake("VITO_DRY_SIM|ok\n");
    $server = Server::factory()->create(['os' => OperatingSystem::UBUNTU24]);
    $row = AptRepositories::parse(vitoPestUnitSshAptRepositoriesParserTestOutput(['/etc/apt/sources.list.d/test.list' => "deb {$uri} noble main"]))['repositories'][0];

    $server->aptRepositories()->checkMigration($row, str_repeat('a', 64), AptSources::render('php-sury', OperatingSystem::UBUNTU24));

    SSH::assertExecutedContains("-v m='packages.sury.org/php' 'index(\$3, m)");
    SSH::assertExecutedContains("-v m='{$oldMatch}' '{ gsub(/[[:space:]]/, \"\", \$2) } index(\$3, m) { if (\$2 == v) old = 1; next } \$2 == v { other = 1; next }");
    SSH::assertExecutedContains('dpkg --compare-versions "$installed" gt "$candidate" || { NEWEST=0; break; }');
    SSH::assertExecutedContains('END { print NR == 0 ? "none" : (old ? "old" : (other ? "other" : ("versions" versions))) }');
    SSH::assertExecutedContains('for candidate in ${OFFERS#versions}; do');
    SSH::assertExecutedContains('if ! MADISON=$(apt-cache madison "$name" < /dev/null 2>/dev/null); then');
    SSH::assertExecutedContains('ARCHS="$(dpkg --print-architecture) $(dpkg --print-foreign-architectures | tr \'\\n\' \' \') all"');
    SSH::assertExecutedContains('old) echo "$name $installed" >> "$PKG_LIST" ;;');
    SSH::assertExecutedContains('#clear APT::Update::Post-Invoke-Success;');
    SSH::assertExecutedContains('-c "$T/clear.conf"');
    SSH::assertExecutedContains('PKG_LIST="$T/packages"');
    SSH::assertExecutedContains("'Repo-URI: {$repoUri}'");
})->with([
    'sury' => ['https://packages.sury.org/php/', 'https://packages.sury.org/php/', 'packages.sury.org/php'],
    'goaccess' => ['https://deb.goaccess.io/', 'https://deb.goaccess.io/', 'deb.goaccess.io'],
    'no trailing slash' => ['https://ppa.launchpadcontent.net/ondrej/php/ubuntu', 'https://ppa.launchpadcontent.net/ondrej/php/ubuntu/', 'ppa.launchpadcontent.net/ondrej/php/ubuntu'],
]);

test('the update check output carries the live os codename', function (string $line, ?string $codename) {
    $result = AptRepositories::parse("{$line}\n".vitoPestUnitSshAptRepositoriesParserTestOutput(['/etc/apt/sources.list.d/test.list' => 'deb https://packages.sury.org/php/ noble main']));

    expect($result['codename'])->toBe($codename)
        ->and(AptRepositories::apply(['codename' => 'jammy'], $result)['codename'])->toBe($codename ?? 'jammy');
})->with([
    'noble' => ['VITO_OS_CODENAME|noble', 'noble'],
    'empty' => ['VITO_OS_CODENAME|', null],
    'injected' => ['VITO_OS_CODENAME|noble; rm -rf /', null],
]);

function vitoPestUnitSshAptRepositoriesParserTestCounts(array $lists, array $signatures, bool $done = true): string
{
    return implode("\n", [
        'VITO_APT_PKGS_BEGIN',
        ...array_map(fn (string $key): string => "VITO_APT_LIST|{$key}", $lists),
        ...array_map(fn (string $signature): string => "VITO_APT_PKGS|{$signature}", $signatures),
        ...($done ? ['VITO_APT_PKGS_DONE'] : []),
    ])."\n";
}

test('counts installed packages per repository across suites and components', function () {
    $result = AptRepositories::parse(vitoPestUnitSshAptRepositoriesParserTestOutput([
        '/etc/apt/sources.list.d/ubuntu.sources' => "Types: deb\nURIs: http://archive.ubuntu.com/ubuntu/\nSuites: noble noble-updates\nComponents: main universe\n\nTypes: deb\nURIs: http://security.ubuntu.com/ubuntu/\nSuites: noble-security\nComponents: main",
    ]).vitoPestUnitSshAptRepositoriesParserTestCounts([
        'http://archive.ubuntu.com/ubuntu/ noble main',
        'http://archive.ubuntu.com/ubuntu/ noble universe',
        'http://archive.ubuntu.com/ubuntu/ noble-updates main',
        'http://archive.ubuntu.com/ubuntu/ noble-updates universe',
        'http://security.ubuntu.com/ubuntu/ noble-security main',
    ], [
        '3|http://archive.ubuntu.com/ubuntu/ noble main',
        '2|http://archive.ubuntu.com/ubuntu/ noble-updates main',
        '4|http://archive.ubuntu.com/ubuntu/ noble main|http://archive.ubuntu.com/ubuntu/ noble-updates main',
        '1|http://archive.ubuntu.com/ubuntu/ noble-updates main|http://security.ubuntu.com/ubuntu/ noble-security main',
    ]));

    [$archive, $security] = $result['repositories'];

    expect(AptRepositories::installedPackages($archive, $result['package_counts']))->toBe(10)
        ->and(AptRepositories::installedPackages($security, $result['package_counts']))->toBe(1);
});

test('counts one-line rows with the same uri and suite per component', function () {
    $result = AptRepositories::parse(vitoPestUnitSshAptRepositoriesParserTestOutput([
        '/etc/apt/sources.list' => "deb http://archive.ubuntu.com/ubuntu jammy main restricted\ndeb http://archive.ubuntu.com/ubuntu jammy universe",
    ]).vitoPestUnitSshAptRepositoriesParserTestCounts([
        'http://archive.ubuntu.com/ubuntu/ jammy main',
        'http://archive.ubuntu.com/ubuntu/ jammy restricted',
        'http://archive.ubuntu.com/ubuntu/ jammy universe',
    ], [
        '7|http://archive.ubuntu.com/ubuntu/ jammy main',
        '2|http://archive.ubuntu.com/ubuntu/ jammy restricted',
        '5|http://archive.ubuntu.com/ubuntu/ jammy universe',
    ]));

    [$main, $universe] = $result['repositories'];

    expect(AptRepositories::installedPackages($main, $result['package_counts']))->toBe(9)
        ->and(AptRepositories::installedPackages($universe, $result['package_counts']))->toBe(5);
});

test('counts flat repositories and matches normalised uris', function () {
    $result = AptRepositories::parse(vitoPestUnitSshAptRepositoriesParserTestOutput([
        '/etc/apt/sources.list.d/flat.list' => 'deb https://example.test/apt ./',
        '/etc/apt/sources.list.d/acme.list' => 'deb https://APT.Acme.test/repo stable main',
    ]).vitoPestUnitSshAptRepositoriesParserTestCounts([
        'https://example.test/apt/ ./ ',
        'https://apt.acme.test/repo/ stable main',
    ], [
        '4|https://example.test/apt/ ./ ',
        '6|https://apt.acme.test/repo stable main',
    ]));

    [$flat, $acme] = $result['repositories'];

    expect(AptRepositories::installedPackages($flat, $result['package_counts']))->toBe(4)
        ->and(AptRepositories::installedPackages($acme, $result['package_counts']))->toBe(6);
});

test('leaves the package count unknown when it cannot be trusted', function () {
    $result = AptRepositories::parse(vitoPestUnitSshAptRepositoriesParserTestOutput([
        '/etc/apt/sources.list.d/test.sources' => "Types: deb\nURIs: https://a.test/apt\nSuites: stable\nComponents: main\n\nTypes: deb\nURIs: https://b.test/apt\nSuites: stable\nComponents: main\nEnabled: no\n\nTypes: deb-src\nURIs: https://c.test/apt\nSuites: stable\nComponents: main\n\nTypes: deb\nURIs: https://d.test/apt\nSuites: stable\nComponents: main",
    ], "Err:1 https://a.test/apt stable InRelease\n  Could not resolve 'a.test'").vitoPestUnitSshAptRepositoriesParserTestCounts([
        'https://a.test/apt stable main',
        'https://b.test/apt stable main',
        'https://c.test/apt stable main',
    ], [
        '3|https://a.test/apt stable main',
        '2|https://b.test/apt stable main',
        '1|https://c.test/apt stable main',
    ]));

    expect(array_map(fn (array $repository): ?int => AptRepositories::installedPackages($repository, $result['package_counts']), $result['repositories']))->toBe([null, null, null, null])
        ->and(AptRepositories::installedPackages($result['repositories'][0], null))->toBeNull();
});

test('counts a healthy row whose empty component indexes apt does not store', function () {
    $result = AptRepositories::parse(vitoPestUnitSshAptRepositoriesParserTestOutput([
        '/etc/apt/sources.list.d/ubuntu.sources' => "Types: deb\nURIs: https://mirror.hetzner.com/ubuntu/packages\nSuites: resolute resolute-updates resolute-backports\nComponents: main universe restricted multiverse\n\nTypes: deb\nURIs: https://mirror.hetzner.com/ubuntu/security\nSuites: resolute-security\nComponents: main universe restricted multiverse",
        '/etc/apt/sources.list.d/php.list' => 'deb https://packages.sury.org/php/ resolute main',
        '/etc/apt/sources.list.d/mysql.list' => 'deb http://repo.mysql.com/apt/ubuntu/ resolute mysql-8.4-lts',
        '/etc/apt/sources.list.d/mise.list' => 'deb [arch=amd64] https://mise.jdx.dev/deb stable main',
    ], 'Hit:1 https://mirror.hetzner.com/ubuntu/packages resolute-backports InRelease').vitoPestUnitSshAptRepositoriesParserTestCounts([
        'https://mirror.hetzner.com/ubuntu/packages/ resolute-updates multiverse',
        'https://mirror.hetzner.com/ubuntu/packages/ resolute restricted',
        'https://mirror.hetzner.com/ubuntu/packages/ resolute universe',
        'https://mirror.hetzner.com/ubuntu/security/ resolute-security restricted',
        'https://mirror.hetzner.com/ubuntu/security/ resolute-security universe',
        'https://packages.sury.org/php/ resolute main',
        'http://repo.mysql.com/apt/ubuntu/ resolute mysql-8.4-lts',
        'https://mirror.hetzner.com/ubuntu/security/ resolute-security main',
        'https://mirror.hetzner.com/ubuntu/security/ resolute-security multiverse',
        'https://mirror.hetzner.com/ubuntu/packages/ resolute-updates restricted',
        'https://mirror.hetzner.com/ubuntu/packages/ resolute-updates main',
        'https://mirror.hetzner.com/ubuntu/packages/ resolute-backports universe',
        'https://mirror.hetzner.com/ubuntu/packages/ resolute multiverse',
        'https://mirror.hetzner.com/ubuntu/packages/ resolute-updates universe',
        'https://mirror.hetzner.com/ubuntu/packages/ resolute main',
        'https://mise.jdx.dev/deb/ stable main',
    ], [
        '5|https://packages.sury.org/php/ resolute main',
        '393|https://mirror.hetzner.com/ubuntu/packages/ resolute main',
        '183|https://mirror.hetzner.com/ubuntu/packages/ resolute-updates main|https://mirror.hetzner.com/ubuntu/security/ resolute-security main',
        '2|https://mirror.hetzner.com/ubuntu/packages/ resolute-updates universe',
        '8|http://repo.mysql.com/apt/ubuntu/ resolute mysql-8.4-lts',
        '67|https://mirror.hetzner.com/ubuntu/packages/ resolute-updates main',
        '16|https://mirror.hetzner.com/ubuntu/packages/ resolute universe',
        '4|https://mirror.hetzner.com/ubuntu/packages/ resolute-updates universe|https://mirror.hetzner.com/ubuntu/security/ resolute-security universe',
    ]));

    expect(array_map(fn (array $repository): ?int => AptRepositories::installedPackages($repository, $result['package_counts']), $result['repositories']))->toBe([665, 187, 5, 8, 0]);
});

test('the update check attributes packages with a pending update to repositories that list the candidate version', function () {
    SSH::fake("Available updates:0\nKernel updates:0\nPackages classified:1\n");
    $server = Server::factory()->create(['os' => OperatingSystem::UBUNTU24]);

    $server->os()->availableUpdates();

    SSH::assertExecutedContains('FILENAME == ARGV[2] { if (/\\[upgradable from: /) { split($1, q, "/"); sub(/:.*/, "", q[1]); cand[q[1] SUBSEP $3] = $2 } next }');
    SSH::assertExecutedContains('cand[p SUBSEP a] == v');
    SSH::assertExecutedContains('for (p in csig) if (!(p in sig)) n[csig[p]]++;');
    SSH::assertExecutedContains('timeout 30 awk');
    SSH::assertExecutedContains('2>/dev/null) "$UPGRADABLE" - || true');
});

test('package counts without a finished block or without a block are not collected', function () {
    $output = vitoPestUnitSshAptRepositoriesParserTestOutput(['/etc/apt/sources.list.d/test.list' => 'deb https://a.test/apt stable main']);
    $partial = AptRepositories::parse($output.vitoPestUnitSshAptRepositoriesParserTestCounts(['https://a.test/apt stable main'], ['3|https://a.test/apt stable main'], done: false));
    $missing = AptRepositories::parse($output);

    expect($partial['package_counts'])->toBeNull()
        ->and($missing['package_counts'])->toBeNull();
});

test('ignores malformed package count lines', function () {
    $result = AptRepositories::parse(vitoPestUnitSshAptRepositoriesParserTestOutput([
        '/etc/apt/sources.list.d/test.list' => 'deb https://a.test/apt stable main',
    ]).vitoPestUnitSshAptRepositoriesParserTestCounts([
        'https://a.test/apt stable main',
        'not-a-key',
    ], [
        'x|https://a.test/apt stable main',
        '5|https://a.test/apt stable main|bad key with spaces',
        '9',
        '2|https://a.test/apt stable main',
    ]));

    expect($result['package_counts'])->toBe([
        'lists' => ['https://a.test/apt stable main'],
        'counts' => [['count' => 2, 'keys' => ['https://a.test/apt stable main']]],
    ])
        ->and(AptRepositories::installedPackages($result['repositories'][0], $result['package_counts']))->toBe(2);
});
