<?php

use App\Actions\Server\GenerateInstanceKey;
use App\Actions\Server\RotateServerKey;
use App\Enums\IpAddressType;
use App\Enums\ServerStatus;
use App\Exceptions\SSHCommandError;
use App\Facades\SSH;
use App\Jobs\Server\RotateServerKeyJob;
use App\Models\IsolatedUser;
use App\Models\Server;
use App\Models\ServerIpAddress;
use App\Models\User;
use App\ServerProviders\Custom;
use App\Support\Testing\SSHFake;
use Illuminate\Contracts\View\View;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use phpseclib3\Crypt\RSA;

uses(RefreshDatabase::class);

const IDENTITY = 'ssh-rsa AAAAB3NzaC1yc2EAAAADAQABAAABgQDmachine vito@machine';

function outsider(): User
{
    $user = User::factory()->create(['is_admin' => false]);
    $user->ensureHasDefaultProject();

    return $user->refresh();
}

function useSharedKey(Server $server): Server
{
    $server->update(['public_key' => IDENTITY, 'status' => ServerStatus::READY]);
    $key = $server->sshKey();
    File::delete(array_filter($key, fn (string $path): bool => str_starts_with($path, '/')));
    File::copy(storage_path(config('core.ssh_private_key_name')), $key['private_key_path']);
    File::copy(storage_path(config('core.ssh_public_key_name')), $key['public_key_path']);

    return $server;
}

function sharedKey(): string
{
    return explode(' ', File::get(storage_path(config('core.ssh_public_key_name'))))[1];
}

function machine(string $authorized = '', string $identity = IDENTITY, array $users = ['root', 'vito']): string
{
    return "identity: {$identity}\nauthorized: {$authorized}\n".implode("\n", array_map(fn (string $user): string => "user: {$user}", $users))."\n";
}

function executedTimes(string $needle): int
{
    return count(array_filter(SSH::getExecutedCommands(), fn ($command): bool => str_contains((string) $command, $needle)));
}

function createCustomServer(array $input = []): array
{
    return [
        'provider' => Custom::id(), 'name' => 'custom', 'ip' => '10.0.0.50', 'port' => 22, 'os' => 'ubuntu_24', 'services' => [], ...$input,
    ];
}

beforeEach(function () {
    $this->rotate = app(RotateServerKey::class);
    $this->originalStoragePath = storage_path();
    $this->root = sys_get_temp_dir().'/vito-key-rotation-'.Str::random(8);
    File::makeDirectory($this->root.'/app', 0755, true);
    foreach ([config('core.ssh_private_key_name'), config('core.ssh_public_key_name')] as $name) {
        File::copy(storage_path($name), $this->root.'/'.$name);
    }
    app()->useStoragePath($this->root);
});

afterEach(function () {
    Server::query()->each(fn (Server $server) => File::delete(array_filter($server->sshKey(), fn (string $path): bool => str_starts_with($path, '/'))));
    app()->useStoragePath($this->originalStoragePath);
    File::deleteDirectory($this->root);
});

test('a new custom server gets its own key and drops the shared one', function () {
    Queue::fake();
    SSH::fake('ok');
    $shared = sharedKey();

    $this->actingAs($this->user)->post(route('servers.store'), createCustomServer())->assertSessionDoesntHaveErrors();

    $server = Server::query()->where('ip', '10.0.0.50')->firstOrFail();
    expect($server->sshKey()['public_key'])->toStartWith('ssh-ed25519 ')->not->toContain($shared)
        ->and($this->rotate->isPending($server))->toBeFalse()
        ->and(executedTimes("-- '".$server->sshKey()['public_key']))->toBe(1)
        ->and(executedTimes("key='{$shared}'"))->toBe(1);
});

test('a new custom server keeps the shared key when its own key does not work', function () {
    $ssh = SSH::fake('ok');
    $next = (int) Server::query()->max('id') + 1;
    $ssh->connectionWillFailUsingKey(dirname($this->server->sshKey()['private_key_path']).'/'.$next);

    $this->actingAs($this->user)->post(route('servers.store'), createCustomServer())->assertSessionHasErrors('provider');

    expect(executedTimes('VITO_KEY_MATCH'))->toBe(0)
        ->and(Server::query()->where('ip', '10.0.0.50')->exists())->toBeFalse();
});

test('a machine that was already set up cannot be added again', function () {
    SSH::fake('vito_managed_server');

    $this->actingAs($this->user)->post(route('servers.store'), createCustomServer())->assertSessionHasErrors('provider');

    expect(Server::query()->where('ip', '10.0.0.50')->exists())->toBeFalse()
        ->and(executedTimes('authorized_keys'))->toBe(0);
});

test('an address and port can only be added once', function (string $taken, string $ip) {
    SSH::fake('ok');
    $this->server->update(['ip' => $taken, 'port' => 22]);
    $user = outsider();

    $this->actingAs($user)->postJson(route('servers.store'), createCustomServer(['ip' => $ip]))
        ->assertJsonValidationErrors('ip');

    expect(Server::query()->where('project_id', $user->current_project_id)->exists())->toBeFalse();
})->with([['10.0.0.21', '10.0.0.21'], ['10.0.0.21', '::ffff:10.0.0.21'], ['fd00::21', 'fd00:0:0::0021']]);

test('servers behind one address can use different ports', function () {
    Queue::fake();
    SSH::fake('ok');
    $this->server->update(['ip' => '10.0.0.50', 'port' => 22]);

    $this->actingAs($this->user)->postJson(route('servers.store'), createCustomServer(['port' => 2222]))
        ->assertSessionDoesntHaveErrors();

    expect(Server::query()->where('ip', '10.0.0.50')->count())->toBe(2);
});

test('a server cannot move to an address and port in use', function () {
    SSH::fake('Active: active');
    $this->server->update(['ip' => '10.0.0.21', 'port' => 22]);
    $user = outsider();
    $own = Server::factory()->create(['user_id' => $user->id, 'project_id' => $user->current_project_id, 'ip' => '10.0.0.99']);

    $this->actingAs($user)->patchJson(route('server-settings.update', $own), ['name' => 'own', 'ip' => '10.0.0.21', 'port' => 22])
        ->assertJsonValidationErrors('ip');

    expect($own->refresh()->ip)->toBe('10.0.0.99');
});

test('only an instance admin can move a server that waits for its key', function (bool $isAdmin) {
    SSH::fake();
    useSharedKey($this->server);
    $ip = '93.184.216.34';
    $this->server->update(['ip' => $ip]);
    $this->user->update(['is_admin' => $isAdmin]);

    $this->actingAs($this->user)->patchJson(route('server-settings.update', $this->server), ['name' => 'same', 'port' => 2222]);

    expect($this->server->refresh()->port)->toBe($isAdmin ? 2222 : 22);

    $this->actingAs($this->user)->patchJson(route('server-settings.update', $this->server), ['name' => 'renamed', 'ip' => $ip, 'port' => $this->server->port]);

    expect($this->server->refresh()->name)->toBe('renamed');
})->with([true, false]);

test('rotating adds a new key for every user and keeps the previous one', function () {
    useSharedKey($this->server);
    IsolatedUser::factory()->create(['server_id' => $this->server->id, 'username' => 'alice']);
    IsolatedUser::factory()->create(['server_id' => $this->server->id, 'username' => 'gone']);
    SSH::fake(machine(users: ['root', 'vito', 'alice']));

    $this->rotate->rotate($this->server);

    $key = $this->server->sshKey();
    expect($this->rotate->isPending($this->server))->toBeFalse()
        ->and($this->rotate->hasPreviousKey($this->server))->toBeTrue()
        ->and(File::get($key['previous_public_key_path']))->toContain(sharedKey())
        ->and(File::exists($key['next_private_key_path']))->toBeFalse()
        ->and(executedTimes("-- '".$key['public_key']))->toBe(6)
        ->and(executedTimes('VITO_KEY_MATCH'))->toBe(0);

    $this->rotate->rotate($this->server);

    expect($this->server->sshKey()['public_key'])->toBe($key['public_key']);
});

test('a key that cannot log in is not used and is tried again', function () {
    useSharedKey($this->server);
    $before = $this->server->sshKey();
    $ssh = SSH::fake(machine());
    $ssh->connectionWillFailUsingKey($before['next_private_key_path']);

    (new RotateServerKeyJob($this->server))->handle();
    $candidate = File::get($before['next_private_key_path']);

    expect($this->server->sshKey()['public_key'])->toBe($before['public_key'])
        ->and($this->rotate->isPending($this->server))->toBeTrue();

    $ssh->connectionWillFailUsingKey('');
    $this->rotate->rotate($this->server);

    expect(File::get($before['private_key_path']))->toBe($candidate);
});

test('a rotation that stopped while switching continues with the same key', function () {
    useSharedKey($this->server);
    $key = $this->server->sshKey();
    generate_key_pair($key['next_private_key_path']);
    $candidate = File::get($key['next_private_key_path']);
    rename($key['next_public_key_path'], $key['public_key_path']);
    SSH::fake(machine());

    expect($this->rotate->isPending($this->server))->toBeTrue();
    $this->rotate->rotate($this->server);

    expect($this->rotate->isPending($this->server))->toBeFalse()
        ->and(File::get($key['private_key_path']))->toBe($candidate)
        ->and(File::get($key['previous_public_key_path']))->toContain(sharedKey());
});

test('a server that may not be the right machine is held until an admin confirms it', function (string $case) {
    useSharedKey($this->server);
    $other = Server::factory()->create(['user_id' => $this->user->id, 'project_id' => $this->server->project_id, 'ip' => '10.0.0.77']);
    $other->provider()->generateKeyPair();
    if ($case === 'address') {
        $other->update(['ip' => $this->server->ip, 'port' => $this->server->port]);
    }
    SSH::fake(match ($case) {
        'identity' => machine(identity: 'ssh-rsa AAAAB3other vito@other'),
        'key' => machine(authorized: $other->sshKey()['public_key']),
        default => machine(),
    });

    $this->rotate->rotate($this->server);

    expect($this->rotate->heldReason($this->server->refresh()))->not->toBeNull()
        ->and($this->rotate->isPending($this->server))->toBeTrue()
        ->and(executedTimes('printf'))->toBe(0);

    Queue::fake();
    $this->artisan('servers:rotate-keys')->expectsOutputToContain('Held')->assertSuccessful();
    Queue::assertNothingPushed();
    $this->artisan('servers:rotate-keys', ['--server' => $this->server->id])->assertSuccessful();
    Queue::assertPushed(RotateServerKeyJob::class, 1);
    Queue::pushed(RotateServerKeyJob::class)->first()->handle();

    expect($this->rotate->isPending($this->server))->toBeFalse()
        ->and($this->rotate->heldReason($this->server->refresh()))->toBeNull();
})->with(['address', 'identity', 'key']);

test('finishing removes the previous key and nothing else', function () {
    useSharedKey($this->server);
    SSH::fake(machine());
    $this->rotate->finish($this->server);
    expect(SSH::getExecutedCommands())->toBe([]);

    $this->rotate->rotate($this->server);
    $this->rotate->finish($this->server);

    expect(executedTimes("key='".sharedKey()."'"))->toBe(2)
        ->and($this->rotate->hasPreviousKey($this->server))->toBeFalse()
        ->and($this->rotate->isPending($this->server))->toBeFalse();
});

test('a server with an older shared key is rotated too', function () {
    useSharedKey($this->server);
    $key = $this->server->sshKey();
    File::delete([$key['private_key_path'], $key['public_key_path']]);
    File::put($key['private_key_path'], RSA::createKey(2048)->toString('PKCS8'));
    generate_public_key($key['private_key_path'], $key['public_key_path']);
    $previous = $this->server->sshKey()['public_key'];
    SSH::fake(machine());

    expect($previous)->toStartWith('ssh-rsa ')
        ->and($this->rotate->isPending($this->server))->toBeTrue();
    $this->rotate->rotate($this->server);

    expect($this->rotate->isPending($this->server))->toBeFalse()
        ->and(File::get($key['previous_public_key_path']))->toContain(explode(' ', $previous)[1]);
});

test('a server with the previous shared key still waits for its own key', function (string $type) {
    $path = storage_path(config('core.ssh_private_key_name'));
    if ($type === 'ed25519') {
        File::delete([$path, $path.'.pub']);
        generate_key_pair($path);
    } else {
        app(GenerateInstanceKey::class)->generate();
    }
    useSharedKey($this->server);
    $previous = sharedKey();

    app(GenerateInstanceKey::class)->generate();

    expect(sharedKey())->not->toBe($previous)
        ->and($this->server->sshKey()['public_key'])->toContain($previous)
        ->and($this->rotate->isPending($this->server))->toBeTrue();

    SSH::fake(machine());
    $this->rotate->rotate($this->server);

    expect($this->rotate->isPending($this->server))->toBeFalse()
        ->and(File::get($this->server->sshKey()['previous_public_key_path']))->toContain($previous);
})->with(['ed25519', 'made by this version']);

test('adding a server removes the shared key it logged in with', function () {
    Queue::fake();
    $used = sharedKey();
    $ssh = new class('ok') extends SSHFake
    {
        public function exec(string|View $command, string $log = '', ?int $siteId = null, ?bool $stream = false, ?callable $streamCallback = null, int $timeout = 0): string
        {
            if (str_contains((string) $command, 'vito_managed_host')) {
                app(GenerateInstanceKey::class)->generate();
            }

            return parent::exec($command, $log, $siteId, $stream, $streamCallback, $timeout);
        }
    };
    SSH::swap($ssh);

    $this->actingAs($this->user)->post(route('servers.store'), createCustomServer())->assertSessionDoesntHaveErrors();

    expect(sharedKey())->not->toBe($used)
        ->and(executedTimes("key='{$used}'"))->toBe(1);
});

test('an unusable key file is replaced on the next run', function () {
    useSharedKey($this->server);
    $key = $this->server->sshKey();
    File::put($key['next_private_key_path'], 'half a key');
    SSH::fake(machine());

    expect(fn () => $this->rotate->rotate($this->server))->toThrow(RuntimeException::class)
        ->and(executedTimes('printf'))->toBe(0);
    $this->rotate->rotate($this->server);

    expect($this->rotate->isPending($this->server))->toBeFalse();
});

test('finishing never removes the key in use', function () {
    useSharedKey($this->server);
    SSH::fake(machine());
    $this->rotate->rotate($this->server);
    $key = $this->server->sshKey();
    File::put($key['previous_public_key_path'], $key['public_key']);

    expect(fn () => $this->rotate->finish($this->server))->toThrow(RuntimeException::class)
        ->and(executedTimes('VITO_KEY_MATCH'))->toBe(0);
});

test('a failed rotation is shown and tried again', function () {
    useSharedKey($this->server);
    (new RotateServerKeyJob($this->server))->failed(new RuntimeException('no route'));
    Queue::fake();

    $this->artisan('servers:rotate-keys')->expectsOutputToContain('Failed, tries again: no route')->assertSuccessful();

    Queue::assertPushed(RotateServerKeyJob::class, 1);
});

test('a failed change of the keys names the user', function (string $step) {
    IsolatedUser::factory()->create(['server_id' => $this->server->id, 'username' => 'broken']);
    useSharedKey($this->server);
    SSH::fake(machine(users: ['root', 'vito']));
    if ($step === 'finish') {
        $this->rotate->rotate($this->server);
    }
    SSH::swap(new class(machine(users: ['root', 'vito', 'broken'])) extends SSHFake
    {
        public function exec(string|View $command, string $log = '', ?int $siteId = null, ?bool $stream = false, ?callable $streamCallback = null, int $timeout = 0): string
        {
            return $this->asUser === 'broken' ? throw new SSHCommandError('SSH command failed with an error') : parent::exec($command, $log, $siteId, $stream, $streamCallback, $timeout);
        }
    });

    expect(fn () => $this->rotate->{$step}($this->server))->toThrow(SSHCommandError::class, 'the user broken');
})->with(['rotate', 'finish']);

test('making an address primary follows the same rules', function (bool $pending, string $ip, bool $isAdmin, bool $moves) {
    if ($pending) {
        useSharedKey($this->server);
    }
    $this->server->update(['ip' => '203.0.113.10', 'port' => 22]);
    Server::factory()->create(['user_id' => $this->user->id, 'project_id' => $this->server->project_id, 'ip' => '203.0.113.21', 'port' => 22]);
    $this->user->update(['is_admin' => $isAdmin]);
    $address = ServerIpAddress::factory()->create(['server_id' => $this->server->id, 'ip' => $ip, 'type' => IpAddressType::PUBLIC]);

    $this->actingAs($this->user)->post(route('servers.network.ips.primary', [$this->server, $address]));

    expect($this->server->refresh()->ip)->toBe($moves ? $ip : '203.0.113.10');
})->with([
    'waits for its key' => [true, '203.0.113.11', false, false],
    'waits for its key, instance admin' => [true, '203.0.113.11', true, true],
    'has its own key' => [false, '203.0.113.11', false, true],
    'address in use' => [false, '203.0.113.21', false, false],
]);

test('the previous key stays when the new one stops working', function () {
    useSharedKey($this->server);
    $ssh = SSH::fake(machine());
    $this->rotate->rotate($this->server);
    $ssh->execWillFail('identity');

    expect(fn () => $this->rotate->finish($this->server))->toThrow(SSHCommandError::class);

    expect(executedTimes('VITO_KEY_MATCH'))->toBe(0)
        ->and($this->rotate->hasPreviousKey($this->server))->toBeTrue();
});

test('the command only starts servers that are ready', function (ServerStatus $status, int $jobs) {
    Queue::fake();
    useSharedKey($this->server);
    $this->server->update(['status' => $status]);

    $this->artisan('servers:rotate-keys')->assertSuccessful();

    Queue::assertPushed(RotateServerKeyJob::class, $jobs);
})->with([
    [ServerStatus::READY, 1],
    [ServerStatus::UPDATING, 1],
    [ServerStatus::DISCONNECTED, 0],
    [ServerStatus::INSTALLING, 0],
    [ServerStatus::INSTALLATION_FAILED, 0],
]);

test('finishing asks for a confirmation', function (string $answer, int $jobs) {
    useSharedKey($this->server);
    SSH::fake(machine());
    $this->rotate->rotate($this->server);
    Queue::fake();

    $this->artisan('servers:rotate-keys', ['--finish' => true])
        ->expectsConfirmation('Remove the previous key from 1 server(s)?', $answer);

    Queue::assertPushed(RotateServerKeyJob::class, $jobs);
    Queue::pushed(RotateServerKeyJob::class)->each->handle();
    expect($this->rotate->hasPreviousKey($this->server))->toBe($jobs === 0);
})->with([['yes', 1], ['no', 0]]);

test('an instance admin sees how many servers need attention', function (string $state, int $count) {
    $this->user->update(['is_admin' => true]);
    useSharedKey($this->server);
    SSH::fake(machine());
    match ($state) {
        'held' => $this->rotate->remember($this->server, ['held' => 'reason']),
        'failed' => $this->rotate->remember($this->server, ['error' => 'reason']),
        'previous key' => $this->rotate->rotate($this->server),
        'finished' => [$this->rotate->rotate($this->server), $this->rotate->finish($this->server)],
        'offline' => $this->server->update(['status' => ServerStatus::DISCONNECTED]),
        'installation failed' => $this->server->update(['status' => ServerStatus::INSTALLATION_FAILED]),
        'installing' => $this->server->update(['status' => ServerStatus::INSTALLING]),
        'waiting' => null,
    };

    $this->actingAs($this->user)->get(route('servers'))
        ->assertInertia(fn (AssertableInertia $page) => $page->where('servers_needing_key_attention', $count));
})->with([
    ['held', 1],
    ['failed', 1],
    ['previous key', 1],
    ['offline', 1],
    ['installation failed', 1],
    ['finished', 0],
    ['installing', 0],
    ['waiting', 0],
]);

test('other users never get the number of servers that need attention', function (bool $ownsServer) {
    useSharedKey($this->server);
    $this->rotate->remember($this->server, ['held' => 'reason']);
    $user = $ownsServer ? $this->user : outsider();
    $user->update(['is_admin' => false]);

    $response = $this->actingAs($user)->get(route('servers'))
        ->assertInertia(fn (AssertableInertia $page) => $page->missing('servers_needing_key_attention'));

    expect($response->getContent())->not->toContain('servers_needing_key_attention');
})->with(['project owner' => true, 'outsider' => false]);

test('deleting a server deletes all of its key files', function () {
    useSharedKey($this->server);
    SSH::fake(machine());
    $this->rotate->rotate($this->server);
    $key = $this->server->sshKey();

    $this->server->delete();

    expect(File::glob($key['private_key_path'].'{,.*}', GLOB_BRACE))->toBe([]);
});
