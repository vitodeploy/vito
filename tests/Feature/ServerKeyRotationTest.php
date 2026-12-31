<?php

use App\Actions\Server\GenerateInstanceKey;
use App\Actions\Server\RotateServerKey;
use App\Enums\IpAddressType;
use App\Enums\ServerKeyState;
use App\Enums\ServerStatus;
use App\Exceptions\SSHCommandError;
use App\Facades\SSH;
use App\Jobs\Server\RotateServerKeyJob;
use App\Models\IsolatedUser;
use App\Models\Server;
use App\Models\ServerIpAddress;
use App\Models\User;
use App\ServerProviders\AWS;
use App\ServerProviders\Custom;
use App\ServerProviders\Hetzner;
use App\Support\Testing\SSHFake;
use Illuminate\Contracts\View\View;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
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

function material(string $publicKey): string
{
    return explode(' ', $publicKey)[1];
}

function useOwnKey(Server $server, string $provider = 'custom'): Server
{
    $server->update(['provider' => $provider, 'public_key' => IDENTITY, 'status' => ServerStatus::READY]);
    $key = $server->sshKey();
    File::delete(array_filter($key, fn (string $path): bool => str_starts_with($path, '/')));
    generate_key_pair($key['private_key_path']);
    if ($provider === Custom::id()) {
        generate_public_key($key['private_key_path'], $key['public_key_path'], Custom::keyComment($server));
    }

    return $server;
}

function rfc4716(string $key, string $headers = ''): string
{
    return "---- BEGIN SSH2 PUBLIC KEY ----\n{$headers}".wordwrap($key, 70, "\n", true)."\n---- END SSH2 PUBLIC KEY ----\n";
}

function withoutReadAccess(string $path): void
{
    chmod($path, 0000);
    if (is_readable($path)) {
        test()->markTestSkipped('This user reads every file.');
    }
}

function keyState(Server $server): array
{
    return $server->refresh()->feature_data['key_rotation'] ?? [];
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
        ->and(executedTimes('VITO_KEY_MATCH'))->toBe(0)
        ->and($this->rotate->hasPreviousKey($this->server))->toBeTrue();
});

test('finishing refuses key files that do not match', function () {
    useSharedKey($this->server);
    SSH::fake(machine());
    $this->rotate->rotate($this->server);
    $key = $this->server->sshKey();
    generate_key_pair($this->root.'/other');
    generate_public_key($this->root.'/other', $key['public_key_path'], Custom::keyComment($this->server));

    expect(fn () => $this->rotate->finish($this->server))->toThrow(RuntimeException::class, 'do not match')
        ->and(executedTimes('VITO_KEY_MATCH'))->toBe(0)
        ->and($this->rotate->hasPreviousKey($this->server))->toBeTrue();
});

test('the previous key stays and the page says why when the new key cannot log in', function (bool $sameJob, bool $reachable, string $message) {
    $this->user->update(['is_admin' => true]);
    useOwnKey($this->server);
    $ssh = SSH::fake(machine());
    if ($sameJob) {
        $ssh->connectionWillFailUsingKey($this->server->sshKey()['private_key_path']);
        $this->rotate->start($this->server, ['remove_previous_after' => 0]);
    } else {
        $this->rotate->start($this->server, ['remove_previous_after' => 24]);
        $reachable ? $ssh->connectionWillFailUsingKey($this->server->sshKey()['private_key_path']) : $ssh->connectionWillFail();
        dispatch(new RotateServerKeyJob($this->server->refresh(), finish: true))->onQueue('ssh');
    }

    expect(executedTimes('VITO_KEY_MATCH'))->toBe(0)
        ->and($this->rotate->hasPreviousKey($this->server->refresh()))->toBeTrue()
        ->and($this->rotate->lastError($this->server))->toBe($message);
    $this->actingAs($this->user)->get(route('server-keys'))->assertInertia(fn (AssertableInertia $page) => $page
        ->where('counts.attention', 1)
        ->where('attention.0.state', 'Previous key not removed')
        ->where('attention.0.removal_blocked', false)
        ->where('attention.0.error', $message));
})->with([
    'by itself' => [false, true, 'Vito could not log in with the new SSH key, so the previous key was kept.'],
    'right after the rotation' => [true, true, 'Vito could not log in with the new SSH key, so the previous key was kept.'],
    'server cannot be reached' => [false, false, 'Vito could not reach the server, so the previous key was kept.'],
]);

test('rotating again fixes key files that block the removal', function (string $case, string $message) {
    $this->user->update(['is_admin' => true]);
    useOwnKey($this->server);
    SSH::fake(machine());
    $first = material($this->server->sshKey()['public_key']);
    $this->rotate->start($this->server);
    $key = $this->server->sshKey();
    $expected = [material($key['public_key'])];
    if ($case === 'same key') {
        File::put($key['previous_public_key_path'], $key['public_key']);
    } else {
        generate_key_pair($this->root.'/other');
        generate_public_key($this->root.'/other', $key['public_key_path'], Custom::keyComment($this->server));
        $expected = [$first, ...$expected, material($this->server->sshKey()['public_key'])];
    }
    dispatch(new RotateServerKeyJob($this->server->refresh(), finish: true))->onQueue('ssh');

    expect(executedTimes('VITO_KEY_MATCH'))->toBe(0);
    $this->actingAs($this->user)->get(route('server-keys'))->assertInertia(fn (AssertableInertia $page) => $page
        ->where('attention.0.removal_blocked', true)
        ->where('attention.0.error', $message)
        ->where('servers.data.0.key.removal_blocked', true)
        ->where('previousKeyIds', []));

    $this->rotate->start($this->server);
    expect($this->rotate->isRemovalBlocked($this->server->refresh()))->toBeFalse()
        ->and($this->rotate->lastError($this->server))->toBeNull();
    dispatch(new RotateServerKeyJob($this->server, finish: true))->onQueue('ssh');

    foreach ($expected as $previous) {
        expect(executedTimes("key='{$previous}'"))->toBe(2);
    }
    expect(executedTimes('VITO_KEY_MATCH'))->toBe(2 * count($expected))
        ->and(executedTimes("key='".material($this->server->sshKey()['public_key'])."'"))->toBe(0)
        ->and($this->rotate->hasPreviousKey($this->server->refresh()))->toBeFalse()
        ->and($this->rotate->needsAttention($this->server))->toBeFalse();
})->with([
    'same key' => ['same key', 'Vito could not tell the previous SSH key from the new one, so the previous key was kept.'],
    'files that do not match' => ['mismatch', 'The SSH key files of this server do not match, so the previous key was kept.'],
]);

test('an oddly shaped public key file does not stop later removals', function (Closure $shape) {
    useOwnKey($this->server);
    $key = $this->server->sshKey();
    $inUse = material($key['public_key']);
    [$type, $other] = explode(' ', RSA::createKey(2048)->getPublicKey()->toString('OpenSSH'));
    File::put($key['public_key_path'], $shape($type, $other));
    SSH::fake(machine());

    $this->rotate->start($this->server);
    dispatch(new RotateServerKeyJob($this->server->refresh(), finish: true))->onQueue('ssh');

    expect($this->rotate->lastError($this->server->refresh()))->toBeNull()
        ->and($this->rotate->hasPreviousKey($this->server))->toBeFalse()
        ->and(executedTimes("key='{$inUse}'"))->toBe(2)
        ->and(executedTimes("key='{$other}'"))->toBe(2)
        ->and(executedTimes('VITO_KEY_MATCH'))->toBe(4);
})->with([
    'options' => [fn (string $type, string $key): string => "no-pty,command=\"echo hi\" {$type} {$key} me@home\n"],
    'options with key text' => [fn (string $type, string $key): string => "environment=\"X=AAAAfoo ssh-rsa AAAAbar\",no-pty {$type} {$key} me@home\r\n"],
    'leading comment' => [fn (string $type, string $key): string => "# my AAAA\n{$type} {$key} me@home\n"],
    'RFC4716' => [fn (string $type, string $key): string => rfc4716($key, "Comment: \"me\"\nSubject: AAAA\n")],
    'RFC4716 with a long header' => [fn (string $type, string $key): string => rfc4716($key, "Comment: \"me \\\nAAAA\"\n")],
    'byte order mark' => [fn (string $type, string $key): string => "\xEF\xBB\xBF{$type} {$key} me@home\n"],
    'RFC4716 with trailing spaces' => [fn (string $type, string $key): string => str_replace("KEY ----\n", "KEY ---- \t\n", rfc4716($key))],
    'RFC4716 from Windows' => [fn (string $type, string $key): string => str_replace("\n", "\r\n", rfc4716($key, "Comment: \"me\"\n"))],
]);

test('rotating again replaces a public key file that cannot be read', function (string $content) {
    $this->user->update(['is_admin' => true]);
    useOwnKey($this->server, Hetzner::id());
    $key = $this->server->sshKey();
    $inUse = material($key['public_key']);
    $valid = trim(File::get(storage_path(config('core.ssh_public_key_name'))));
    File::put($key['public_key_path'], str_replace('VALID', $valid, $content));
    File::put($key['previous_public_key_path'], $previous = 'ssh-ed25519 '.str_repeat('AAAA', 17));
    SSH::fake(machine());
    dispatch(new RotateServerKeyJob($this->server, finish: true))->onQueue('ssh');

    expect(SSH::getExecutedCommands())->toBe([]);
    $this->actingAs($this->user)->get(route('server-keys'))->assertInertia(fn (AssertableInertia $page) => $page
        ->where('attention.0.removal_blocked', true)
        ->where('attention.0.error', 'Vito could not read the public key file of this server, so the previous key was kept.'));

    $this->rotate->start($this->server->refresh());
    $next = $this->server->sshKey()['public_key'];
    expect($next)->toEndWith(' '.Custom::keyComment($this->server))
        ->and($this->rotate->isRemovalBlocked($this->server->refresh()))->toBeFalse();
    dispatch(new RotateServerKeyJob($this->server, finish: true))->onQueue('ssh');

    expect($this->rotate->lastError($this->server->refresh()))->toBeNull()
        ->and($this->rotate->hasPreviousKey($this->server))->toBeFalse()
        ->and(executedTimes("key='{$inUse}'"))->toBe(2)
        ->and(executedTimes("key='".material($previous)."'"))->toBe(2)
        ->and(executedTimes('VITO_KEY_MATCH'))->toBe(4)
        ->and(executedTimes("-- '"))->toBe(executedTimes("-- '{$next}'"));
})->with([
    'no key' => 'half a key',
    'broken key' => 'ssh-rsa AAAAB3NzaC1yc2EAAAADAQAB me@home',
    'key and other text' => "VALID\nhalf a key",
    'two keys' => "VALID\nssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIBogldefZFtUD9dD2n09v1iFZRQvGzHe9PIvYFkfg7bX me@home",
]);

test('removing uses a clean line when the key in use is stored in another shape', function () {
    useOwnKey($this->server, Hetzner::id());
    $key = $this->server->sshKey();
    $current = material($key['public_key']);
    File::put($key['public_key_path'], str_replace("\n", "\r\n", rfc4716($current)));
    File::put($key['previous_public_key_path'], IDENTITY);
    SSH::fake(machine());

    expect($this->rotate->isRemovalBlocked($this->server))->toBeFalse();
    $this->rotate->finish($this->server);

    expect(executedTimes("-- 'ssh-ed25519 {$current}'"))->toBe(2)
        ->and(executedTimes('BEGIN SSH2'))->toBe(0)
        ->and($this->rotate->hasPreviousKey($this->server))->toBeFalse();
});

test('unreadable or missing key files never break the check of the previous key', function (?string $content) {
    $this->user->update(['is_admin' => true]);
    $key = useOwnKey($this->server)->sshKey();
    File::put($key['previous_public_key_path'], IDENTITY);
    File::delete($key['private_key_path']);
    if ($content !== null) {
        File::put($key['private_key_path'], $content);
    }

    expect($this->rotate->isRemovalBlocked($this->server))->toBeFalse();
    $this->actingAs($this->user)->get(route('server-keys'))->assertOk();
    Queue::fake();
    $this->artisan('servers:rotate-keys')->assertSuccessful();
})->with(['missing' => null, 'unreadable' => 'half a key']);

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
        'provider held' => $this->rotate->remember(useOwnKey($this->server, Hetzner::id()), ['requested' => true, 'held' => 'reason']),
        'grace period' => [$this->rotate->remember($this->server, ['remove_previous_after' => 24]), $this->rotate->rotate($this->server)],
        'removal failed' => [
            $this->rotate->remember($this->server, ['remove_previous_after' => 24]),
            $this->rotate->rotate($this->server),
            (new RotateServerKeyJob($this->server, finish: true))->failed(new RuntimeException('no route')),
        ],
        'removal due' => [
            $this->rotate->rotate($this->server),
            $this->rotate->remember($this->server, ['remove_previous_at' => '2020-01-01T00:00:00Z']),
        ],
        'removal due, offline' => [
            $this->rotate->rotate($this->server),
            $this->rotate->remember($this->server, ['remove_previous_at' => '2020-01-01T00:00:00Z']),
            $this->server->update(['status' => ServerStatus::DISCONNECTED]),
        ],
        'grace period, offline' => [
            $this->rotate->rotate($this->server),
            $this->rotate->remember($this->server, ['remove_previous_at' => '2999-01-01T00:00:00Z']),
            $this->server->update(['status' => ServerStatus::DISCONNECTED]),
        ],
        'kept key while waiting' => [$this->rotate->rotate($this->server), $this->rotate->remember($this->server, ['requested' => true])],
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
    ['provider held', 1],
    ['grace period', 0],
    ['removal failed', 1],
    ['kept key while waiting', 1],
    ['removal due', 0],
    ['removal due, offline', 1],
    ['grace period, offline', 0],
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

test('the schedule and the last rotation survive every outcome', function () {
    useOwnKey($this->server);
    $kept = ['rotated_at' => '2026-01-01T00:00:00.000000Z', 'schedule' => ['days' => 90, 'remove_previous_after' => 24]];
    $this->rotate->remember($this->server, [...$kept, 'requested' => true]);

    SSH::fake(machine(identity: 'ssh-rsa AAAAB3other vito@other'));
    $this->rotate->rotate($this->server);
    expect(keyState($this->server))->toMatchArray($kept)->toHaveKey('held');

    (new RotateServerKeyJob($this->server))->failed(new RuntimeException('no route'));
    expect(keyState($this->server))->toMatchArray($kept)->toHaveKey('error')->not->toHaveKey('held');

    SSH::fake(machine());
    $this->rotate->rotate($this->server);
    expect(keyState($this->server))->toHaveKeys(['schedule', 'rotated_at'])->toHaveCount(2)
        ->and(keyState($this->server)['schedule'])->toBe($kept['schedule'])
        ->and(keyState($this->server)['rotated_at'])->not->toBe($kept['rotated_at']);
});

test('writing one part of the state keeps the rest', function () {
    $this->rotate->remember($this->server, ['held' => 'reason', 'error' => 'message']);
    $this->rotate->remember($this->server, ['schedule' => ['days' => 30, 'remove_previous_after' => 0]]);

    expect($this->rotate->heldReason($this->server->refresh()))->toBe('reason')
        ->and($this->rotate->lastError($this->server))->toBe('message');

    $this->rotate->remember($this->server, ['held' => null, 'error' => null, 'schedule' => null]);
    expect($this->server->refresh()->feature_data)->not->toHaveKey('key_rotation');
});

test('a server with its own key can be rotated on request', function (string $provider) {
    useOwnKey($this->server, $provider);
    $before = $this->server->sshKey()['public_key'];
    SSH::fake(machine());

    $this->rotate->start($this->server);

    expect($this->server->sshKey()['public_key'])->not->toContain(material($before))->toEndWith(' vito-server-'.$this->server->id)
        ->and($this->rotate->isPending($this->server->refresh()))->toBeFalse()
        ->and($this->rotate->hasPreviousKey($this->server))->toBeTrue();
})->with([Custom::id(), Hetzner::id()]);

test('a provider server is held by the same checks until it is forced', function (string $case) {
    useOwnKey($this->server, Hetzner::id());
    $other = Server::factory()->create(['user_id' => $this->user->id, 'project_id' => $this->server->project_id, 'ip' => '10.0.0.77']);
    useOwnKey($other);
    $this->rotate->remember($other, ['requested' => true]);
    if ($case === 'address') {
        $other->update(['ip' => $this->server->ip, 'port' => $this->server->port]);
    }
    SSH::fake(match ($case) {
        'identity' => machine(identity: 'ssh-rsa AAAAB3other vito@other'),
        'key' => machine(authorized: $other->sshKey()['public_key']),
        default => machine(),
    });

    $this->rotate->start($this->server);
    expect($this->rotate->heldReason($this->server->refresh()))->not->toBeNull()
        ->and($this->rotate->isPending($this->server))->toBeTrue()
        ->and(executedTimes('printf'))->toBe(0);

    (new RotateServerKeyJob($this->server, force: true))->handle();
    expect($this->rotate->isPending($this->server->refresh()))->toBeFalse()
        ->and($this->rotate->heldReason($this->server))->toBeNull();
})->with(['address', 'identity', 'key']);

test('every previous key is kept until all of them are removed', function () {
    useOwnKey($this->server);
    SSH::fake(machine());
    $first = material($this->server->sshKey()['public_key']);
    $this->rotate->start($this->server);
    $second = material($this->server->sshKey()['public_key']);
    $this->rotate->start($this->server);
    $current = material($this->server->sshKey()['public_key']);

    $this->rotate->finish($this->server);

    expect(executedTimes("key='{$first}'"))->toBe(2)
        ->and(executedTimes("key='{$second}'"))->toBe(2)
        ->and(executedTimes("key='{$current}'"))->toBe(0)
        ->and($this->rotate->hasPreviousKey($this->server))->toBeFalse();
});

test('the removal time follows the choice of the rotation', function (?int $hours, ?string $removeAt) {
    $this->travelTo(Carbon::parse('2026-05-01 12:00:00'));
    useOwnKey($this->server);
    SSH::fake(machine());

    $this->rotate->start($this->server, ['remove_previous_after' => $hours]);

    expect($this->rotate->removesPreviousAt($this->server->refresh()))->toBe($removeAt)
        ->and($this->rotate->rotatedAt($this->server))->toBe('2026-05-01T12:00:00.000000Z')
        ->and(keyState($this->server))->not->toHaveKeys(['requested', 'remove_previous_after']);

    $key = $this->server->sshKey()['public_key'];
    $this->rotate->rotate($this->server);
    expect($this->server->sshKey()['public_key'])->toBe($key);
})->with([
    '24 hours' => [24, '2026-05-02T12:00:00.000000Z'],
    'keep' => [null, null],
]);

test('the latest choice for the previous key wins over the one the rotation started with', function () {
    useOwnKey($this->server);
    SSH::swap(new class(machine()) extends SSHFake
    {
        public function publicKey(): string
        {
            app(RotateServerKey::class)->remember(Server::query()->findOrFail($this->server->id), ['remove_previous_after' => null]);

            return parent::publicKey();
        }
    });

    $this->rotate->start($this->server, ['remove_previous_after' => 0]);

    expect($this->rotate->isPending($this->server->refresh()))->toBeFalse()
        ->and($this->rotate->lastError($this->server))->toBeNull()
        ->and($this->rotate->removesPreviousAt($this->server))->toBeNull()
        ->and($this->rotate->hasPreviousKey($this->server))->toBeTrue()
        ->and(executedTimes('VITO_KEY_MATCH'))->toBe(0);
});

test('a due schedule does not start a rotation once the hourly run is out of date', function (array $change) {
    useOwnKey($this->server);
    $state = ['rotated_at' => '2020-01-01T00:00:00Z', 'schedule' => ['days' => 30, 'remove_previous_after' => 0]];
    $this->rotate->remember($this->server, $state);
    File::put($this->server->sshKey()['previous_public_key_path'], IDENTITY);
    Queue::fake();
    $changed = false;
    Server::retrieved(function (Server $server) use (&$changed, $state, $change): void {
        if (! $changed) {
            $changed = true;
            Server::query()->whereKey($server->id)->update(['feature_data' => json_encode(['key_rotation' => [...$state, ...$change]])]);
        }
    });

    $this->artisan('servers:rotate-keys')->assertSuccessful();

    Queue::assertNothingPushed();
    expect(keyState($this->server))->toEqualCanonicalizing([...$state, ...$change]);
})->with([
    'a rotation was requested' => [['requested' => true]],
    'a rotation that keeps the previous key finished' => [['rotated_at' => '2999-01-01T00:00:00Z']],
]);

test('an automatic removal that is already queued leaves the keys to a waiting rotation', function () {
    useOwnKey($this->server);
    SSH::fake(machine());
    $this->rotate->start($this->server, ['remove_previous_after' => 0]);
    File::put($this->server->sshKey()['previous_public_key_path'], IDENTITY);
    $this->rotate->remember($this->server->refresh(), ['remove_previous_at' => '2020-01-01T00:00:00Z']);
    $automatic = new RotateServerKeyJob($this->server->refresh(), finish: true, whenDue: true);
    $removals = executedTimes('VITO_KEY_MATCH');

    $this->rotate->remember($this->server, ['requested' => true]);
    $automatic->handle();

    expect($this->rotate->hasPreviousKey($this->server->refresh()))->toBeTrue()
        ->and(executedTimes('VITO_KEY_MATCH'))->toBe($removals);

    (new RotateServerKeyJob($this->server, finish: true))->handle();
    expect($this->rotate->hasPreviousKey($this->server->refresh()))->toBeFalse();
});

test('the previous key is also removed from the login user of the provider', function (string $provider, array $users, int $removals) {
    useOwnKey($this->server, $provider);
    $previous = material($this->server->sshKey()['public_key']);
    SSH::fake(machine(users: $users));
    $this->rotate->start($this->server);
    $current = $this->server->sshKey()['public_key'];
    expect(executedTimes("-- '".$current))->toBe(4);

    $this->rotate->finish($this->server);

    expect(executedTimes("key='{$previous}'"))->toBe($removals)
        ->and(executedTimes("-- '".$current))->toBe(6);
})->with([
    'aws' => [AWS::id(), ['root', 'vito', 'ubuntu'], 3],
    'hetzner' => [Hetzner::id(), ['root', 'vito', 'ubuntu'], 2],
    'custom' => [Custom::id(), ['root', 'vito', 'ubuntu'], 2],
]);

test('the previous key can be removed in the same run', function () {
    useOwnKey($this->server);
    SSH::fake(machine());

    $this->rotate->start($this->server, ['remove_previous_after' => 0]);

    expect($this->rotate->hasPreviousKey($this->server->refresh()))->toBeFalse()
        ->and(keyState($this->server))->toHaveKeys(['rotated_at'])->toHaveCount(1);
});

test('a removal that fails keeps the new key and is tried again', function () {
    useOwnKey($this->server);
    $before = $this->server->sshKey()['public_key'];
    SSH::fake(machine())->execWillFail('VITO_KEY_MATCH');

    $this->rotate->start($this->server, ['remove_previous_after' => 0]);

    expect($this->server->sshKey()['public_key'])->not->toBe($before)
        ->and($this->rotate->isPending($this->server->refresh()))->toBeFalse()
        ->and($this->rotate->hasPreviousKey($this->server))->toBeTrue()
        ->and($this->rotate->lastError($this->server))->toContain('Could not change the SSH keys')
        ->and($this->rotate->isRemovalDue($this->server))->toBeTrue();

    SSH::fake(machine());
    $this->artisan('servers:rotate-keys')->assertSuccessful();

    expect($this->rotate->hasPreviousKey($this->server->refresh()))->toBeFalse()
        ->and($this->rotate->lastError($this->server))->toBeNull();
});

test('a removal only applies to the rotation it was made for', function () {
    useOwnKey($this->server);
    SSH::fake(machine());
    $this->rotate->start($this->server);
    $old = new RotateServerKeyJob($this->server->refresh(), finish: true);

    $this->travel(1)->minutes();
    $this->rotate->start($this->server, ['remove_previous_after' => 24]);
    $removeAt = $this->rotate->removesPreviousAt($this->server->refresh());
    $old->handle();

    expect($removeAt)->not->toBeNull()
        ->and($this->rotate->removesPreviousAt($this->server->refresh()))->toBe($removeAt)
        ->and($this->rotate->hasPreviousKey($this->server))->toBeTrue()
        ->and(executedTimes('VITO_KEY_MATCH'))->toBe(0);

    (new RotateServerKeyJob($this->server, finish: true))->handle();
    expect($this->rotate->hasPreviousKey($this->server->refresh()))->toBeFalse();
});

test('a server without a key file is never due', function (?string $rotatedAt) {
    $this->rotate->remember($this->server, ['rotated_at' => $rotatedAt, 'schedule' => ['days' => 30, 'remove_previous_after' => 24]]);
    File::delete($this->server->sshKey()['private_key_path']);

    expect($this->rotate->isRotationDue($this->server))->toBeFalse()
        ->and($this->rotate->needsAttention($this->server))->toBeFalse()
        ->and($this->rotate->state($this->server))->toBe(ServerKeyState::KEY_MISSING);
})->with([null, '2020-01-01T00:00:00.000000Z']);

test('every server has one state', function (ServerKeyState $state, array $stored, ServerStatus $status, bool $previousKey) {
    useOwnKey($this->server);
    $this->server->update(['status' => $status]);
    $this->rotate->remember($this->server, $stored);
    if ($previousKey) {
        File::put($this->server->sshKey()['previous_public_key_path'], IDENTITY);
    }

    expect($this->rotate->state($this->server))->toBe($state);
})->with([
    [ServerKeyState::INSTALLING, ['requested' => true], ServerStatus::INSTALLING, false],
    [ServerKeyState::INSTALLATION_FAILED, ['requested' => true], ServerStatus::INSTALLATION_FAILED, false],
    [ServerKeyState::HELD, ['requested' => true, 'held' => 'reason'], ServerStatus::DISCONNECTED, false],
    [ServerKeyState::OFFLINE, ['requested' => true, 'error' => 'message'], ServerStatus::DISCONNECTED, false],
    [ServerKeyState::OFFLINE, ['rotated_at' => '2020-01-01T00:00:00Z', 'schedule' => ['days' => 30, 'remove_previous_after' => 0]], ServerStatus::DISCONNECTED, false],
    [ServerKeyState::FAILED, ['requested' => true, 'error' => 'message'], ServerStatus::READY, true],
    [ServerKeyState::WAITING, ['requested' => true], ServerStatus::READY, true],
    [ServerKeyState::PREVIOUS_KEY, ['rotated_at' => '2020-01-01T00:00:00Z'], ServerStatus::READY, true],
    [ServerKeyState::NEVER_ROTATED, [], ServerStatus::DISCONNECTED, false],
    [ServerKeyState::UP_TO_DATE, ['rotated_at' => '2020-01-01T00:00:00Z'], ServerStatus::READY, false],
]);

test('the hourly run starts due schedules', function (string $provider) {
    useOwnKey($this->server, $provider);
    $this->rotate->remember($this->server, ['rotated_at' => now()->toISOString(), 'schedule' => ['days' => 30, 'remove_previous_after' => 168]]);
    Queue::fake();

    $this->artisan('servers:rotate-keys')->assertSuccessful();
    Queue::assertNothingPushed();

    $this->travel(31)->days();
    $this->server->update(['status' => ServerStatus::DISCONNECTED]);
    $this->artisan('servers:rotate-keys')->assertSuccessful();
    Queue::assertNothingPushed();

    $this->server->update(['status' => ServerStatus::READY]);
    $this->artisan('servers:rotate-keys')->assertSuccessful();
    Queue::assertPushed(RotateServerKeyJob::class, 1);
    expect(keyState($this->server))->toMatchArray(['requested' => true, 'remove_previous_after' => 168]);
})->with([Custom::id(), Hetzner::id()]);

test('the hourly run starts what is left to do for every provider', function (string $provider, array $stored, bool $previousKey, int $jobs) {
    useOwnKey($this->server, $provider);
    $this->rotate->remember($this->server, $stored);
    if ($previousKey) {
        File::put($this->server->sshKey()['previous_public_key_path'], IDENTITY);
    }
    Queue::fake();

    $this->artisan('servers:rotate-keys')->assertSuccessful();

    Queue::assertPushed(RotateServerKeyJob::class, $jobs);
})->with([Custom::id(), Hetzner::id()])->with([
    'nothing requested' => [[], false, 0],
    'requested' => [['requested' => true], false, 1],
    'held' => [['requested' => true, 'held' => 'reason'], false, 0],
    'removal due' => [['remove_previous_at' => '2020-01-01T00:00:00Z'], true, 1],
    'removal due, rotation waits' => [['remove_previous_at' => '2020-01-01T00:00:00Z', 'requested' => true], true, 1],
    'removal due, rotation held' => [['remove_previous_at' => '2020-01-01T00:00:00Z', 'requested' => true, 'held' => 'reason'], true, 1],
    'removal and schedule due' => [['remove_previous_at' => '2020-01-01T00:00:00Z', 'rotated_at' => '2020-01-01T00:00:00Z', 'schedule' => ['days' => 30, 'remove_previous_after' => 24]], true, 1],
    'removal later' => [['remove_previous_at' => '2999-01-01T00:00:00Z'], true, 0],
    'kept' => [[], true, 0],
]);

test('a scheduled server without a key file does not stop the hourly run', function () {
    $this->rotate->remember($this->server, ['schedule' => ['days' => 30, 'remove_previous_after' => 24]]);
    File::delete($this->server->sshKey()['private_key_path']);
    $next = useOwnKey(Server::factory()->create(['user_id' => $this->user->id, 'project_id' => $this->server->project_id]));
    $this->rotate->remember($next, ['requested' => true]);
    Queue::fake();

    $this->artisan('servers:rotate-keys')->assertSuccessful();

    Queue::assertPushed(RotateServerKeyJob::class, 1);
});

test('finishing only covers custom servers and only warns about shared keys', function () {
    useOwnKey($this->server, Hetzner::id());
    File::put($this->server->sshKey()['previous_public_key_path'], IDENTITY);
    Queue::fake();
    $this->artisan('servers:rotate-keys', ['--finish' => true])->expectsOutput('There are no previous keys to remove.')->assertSuccessful();

    useOwnKey($this->server);
    File::put($this->server->sshKey()['previous_public_key_path'], IDENTITY);
    $this->rotate->remember($this->server, ['requested' => true]);
    $this->artisan('servers:rotate-keys', ['--finish' => true])
        ->doesntExpectOutputToContain('do not have their own key yet')
        ->expectsConfirmation('Remove the previous key from 1 server(s)?', 'yes');

    Queue::assertPushed(RotateServerKeyJob::class, 1);
});

test('only an instance admin can manage server keys', function () {
    $this->user->update(['is_admin' => false]);
    $this->actingAs($this->user);

    $this->get(route('server-keys'))->assertNotFound();
    $this->post(route('server-keys.rotate'), ['servers' => [$this->server->id]])->assertNotFound();
    $this->post(route('server-keys.remove-previous'), ['servers' => [$this->server->id]])->assertNotFound();
    $this->put(route('server-keys.schedule'), ['servers' => [$this->server->id], 'days' => null])->assertNotFound();
});

test('the page lists and filters the servers of every project', function () {
    $this->user->update(['is_admin' => true]);
    useOwnKey($this->server)->update(['name' => 'a-custom']);
    $this->rotate->remember($this->server, ['requested' => true, 'held' => 'Server #999 has the same address and port.']);
    $owner = outsider();
    $provider = Server::factory()->create(['user_id' => $owner->id, 'project_id' => $owner->current_project_id, 'name' => 'b-provider', 'provider' => Hetzner::id()]);
    $this->rotate->remember($provider, ['schedule' => ['days' => 30, 'remove_previous_after' => 24]]);
    $names = fn (string $query, array $expected) => $this->actingAs($this->user)->get(route('server-keys').$query)
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('server-keys/index')
            ->where('servers.data', fn ($rows): bool => collect($rows)->pluck('name')->all() === $expected)
            ->where('counts', ['all' => 2, 'attention' => 1, 'custom' => 1, 'provider' => 1])
            ->where('attention.0.id', $this->server->id)
            ->count('attention', 1));

    $response = $names('', ['a-custom', 'b-provider']);
    $response->assertInertia(fn (AssertableInertia $page) => $page
        ->where('filter', 'all')
        ->where('servers.data.0.key.can_view', true)
        ->where('servers.data.0.key.skip_reason', 'held')
        ->where('servers.data.1.key.can_view', false)
        ->where('servers.data.1.key.state', 'Key file missing')
        ->where('servers.data.1.key.provider_label', 'Hetzner'));
    $names('?filter=attention', ['a-custom']);
    $names('?filter=custom', ['a-custom']);
    $names('?filter=provider', ['b-provider']);
    $names('?filter[]=custom', ['a-custom', 'b-provider']);
    $names('?search=provider', ['b-provider']);
});

test('the page never shows key material or key paths', function () {
    $this->user->update(['is_admin' => true]);
    useOwnKey($this->server);
    SSH::fake(machine());
    $this->rotate->start($this->server);
    $key = $this->server->sshKey();
    (new RotateServerKeyJob($this->server, finish: true))->failed(new RuntimeException("rename({$key['private_key_path']}): denied"));

    $response = $this->actingAs($this->user)->get(route('server-keys'))
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('previousKeyIds', [$this->server->id])
            ->where('attention.0.error', "rename({$this->server->id}): denied"));

    expect($response->getContent())->not->toContain(material($key['public_key']))
        ->not->toContain(basename(dirname($key['private_key_path'])));
});

test('an admin rotates servers and hears about skipped ones', function () {
    $this->user->update(['is_admin' => true]);
    useOwnKey($this->server);
    $data = ['user_id' => $this->user->id, 'project_id' => $this->server->project_id];
    $offline = useOwnKey(Server::factory()->create([...$data, 'name' => 'gone']));
    $offline->update(['status' => ServerStatus::DISCONNECTED]);
    $held = useOwnKey(Server::factory()->create([...$data, 'name' => 'unsure']), Hetzner::id());
    $this->rotate->remember($held, ['requested' => true, 'held' => 'reason']);
    Queue::fake();

    $this->actingAs($this->user)->post(route('server-keys.rotate'), [
        'servers' => [$this->server->id, $offline->id, $held->id], 'remove_previous_after' => 24,
    ])->assertSessionHas('success')->assertSessionHas('warning', 'Skipped: gone (offline), unsure (held).');

    Queue::assertPushed(RotateServerKeyJob::class, 1);
    expect(keyState($this->server))->toBe(['requested' => true, 'remove_previous_after' => 24]);

    $this->post(route('server-keys.rotate'), ['servers' => [$offline->id], 'force' => true])
        ->assertSessionHasErrors(['servers' => 'Nothing to do for: gone (offline).']);
    $this->post(route('server-keys.rotate'), ['servers' => [$held->id], 'force' => true])->assertSessionHasNoErrors();
    Queue::assertPushed(RotateServerKeyJob::class, 2);
    expect(keyState($held))->toBe(['requested' => true]);
});

test('trying again keeps the choice for the previous key', function () {
    $this->user->update(['is_admin' => true]);
    useOwnKey($this->server);
    $this->rotate->remember($this->server, ['requested' => true, 'remove_previous_after' => 168, 'error' => 'message']);
    Queue::fake();

    $this->actingAs($this->user)->post(route('server-keys.rotate'), ['servers' => [$this->server->id]])->assertSessionHasNoErrors();
    expect(keyState($this->server))->toEqualCanonicalizing(['requested' => true, 'remove_previous_after' => 168]);

    $this->post(route('server-keys.rotate'), ['servers' => [$this->server->id], 'remove_previous_after' => null])->assertSessionHasNoErrors();
    expect(keyState($this->server))->toBe(['requested' => true]);
});

test('an admin removes previous keys, also while a rotation waits', function () {
    $this->user->update(['is_admin' => true]);
    useOwnKey($this->server);
    File::put($this->server->sshKey()['previous_public_key_path'], IDENTITY);
    $this->rotate->remember($this->server, ['requested' => true]);
    $other = useOwnKey(Server::factory()->create(['user_id' => $this->user->id, 'project_id' => $this->server->project_id, 'name' => 'clean']));
    Queue::fake();

    $this->actingAs($this->user)->post(route('server-keys.remove-previous'), ['servers' => [$this->server->id, $other->id]])
        ->assertSessionHas('success')->assertSessionHas('warning', 'Skipped: clean (no previous key).');

    Queue::assertPushed(RotateServerKeyJob::class, 1);
    $this->post(route('server-keys.remove-previous'), ['servers' => [$other->id]])->assertSessionHasErrors('servers');
});

test('an admin sets, replaces and removes a schedule', function () {
    $this->user->update(['is_admin' => true]);
    $this->rotate->remember(useOwnKey($this->server), ['held' => 'reason', 'error' => 'message']);
    $save = fn (array $input) => $this->actingAs($this->user)
        ->put(route('server-keys.schedule'), ['servers' => [$this->server->id], ...$input])->assertSessionHasNoErrors();

    $save(['days' => 90, 'remove_previous_after' => 24]);
    expect($this->rotate->schedule($this->server->refresh()))->toBe(['days' => 90, 'remove_previous_after' => 24]);

    $save(['days' => 365, 'remove_previous_after' => 0]);
    expect($this->rotate->schedule($this->server->refresh()))->toBe(['days' => 365, 'remove_previous_after' => 0]);

    $save(['days' => null, 'remove_previous_after' => null]);
    expect(keyState($this->server))->toBe(['held' => 'reason', 'error' => 'message']);
});

test('invalid input is rejected', function (string $method, string $route, array $input, string $error) {
    $this->user->update(['is_admin' => true]);
    Queue::fake();

    $this->actingAs($this->user)->{$method}(route($route), ['servers' => [$this->server->id], ...$input])->assertSessionHasErrors($error);

    Queue::assertNothingPushed();
})->with([
    'interval' => ['put', 'server-keys.schedule', ['days' => 45, 'remove_previous_after' => 24], 'days'],
    'schedule that keeps the key' => ['put', 'server-keys.schedule', ['days' => 30, 'remove_previous_after' => null], 'remove_previous_after'],
    'removal time' => ['post', 'server-keys.rotate', ['remove_previous_after' => 5], 'remove_previous_after'],
    'unknown server' => ['post', 'server-keys.rotate', ['servers' => [999999]], 'servers.0'],
    'no servers' => ['post', 'server-keys.remove-previous', ['servers' => []], 'servers'],
]);

test('a requested rotation does not stop a project owner from moving the server', function (bool $sharedKey, int $port) {
    SSH::fake();
    $sharedKey ? useSharedKey($this->server) : useOwnKey($this->server);
    $this->server->update(['ip' => '93.184.216.34', 'port' => 22]);
    $this->rotate->remember($this->server, ['requested' => true, 'held' => 'reason']);
    $this->user->update(['is_admin' => false]);

    $response = $this->actingAs($this->user)->patchJson(route('server-settings.update', $this->server), ['name' => 'same', 'port' => 2222]);

    if ($sharedKey) {
        $response->assertJsonValidationErrors('ip');
    }
    expect($this->server->refresh()->port)->toBe($port);
})->with(['own key' => [false, 2222], 'shared key' => [true, 22]]);

test('a failure after the switch does not rotate the key again', function () {
    useOwnKey($this->server);
    $before = $this->server->sshKey()['public_key'];
    $ssh = new class(machine()) extends SSHFake
    {
        public int $inspections = 0;

        public function exec(string|View $command, string $log = '', ?int $siteId = null, ?bool $stream = false, ?callable $streamCallback = null, int $timeout = 0): string
        {
            if (str_contains((string) $command, 'identity: ') && ++$this->inspections === 2) {
                throw new SSHCommandError('no route');
            }

            return parent::exec($command, $log, $siteId, $stream, $streamCallback, $timeout);
        }
    };
    SSH::swap($ssh);

    $this->rotate->start($this->server, ['remove_previous_after' => 24]);

    $key = $this->server->sshKey()['public_key'];
    expect($ssh->inspections)->toBe(2)
        ->and($key)->not->toBe($before)
        ->and($this->rotate->isPending($this->server->refresh()))->toBeFalse()
        ->and($this->rotate->lastError($this->server))->toBe('no route')
        ->and($this->rotate->rotatedAt($this->server))->not->toBeNull()
        ->and($this->rotate->removesPreviousAt($this->server))->not->toBeNull();

    (new RotateServerKeyJob($this->server))->handle();
    expect($this->server->sshKey()['public_key'])->toBe($key);
});

test('the page names the servers that still use the shared key', function () {
    $this->user->update(['is_admin' => true]);
    useOwnKey($this->server);
    $shared = useSharedKey(Server::factory()->create(['user_id' => $this->user->id, 'project_id' => $this->server->project_id, 'name' => 'legacy']));

    $this->actingAs($this->user)->get(route('server-keys'))->assertInertia(fn (AssertableInertia $page) => $page
        ->where('sharedKeyServers', [['id' => $shared->id, 'name' => 'legacy']]));
});

test('forcing only skips the check of held servers', function () {
    $this->user->update(['is_admin' => true]);
    useOwnKey($this->server);
    $held = useOwnKey(Server::factory()->create(['user_id' => $this->user->id, 'project_id' => $this->server->project_id]));
    $this->rotate->remember($held, ['requested' => true, 'held' => 'reason']);
    Queue::fake();

    $this->actingAs($this->user)->post(route('server-keys.rotate'), ['servers' => [$held->id, $this->server->id], 'force' => true])
        ->assertSessionHasNoErrors();

    $forced = Queue::pushed(RotateServerKeyJob::class)
        ->mapWithKeys(fn (RotateServerKeyJob $job): array => (fn (): array => [$this->server->id => $this->force])->call($job))->all();
    expect($forced)->toEqual([$held->id => true, $this->server->id => false]);
});

test('a server that stopped while switching keys cannot be moved', function () {
    SSH::fake();
    useSharedKey($this->server);
    $this->server->update(['ip' => '93.184.216.34', 'port' => 22]);
    $key = $this->server->sshKey();
    generate_key_pair($key['next_private_key_path']);
    generate_public_key($key['next_private_key_path'], $key['next_public_key_path'], Custom::keyComment($this->server));
    rename($key['next_public_key_path'], $key['public_key_path']);
    $this->user->update(['is_admin' => false]);

    expect($this->rotate->usesSharedKey($this->server))->toBeFalse();
    $this->actingAs($this->user)->patchJson(route('server-settings.update', $this->server), ['name' => 'same', 'port' => 2222])
        ->assertJsonValidationErrors('ip');

    expect($this->server->refresh()->port)->toBe(22);
});

test('a private key file that cannot be read does not stop a move', function (bool $isAdmin, bool $damaged) {
    useOwnKey($this->server);
    $this->server->update(['ip' => '93.184.216.34', 'port' => 22]);
    $path = $this->server->sshKey()['private_key_path'];
    if ($damaged) {
        File::delete($path);
        File::put($path, 'half a key');
    } else {
        withoutReadAccess($path);
    }
    $this->user->update(['is_admin' => $isAdmin]);

    $this->actingAs($this->user)->patchJson(route('server-settings.update', $this->server), ['name' => 'same', 'port' => 2222])->assertSessionHasNoErrors();

    expect($this->server->refresh()->port)->toBe(2222);
})->with([true, false])->with(['damaged' => true, 'no read access' => false]);

test('a key file without read access does not stop the page', function (string $file) {
    useOwnKey($this->server);
    $key = $this->server->sshKey();
    File::put($key['previous_public_key_path'], IDENTITY);
    withoutReadAccess($key[$file]);

    $this->actingAs($this->user)->get(route('server-keys'))->assertInertia(fn (AssertableInertia $page) => $page
        ->where('servers.data.0.key.removal_blocked', false));
})->with(['private_key_path', 'previous_public_key_path']);

test('a new key left by a failed rotation does not stop a project owner from moving the server', function (string $provider) {
    useOwnKey($this->server, $provider);
    $this->server->update(['ip' => '93.184.216.34', 'port' => 22]);
    $key = $this->server->sshKey();
    SSH::fake(machine())->connectionWillFailUsingKey($key['next_private_key_path']);
    $this->rotate->start($this->server);
    $this->user->update(['is_admin' => false]);

    expect(File::exists($key['next_private_key_path']))->toBeTrue()
        ->and($this->rotate->lastError($this->server->refresh()))->not->toBeNull();
    $this->actingAs($this->user)->patchJson(route('server-settings.update', $this->server), ['name' => 'same', 'port' => 2222]);

    expect($this->server->refresh()->port)->toBe(2222);
})->with([Custom::id(), Hetzner::id()]);
