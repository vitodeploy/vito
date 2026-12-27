<?php

use App\Actions\Backup\RunBackup;
use App\Enums\BackupFileStatus;
use App\Enums\BackupType;
use App\Enums\DeploymentStatus;
use App\Enums\EnvironmentDeploymentStatus;
use App\Exceptions\AddressNotAllowed;
use App\Facades\FTP;
use App\Facades\SFTP;
use App\Facades\SSH;
use App\Jobs\Component\DeleteComponentJob;
use App\Jobs\Component\InstallComponentJob;
use App\Jobs\EnvironmentDeployment\StartEnvironmentDeploymentJob;
use App\Jobs\Site\CreateJob;
use App\Models\Backup;
use App\Models\BackupFile;
use App\Models\Component;
use App\Models\EnvironmentDeployment;
use App\Models\NotificationChannel;
use App\Models\Server;
use App\Models\ServerProvider;
use App\Models\SourceControl;
use App\Models\StorageProvider;
use App\Models\User;
use App\Notifications\BackupFailed;
use App\StorageProviders\S3;
use App\Support\HostResolver;
use App\Support\OutboundAddress;
use App\Support\Testing\HostResolverFake;
use App\Support\Testing\SSHFake;
use Aws\AwsClient;
use Aws\Ec2\Ec2Client;
use Aws\Handler\Guzzle\GuzzleHandler;
use Aws\Lightsail\LightsailClient;
use Aws\S3\S3Client;
use GuzzleHttp\Client;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Promise\FulfilledPromise;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Psr7\Response as PsrResponse;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use phpseclib3\Exception\UnableToConnectException;
use Psr\Http\Message\RequestInterface;

uses(RefreshDatabase::class);

beforeEach(function () {
    Http::preventStrayRequests();
    $this->member = User::factory()->create(['is_admin' => false]);
    $this->member->ensureHasDefaultProject();
    $this->member->refresh();
});

/**
 * @return array<string, mixed>
 */
function connectionInput(string $provider, string $address): array
{
    $parts = parse_url($address);
    $host = ['host' => trim($parts['host'] ?? '', '[]'), 'port' => $parts['port'] ?? 21, 'path' => '/', 'username' => 'u', 'password' => 'p'];

    return ['provider' => $provider, 'name' => 'x', 'global' => true, ...match ($provider) {
        'slack', 'discord' => ['webhook_url' => $address],
        'gitea', 'gitlab' => ['token' => 't', 'url' => $address.'/'],
        's3' => ['api_url' => $address, 'key' => 'k', 'secret' => 's', 'region' => 'us-east-1', 'bucket' => 'b'],
        'ftp' => [...$host, 'ssl' => false, 'passive' => true],
        'sftp' => $host,
        'proxmox' => ['api_url' => str_replace('http://', 'https://', $address), 'token_id' => 'a@pve!b', 'token_secret' => 's', 'template_ubuntu_24' => 9000],
    }];
}

function connectionRoute(string $provider): string
{
    return route(match ($provider) {
        'slack', 'discord' => 'notification-channels.store',
        'gitea', 'gitlab' => 'source-controls.store',
        's3', 'ftp', 'sftp' => 'storage-providers.store',
        'proxmox' => 'server-providers.store',
    });
}

function addressError(?User $owner, string $url, bool $publicOnly = false): ?string
{
    try {
        (new OutboundAddress($owner, $publicOnly))->httpOptions($url);
    } catch (AddressNotAllowed $e) {
        return $e->getMessage();
    }

    return null;
}

dataset('providers', ['slack', 'discord', 'gitea', 'gitlab', 's3', 'ftp', 'sftp', 'proxmox']);

test('a member cannot connect a provider to an internal address', function (string $provider, string $address) {
    Http::fake();
    FTP::fake();
    SFTP::fake();

    $this->actingAs($this->member)
        ->postJson(connectionRoute($provider), connectionInput($provider, $address))
        ->assertUnprocessable()
        ->assertJsonValidationErrorFor('provider');

    Http::assertNothingSent();
    FTP::assertNotConnected();
    SFTP::assertNotConnected();
})->with('providers')->with(['http://127.0.0.1:3000', 'http://169.254.169.254', 'http://10.0.0.5:3000', 'http://192.168.50.10']);

test('private networks need an admin or the setting', function (string $url) {
    $setting = 'ALLOW_PRIVATE_NETWORKS';

    expect(addressError($this->member, $url))->toContain($setting)
        ->and(addressError(null, $url))->toContain($setting)
        ->and(addressError($this->user, $url))->toBeNull()
        ->and(addressError($this->user, $url, publicOnly: true))->toContain('ALLOWED_LOCAL_ADDRESSES');

    config(['core.allow_private_networks' => true]);

    expect(addressError($this->member, $url))->toBeNull()
        ->and(addressError($this->member, $url, publicOnly: true))->toContain('ALLOWED_LOCAL_ADDRESSES');
})->with(['http://10.0.0.5', 'https://172.16.4.4', 'http://192.168.1.4:8080', 'http://100.64.0.9', 'http://[fd12::5]:3000']);

test('the Vito host itself needs an exact entry', function (string $url, string $entry) {
    config(['core.allow_private_networks' => true]);

    expect(addressError($this->user, $url))->toContain('belongs to the Vito host')->toContain('adding '.$entry.' to ALLOWED_LOCAL_ADDRESSES')
        ->and(addressError($this->member, $url))->toContain('ALLOWED_LOCAL_ADDRESSES');

    foreach ([substr($entry, 0, -1), $entry.'0', '127.0.0.0/8', '*', '*:3000', explode(':3000', $entry)[0]] as $other) {
        config(['core.allowed_local_addresses' => [$other]]);
        expect(addressError($this->user, $url))->not->toBeNull();
    }

    config(['core.allowed_local_addresses' => [$entry]]);

    expect(addressError($this->user, $url))->toBeNull()
        ->and(addressError($this->user, $url, publicOnly: true))->toBeNull()
        ->and(addressError($this->member, $url))->toBeNull();

    config(['core.allow_private_networks' => false]);

    expect(addressError($this->user, $url))->toBeNull()
        ->and(addressError($this->member, $url))->toBe('This address belongs to the Vito host itself. An instance admin can allow it by setting ALLOW_PRIVATE_NETWORKS=true.');

    config(['core.allowed_local_addresses' => []]);

    expect(addressError($this->member, $url))->toContain('to ALLOWED_LOCAL_ADDRESSES and setting ALLOW_PRIVATE_NETWORKS=true')->not->toContain($entry);
})->with([
    'loopback' => ['http://127.0.0.1:3000', '127.0.0.1:3000'],
    'name' => ['http://localhost:3000', '127.0.0.1:3000'],
    'own address' => ['http://192.168.50.10:3000', '192.168.50.10:3000'],
    'ipv6' => ['http://[0:0:0:0:0:0:0:1]:3000', '[::1]:3000'],
]);

test('a listed ipv6 address matches in every notation', function (string $entry, bool $allowed) {
    config(['core.allowed_local_addresses' => [$entry]]);

    expect(addressError($this->user, 'http://[::1]:3000') === null)->toBe($allowed);
})->with([
    'expanded' => ['[0:0:0:0:0:0:0:1]:3000', true],
    'other port' => ['[0:0:0:0:0:0:0:1]:3001', false],
    'no brackets' => ['::1:3000', false],
    'range' => ['[::1/128]:3000', false],
]);

test('metadata and link local addresses are refused even when listed', function (string $host) {
    config(['core.allow_private_networks' => true, 'core.allowed_local_addresses' => [$host.':80']]);

    expect(addressError($this->user, 'http://'.$host))->toBe('This address cannot be used.');
})->with([
    '169.254.169.254', '169.254.170.2', '100.100.100.200', '168.63.129.16', '192.0.0.192', '0.0.0.0',
    '[fd00:ec2::254]', '[fd20:ce::254]', '[fd00:c1::a9fe:a9fe]', '[fe80::1]', '[::ffff:169.254.169.254]', '[::a9fe:a9fe]', '[64:ff9b::a9fe:a9fe]', '[2002:a9fe:a9fe::]',
]);

test('restricted addresses stay refused for admins', function () {
    config(['core.restricted_ip_addresses' => ['10.9.0.0/16', '93.184.216.0/24']]);

    expect(addressError($this->user, 'http://10.9.1.1'))->toContain('ALLOWED_LOCAL_ADDRESSES')
        ->and(addressError($this->user, 'https://git.example.com'))->toContain('ALLOWED_LOCAL_ADDRESSES')
        ->and(addressError($this->user, 'http://10.8.1.1'))->toBeNull();

    config(['core.allowed_local_addresses' => ['93.184.216.34:443', '93.184.217.1:80']]);

    expect(addressError($this->member, 'https://git.example.com'))->toStartWith('This address is not public or is restricted.')->toContain('ALLOW_PRIVATE_NETWORKS')
        ->and(addressError($this->member, 'http://93.184.217.1'))->toBeNull();
});

test('a name is resolved again for every request and pinned to the checked address', function () {
    $dns = new HostResolverFake(['git.example.com' => ['93.184.216.34', '2606:4700::1111']]);
    $this->app->instance(HostResolver::class, $dns);
    $address = new OutboundAddress($this->member);

    expect($address->httpOptions('https://git.example.com/api')['curl'])
        ->toBe([CURLOPT_RESOLVE => ['git.example.com:443:93.184.216.34,[2606:4700::1111]']]);

    $dns->hosts['git.example.com'] = ['93.184.216.34', '10.0.0.5'];

    expect(fn () => $address->httpOptions('https://git.example.com/api'))->toThrow(AddressNotAllowed::class);
});

test('addresses that cannot be checked are refused', function (string $url) {
    expect(addressError($this->user, $url))->not->toBeNull();
})->with(['', 'git.example.com', 'ftp://git.example.com', 'http://user@git.example.com', 'http://é.example.com', 'http://%31%30.0.0.5']);

test('a name that only the configured proxy can resolve is left to the proxy', function () {
    $_SERVER['HTTPS_PROXY'] = 'http://proxy.example.com:3128';

    try {
        $options = (new OutboundAddress($this->member))->httpOptions('https://nothing.invalid');

        expect($options['curl'])->toBe([CURLOPT_RESOLVE => ['nothing.invalid:443:192.0.2.1']])
            ->and($options)->not->toHaveKey('proxy')
            ->and(addressError($this->member, 'https://10.0.0.5'))->toContain('ALLOW_PRIVATE_NETWORKS');
    } finally {
        unset($_SERVER['HTTPS_PROXY']);
    }
});

test('an ip address in another notation is not left to the proxy', function (string $host) {
    $this->app->instance(HostResolver::class, new HostResolverFake([$host => []]));
    $_SERVER['HTTP_PROXY'] = 'http://proxy.example.com:3128';

    try {
        expect(addressError($this->member, 'http://'.$host.':3000'))->toBe('Write the IP address in its normal form.');
    } finally {
        unset($_SERVER['HTTP_PROXY']);
    }
})->with(['0x7f000001', '0X7F000001', '0x7f.0x0.0x0.0x1', '0x7f.1', '0x7f000001.', '0xa9fea9fe', '2130706433']);

test('git urls cannot carry a query, a fragment or a user name', function (string $provider, string $url) {
    Http::fake();

    $this->actingAs($this->user)->postJson(route('source-controls.store'), [
        'provider' => $provider, 'name' => 'x', 'token' => 't', 'global' => true, 'url' => $url,
    ])->assertJsonValidationErrorFor('url');

    $stored = SourceControl::factory()->create(['provider' => $provider, 'user_id' => $this->user->id, 'url' => $url]);

    expect(fn () => $stored->provider()->connect())->toThrow(AddressNotAllowed::class);
    Http::assertNothingSent();
})->with(['gitea', 'gitlab'])->with(['https://git.example.com/x?y=1#/', 'https://git.example.com/#/', 'https://user@git.example.com/']);

test('redirects are followed on the same address only', function () {
    Http::fake([
        'https://git.example.com/api/v1/repos/search' => Http::response([]),
        'https://git.example.com/api/v1/repos/old/name' => Http::response('', 301, ['Location' => 'https://git.example.com/api/v1/repos/new/name']),
        'https://git.example.com/api/v1/repos/new/name' => Http::response(['full_name' => 'new/name']),
        'https://git.example.com/api/v1/user/repos*' => Http::response('', 302, ['Location' => 'http://127.0.0.1:3000/internal']),
        'http://127.0.0.1:3000/*' => Http::response([['full_name' => 'INTERNAL-MARKER']]),
    ]);
    $sourceControl = SourceControl::factory()->create(['provider' => 'gitea', 'user_id' => $this->member->id, 'url' => 'https://git.example.com/']);

    expect($sourceControl->getRepo('old/name'))->toBe(['full_name' => 'new/name']);

    $this->actingAs($this->member)
        ->getJson(route('source-controls.repos.nocache', $sourceControl))
        ->assertUnprocessable()
        ->assertJsonPath('message', 'The server redirects to http://127.0.0.1:3000. Use that address instead.');

    Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), '127.0.0.1'));
});

test('a name that does not resolve is a normal connection error', function () {
    expect(fn () => (new OutboundAddress($this->user))->httpOptions('http://nothing.invalid'))->toThrow(ConnectionException::class);
});

test('a refused address is named as the reason where a job or a check failed before', function () {
    $sourceControl = SourceControl::factory()->create(['provider' => 'gitlab', 'user_id' => $this->member->id, 'url' => 'http://10.0.0.5/']);
    $refused = AddressNotAllowed::because('The reason.');

    $this->actingAs($this->member)->getJson(route('source-controls.status', $sourceControl))->assertUnprocessable();
    expect(fn () => $sourceControl->provider()->deployHook('a/b', ['push'], 'x'))->toThrow(AddressNotAllowed::class);

    (new CreateJob($this->site))->failed($refused);
    expect($this->site->refresh()->last_error)->toBe('The reason.');

    $component = Component::factory()->create();
    (new InstallComponentJob($component->id, $component->server_id))->failed($refused);
    expect($component->refresh()->last_error)->toBe('The reason.');
    (new DeleteComponentJob($component->id, $component->server_id))->failed($refused);
    expect($component->refresh()->last_error)->toBe('The reason.');

    $run = EnvironmentDeployment::factory()->create(['status' => EnvironmentDeploymentStatus::RUNNING]);
    (new StartEnvironmentDeploymentJob($run->id))->failed($refused);
    expect($run->refresh()->last_error)->toBe('The reason.');
});

test('a refused proxmox connection shows the reason, a failed lookup does not end the installation', function () {
    $provider = ServerProvider::factory()->create(['provider' => 'proxmox', 'user_id' => $this->member->id, 'credentials' => [
        'api_url' => 'https://10.0.0.5:8006', 'token_id' => 'a@pve!b', 'token_secret' => 's', 'template_ubuntu_24' => 9000,
    ]]);

    expect(fn () => $provider->provider()->plans('pve'))->toThrow(AddressNotAllowed::class)
        ->and(fn () => $provider->provider()->regions())->toThrow(AddressNotAllowed::class);

    $provider->update(['credentials' => [...$provider->credentials, 'api_url' => 'https://nothing.invalid:8006']]);
    $server = Server::factory()->create(['provider' => 'proxmox', 'provider_id' => $provider->id, 'provider_data' => ['vmid' => 100, 'region' => 'pve']]);

    expect($server->provider()->isRunning())->toBeFalse();
});

test('a webhook address does not reach the log', function () {
    Log::spy();
    Http::fake(fn () => throw new ConnectionException('timeout for https://hooks.slack.com/services/SECRET'));

    $this->actingAs($this->member)->postJson(route('notification-channels.store'), connectionInput('slack', 'https://hooks.slack.com/services/SECRET'));

    Log::shouldHaveReceived('error')->once()->withArgs(fn (string $message, array $context): bool => ! str_contains($message.json_encode($context), 'SECRET'));
});

test('an s3 region cannot carry other host names', function (string $region) {
    $this->actingAs($this->member)
        ->postJson(route('storage-providers.store'), [...connectionInput('s3', 'https://93.184.216.34'), 'api_url' => '', 'region' => $region])
        ->assertJsonValidationErrorFor('region');
})->with(['x.eu-west-1.elb', 'x@attacker.example/']);

test('an error of the storage provider never becomes the content of the download', function () {
    SSH::fake();
    S3WithHandler::$handler = function (RequestInterface $request, array $options): PromiseInterface {
        $response = new PsrResponse($request->getMethod() === 'HEAD' ? 200 : 403, ['Content-Length' => '9']);

        if ($request->getMethod() === 'GET') {
            $options['on_headers']($response);
            fwrite($options['sink'], '<Error/>');
        }

        return new FulfilledPromise($response);
    };
    $download = backupOnS3($this->member, 'https://93.184.216.34')->backup->storage->provider()->download(BackupFile::query()->latest('id')->first());

    ob_start();
    try {
        expect($download['stream'])->toThrow(RuntimeException::class);
    } finally {
        $content = ob_get_clean();
    }

    expect($content)->toBe('');
});

test('a failed connection shows no transport details', function (string $provider) {
    Http::fake(fn () => throw new ConnectionException('cURL error 7: Failed to connect to 93.184.216.34 port 5432'));

    $response = $this->actingAs($this->member)
        ->postJson(connectionRoute($provider), connectionInput($provider, 'http://93.184.216.34:5432'))
        ->assertUnprocessable();

    expect($response->content())->not->toContain('port 5432');
})->with(['slack', 'discord', 'gitea', 'gitlab', 'proxmox']);

test('the panel shows the reason of a refused address', function () {
    $this->actingAs($this->member)
        ->from(route('source-controls'))
        ->post(route('source-controls.store'), connectionInput('gitea', 'http://10.0.0.5'))
        ->assertRedirect(route('source-controls'))
        ->assertSessionHasErrors('provider')
        ->assertSessionHas('error', fn (string $message): bool => str_contains($message, 'ALLOW_PRIVATE_NETWORKS'));
});

test('an existing channel that is refused shows the reason until it works again', function () {
    $channel = NotificationChannel::factory()->create([
        'provider' => 'slack', 'user_id' => $this->user->id, 'data' => ['webhook_url' => 'http://10.0.0.5:8065/hook'],
    ]);
    $notification = new BackupFailed(backupOnS3($this->member, 'https://s3.example.com')->backup);

    expect(fn () => $channel->provider()->send($channel, $notification))->toThrow(AddressNotAllowed::class)
        ->and($channel->refresh()->data['error'])->toContain('10.0.0.5:8065 to ALLOWED_LOCAL_ADDRESSES');

    config(['core.allowed_local_addresses' => ['10.0.0.5:8065']]);
    Http::fake();
    $channel->provider()->send($channel, $notification);

    Http::assertSentCount(1);
    expect($channel->refresh()->data)->not->toHaveKey('error');
});

test('a site keeps deploying when its source control is refused', function () {
    SSH::fake('fake output');
    $sourceControl = SourceControl::factory()->create(['provider' => 'gitea', 'user_id' => $this->member->id, 'url' => 'http://10.0.0.5/']);
    $this->site->update(['source_control_id' => $sourceControl->id]);
    $this->site->deploymentScript->update(['content' => 'git pull']);

    $this->actingAs($this->user)
        ->post(route('application.deploy', ['server' => $this->server, 'site' => $this->site]))
        ->assertSessionDoesntHaveErrors();

    $this->assertDatabaseHas('deployments', ['site_id' => $this->site->id, 'status' => DeploymentStatus::FINISHED]);
});

class S3WithHandler extends S3
{
    public static ?Closure $handler = null;

    public function getClient(): S3Client
    {
        $this->clientConfig['http_handler'] = new GuzzleHandler(new Client([
            'handler' => HandlerStack::create(static fn (RequestInterface $request, array $options): PromiseInterface => (self::$handler)($request, $options)),
        ]));

        return parent::getClient();
    }
}

function backupOnS3(User $user, string $apiUrl): BackupFile
{
    config(['storage-provider.providers.s3.handler' => S3WithHandler::class]);
    $server = Server::factory()->create(['user_id' => $user->id, 'project_id' => $user->current_project_id]);
    $storage = StorageProvider::factory()->create([
        'user_id' => $user->id, 'provider' => 's3',
        'credentials' => ['api_url' => $apiUrl, 'key' => 'k', 'secret' => 's', 'region' => 'us-east-1', 'bucket' => 'b', 'path' => ''],
    ]);
    $backup = Backup::factory()->create(['type' => BackupType::FILE, 'server_id' => $server->id, 'storage_id' => $storage->id, 'path' => '/home/vito/x']);

    return BackupFile::factory()->create(['backup_id' => $backup->id, 'name' => 'x', 'status' => BackupFileStatus::CREATED]);
}

test('a backup download does not follow a redirect to another address', function () {
    SSH::fake();
    $hosts = [];
    S3WithHandler::$handler = function (RequestInterface $request) use (&$hosts): PromiseInterface {
        $hosts[] = $request->getUri()->getHost();

        return new FulfilledPromise(new PsrResponse(302, ['Location' => 'http://127.0.0.1:3000/internal']));
    };
    $file = backupOnS3($this->member, 'https://93.184.216.34');

    $this->actingAs($this->member)
        ->getJson(route('backup-files.download', ['server' => $file->backup->server_id, 'backup' => $file->backup_id, 'backupFile' => $file]))
        ->assertUnprocessable()
        ->assertJsonPath('message', 'The server redirects to http://127.0.0.1:3000. Use that address instead.');

    expect($hosts)->toBe(['93.184.216.34']);
});

test('a stored s3 connection cannot reach a host that was not checked', function (string $apiUrl, string $region, string $bucket) {
    SSH::fake();
    $hosts = [];
    S3WithHandler::$handler = function (RequestInterface $request) use (&$hosts): PromiseInterface {
        $hosts[] = $request->getUri()->getHost();

        return new FulfilledPromise(new PsrResponse(200, ['Content-Length' => '7']));
    };
    $file = backupOnS3($this->user, $apiUrl);
    $storage = $file->backup->storage;
    $storage->update(['credentials' => [...$storage->credentials, 'region' => $region, 'bucket' => $bucket]]);

    expect(fn () => $storage->provider()->download($file))->toThrow(AddressNotAllowed::class)
        ->and($hosts)->toBe([]);
})->with([
    'host in the region' => ['', 'x@10.0.0.5:9000/#', 'b'],
    'domain in the region' => ['', 'attacker.example/#', 'b'],
    'line break after the region' => ['', "us-east-1\n", 'b'],
    'host in the bucket' => ['https://files.example.com', 'us-east-1', 'x--use1-az4--x-s3'],
]);

test('a stored region of another service still works with its api url', function () {
    $file = backupOnS3($this->member, 'https://files.example.com');
    $storage = $file->backup->storage;
    $storage->update(['credentials' => [...$storage->credentials, 'region' => 'my_region']]);
    SSH::fake();
    S3WithHandler::$handler = fn (): PromiseInterface => new FulfilledPromise(new PsrResponse(200, ['Content-Length' => '7']));

    expect($storage->provider()->download($file)['size'])->toBe(7);
});

test('a backup to a private address still runs while its download names the setting', function () {
    SSH::fake('upload: done');
    $file = backupOnS3($this->member, 'http://10.0.0.5:9000');
    $this->actingAs($this->member);

    $new = app(RunBackup::class)->run($file->backup);

    expect($new->refresh()->status)->toBe(BackupFileStatus::CREATED);
    SSH::assertExecutedContains('http://10.0.0.5:9000');

    $this->getJson(route('backup-files.download', ['server' => $file->backup->server_id, 'backup' => $file->backup_id, 'backupFile' => $file]))
        ->assertUnprocessable()
        ->assertJsonPath('message', fn (string $message): bool => str_contains($message, 'ALLOW_PRIVATE_NETWORKS'));
});

test('ftp and sftp connect to the checked address', function (string $provider, string $facade) {
    $this->app->instance(HostResolver::class, new HostResolverFake(['files.example.com' => ['10.0.0.7', 'fd12::7']]));
    $facade::fake();

    $this->actingAs($this->user)
        ->post(route('storage-providers.store'), connectionInput($provider, 'http://files.example.com:2121'))
        ->assertSessionDoesntHaveErrors();

    $facade::assertConnected('10.0.0.7');
})->with([['ftp', FTP::class], ['sftp', SFTP::class]]);

test('ftp and sftp try the next checked address when one does not answer', function (string $provider, string $facade, array $unreachable, bool $connected) {
    $this->app->instance(HostResolver::class, new HostResolverFake(['files.example.com' => ['10.0.0.7', 'fd12::7']]));
    $facade::fake()->unreachable = $unreachable;

    $response = $this->actingAs($this->user)
        ->postJson(route('storage-providers.store'), connectionInput($provider, 'http://files.example.com:2121'));

    $facade::assertConnected('fd12::7');
    expect($response->status())->toBe($connected ? 302 : 422);
})->with([['ftp', FTP::class], ['sftp', SFTP::class]])->with([[['10.0.0.7'], true], [['10.0.0.7', 'fd12::7'], false]]);

test('ftp and sftp stop trying addresses after a while', function (string $provider, string $facade, int $seconds, int $expected) {
    $addresses = array_map(fn (int $number): string => '10.0.0.'.$number, range(1, 50));
    $this->app->instance(HostResolver::class, new HostResolverFake(['files.example.com' => $addresses]));
    $facade::shouldReceive('connect')->times($expected)->andReturnUsing(function () use ($provider, $seconds): bool {
        $this->travel($seconds)->seconds();

        return $provider === 'ftp' ? false : throw new UnableToConnectException;
    });

    $this->actingAs($this->user)
        ->postJson(route('storage-providers.store'), connectionInput($provider, 'http://files.example.com:2121'))
        ->assertUnprocessable();
})->with([['ftp', FTP::class, 5, 4], ['sftp', SFTP::class, 10, 2]]);

test('a wrong sftp password is sent once', function () {
    $this->app->instance(HostResolver::class, new HostResolverFake(['files.example.com' => ['10.0.0.7', 'fd12::7']]));
    $fake = SFTP::fake();
    $fake->loginSucceeds = false;

    $this->actingAs($this->user)
        ->postJson(route('storage-providers.store'), connectionInput('sftp', 'http://files.example.com:2121'))
        ->assertUnprocessable();

    expect((fn (): int => count($this->connections))->call($fake))->toBe(1);
});

test('a download from sftp tries the next checked address', function () {
    $this->app->instance(HostResolver::class, new HostResolverFake(['files.example.com' => ['10.0.0.7', 'fd12::7']]));
    $hosts = [];
    SSH::shouldReceive('connectToSftp')->twice()->andReturnUsing(function (string $host) use (&$hosts): SSHFake {
        $hosts[] = $host;
        throw_if($host === '10.0.0.7', UnableToConnectException::class);

        return new SSHFake('archive');
    });
    $file = backupOnS3($this->user, '');
    $file->backup->storage->update(['provider' => 'sftp', 'credentials' => ['host' => 'files.example.com', 'port' => 22, 'path' => '/', 'username' => 'u', 'password' => 'p']]);

    $file->refresh()->backup->storage->provider()->download($file);

    expect($hosts)->toBe(['10.0.0.7', 'fd12::7']);
});

/**
 * Offers credentials the way a cloud host does, on addresses that only exist on this computer.
 */
function withHostCredentials(Closure $callback): mixed
{
    $environment = [
        'AWS_ACCESS_KEY_ID' => 'HOSTKEY', 'AWS_SECRET_ACCESS_KEY' => 'hostsecret', 'AWS_SESSION_TOKEN' => 'hosttoken',
        'AWS_ENDPOINT_URL' => 'http://127.0.0.1:9', 'AWS_EC2_METADATA_SERVICE_ENDPOINT' => 'http://127.0.0.1:9',
    ];

    foreach ($environment as $name => $value) {
        putenv($name.'='.$value);
    }

    try {
        return $callback();
    } finally {
        array_map(putenv(...), array_keys($environment));
    }
}

test('s3 requests are always signed with the credentials of the connection', function (string $bucket, string $apiUrl) {
    SSH::fake();
    $requests = [];
    S3WithHandler::$handler = function (RequestInterface $request, array $options) use (&$requests): PromiseInterface {
        $requests[] = $request;
        if (isset($options['sink'])) {
            fwrite($options['sink'], 'archive');
        }

        return new FulfilledPromise(new PsrResponse(200, ['Content-Length' => '7']));
    };
    $file = backupOnS3($this->member, $apiUrl);
    $storage = $file->backup->storage;
    $storage->update(['credentials' => [...$storage->credentials, 'bucket' => $bucket]]);

    withHostCredentials(function () use ($storage, $file): void {
        $storage->provider()->connect($storage->credentials);
        ob_start();
        try {
            ($storage->provider()->download($file)['stream'])();
        } finally {
            ob_end_clean();
        }
    });

    expect($requests)->toHaveCount(3);
    foreach ($requests as $request) {
        expect($request->getHeaderLine('Authorization'))->toContain('Credential=k/')
            ->and($request->hasHeader('X-Amz-Security-Token'))->toBeFalse()
            ->and($request->hasHeader('x-amz-s3session-token'))->toBeFalse();
    }
})->with(['normal' => 'bucket', 'express' => 'x--use1-az4--x-s3'])->with(['aws' => '', 'custom' => 'https://93.184.216.34']);

test('aws clients never take the credentials of the host', function (string $provider, ?string $key, ?string $secret) {
    $credentials = ['key' => $key, 'secret' => $secret];
    $serverProvider = ServerProvider::factory()->create(['provider' => $provider, 'user_id' => $this->member->id, 'credentials' => $credentials]);
    $clients = [];
    foreach ([Ec2Client::class, LightsailClient::class] as $class) {
        $this->app->bind($class, function ($app, array $parameters) use ($class, &$clients): AwsClient {
            return $clients[] = new $class([...$parameters['args'], 'http_handler' => fn (): FulfilledPromise => new FulfilledPromise(new PsrResponse(200, [], '{}'))]);
        });
    }
    $s3 = new S3WithHandler(StorageProvider::factory()->create(['user_id' => $this->member->id, 'provider' => 's3']));

    $used = withHostCredentials(function () use ($provider, $serverProvider, $credentials, $s3, &$clients): array {
        try {
            if ($provider === 's3') {
                $s3->buildClientConfig([...$credentials, 'region' => 'us-east-1']);
                $clients[] = $s3->getClient();
            } else {
                rescue(fn () => $serverProvider->provider()->plans('us-east-1'), report: false);
            }
            if ($provider === 'aws') {
                $clients[] = (fn (): Ec2Client => $this->networkClient('us-east-1'))->call($serverProvider->provider());
            }
        } catch (InvalidArgumentException) {
            return [];
        }

        return array_map(fn (AwsClient $client): string => $client->getCredentials()->wait()->getAccessKeyId(), $clients);
    });

    expect(array_unique($used))->toBe($key === null || $secret === null ? [] : [$key]);
})->with(['s3', 'aws', 'lightsail'])->with([
    'normal' => ['k', 's'], 'empty' => ['', ''], 'missing' => [null, null], 'no secret' => ['k', null], 'zero' => ['0', '0'],
]);
