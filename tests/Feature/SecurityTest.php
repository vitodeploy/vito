<?php

use App\Actions\Server\Security\ManageAptRepositories;
use App\Actions\Server\Security\ManagePasswordAuth;
use App\Actions\Server\Security\ManageUpdateApproval;
use App\Actions\Server\Update;
use App\Enums\OperatingSystem;
use App\Enums\SecurityControlStatus;
use App\Enums\ServerStatus;
use App\Enums\ServiceStatus;
use App\Enums\UserRole;
use App\Events\SocketEvent;
use App\Exceptions\AptSourcesUnreadable;
use App\Exceptions\SSHCommandError;
use App\Facades\Notifier;
use App\Facades\SSH;
use App\Http\Resources\ServerResource;
use App\Jobs\Server\CheckForUpdatesJob;
use App\Jobs\Server\Security\ApplyPasswordAuthJob;
use App\Jobs\Server\Security\ManageAptRepositoriesJob;
use App\Jobs\Server\UpdateJob;
use App\Models\Project;
use App\Models\Server;
use App\Models\ServerLog;
use App\Models\Service;
use App\Models\User;
use App\Notifications\PackageUpdatesAwaitingAction;
use App\Notifications\ServerUpdateFailed;
use App\Services\Fail2ban\Fail2ban;
use App\SSH\Mise\Mise;
use App\SSH\OS\AptRepositories;
use App\SSH\OS\AptSources;
use App\SSH\OS\OS;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia;
use Symfony\Component\Finder\SplFileInfo;

uses(RefreshDatabase::class);

test('see security page', function () {
    $this->actingAs($this->user);

    $this->get(route('security', $this->server))
        ->assertSuccessful()
        ->assertInertia(fn (AssertableInertia $page) => $page->component('security/index'));
});

test('enable auto update', function () {
    $this->actingAs($this->user);

    $this->post(route('security.auto-update', $this->server), [
        'enabled' => true,
        'schedule' => '0 2 * * *',
    ])->assertSessionDoesntHaveErrors();

    $this->assertDatabaseHas('servers', [
        'id' => $this->server->id,
        'auto_update' => true,
        'auto_update_schedule' => '0 2 * * *',
    ]);
});

test('disable auto update clears schedule', function () {
    $this->actingAs($this->user);
    $this->server->update(['auto_update' => true, 'auto_update_schedule' => '0 2 * * *']);

    $this->post(route('security.auto-update', $this->server), [
        'enabled' => false,
    ])->assertSessionDoesntHaveErrors();

    $this->assertDatabaseHas('servers', [
        'id' => $this->server->id,
        'auto_update' => false,
        'auto_update_schedule' => null,
    ]);
});

test('invalid schedule is rejected', function () {
    $this->actingAs($this->user);

    $this->post(route('security.auto-update', $this->server), [
        'enabled' => true,
        'schedule' => 'not-a-cron',
    ])->assertSessionHasErrors('schedule');
});

test('disable password authentication', function () {
    SSH::fake();
    $this->actingAs($this->user);

    $this->post(route('security.password-auth', $this->server), [
        'enabled' => false,
    ])->assertSessionDoesntHaveErrors();

    SSH::assertExecutedContains('00-vito-hardening.conf');
    SSH::assertExecutedContains('PasswordAuthentication no');

    $state = $this->server->refresh()->securityState();
    expect($state['password_authentication']['enabled'])->toBeFalse();
    expect($state['password_authentication']['status'])->toBe(SecurityControlStatus::READY->value);
});

test('disable root login', function () {
    SSH::fake();
    $this->actingAs($this->user);

    $this->server->update(['ssh_user' => 'vito']);

    $this->post(route('security.root-login', $this->server), [
        'enabled' => false,
    ])->assertSessionDoesntHaveErrors();

    SSH::assertExecutedContains('00-vito-root-login.conf');
    SSH::assertExecutedContains('PermitRootLogin no');

    $state = $this->server->refresh()->securityState();
    expect($state['root_login']['enabled'])->toBeFalse();
    expect($state['root_login']['status'])->toBe(SecurityControlStatus::READY->value);
});

test('disabling root login removes root from ssh login users', function () {
    $this->actingAs($this->user);
    $this->server->update(['ssh_user' => 'vito']);

    expect($this->server->sshLoginUsers())->toContain('root');

    $this->server->jsonUpdate('feature_data', 'security', ['root_login' => ['enabled' => false]]);
    $server = $this->server->refresh();

    expect($server->sshLoginUsers())->not->toContain('root');
    expect($server->sshLoginUsers())->toContain('vito');
    expect($server->getSshUsers())->toContain('root');
});

test('cannot disable root login when vito connects as root', function () {
    $ssh = SSH::fake();
    $this->actingAs($this->user);

    $this->server->update(['ssh_user' => 'root']);

    $this->post(route('security.root-login', $this->server), [
        'enabled' => false,
    ])->assertSessionHasErrors('enabled');

    $ssh->assertNotExecutedContains('PermitRootLogin no');
    expect($this->server->refresh()->securityState()['root_login']['enabled'])->toBeTrue();
});

test('score counts controls only when complete', function () {
    $this->actingAs($this->user);

    $passwordCheck = fn () => collect($this->server->refresh()->securityScore()['checks'])->firstWhere('key', 'password_auth')['passed'];

    $this->server->jsonUpdate('feature_data', 'security', [
        'password_authentication' => ['enabled' => false, 'status' => SecurityControlStatus::UPDATING->value],
    ]);
    expect($passwordCheck())->toBeFalse('In-progress changes must not count toward the score.');

    $this->server->jsonUpdate('feature_data', 'security', [
        'password_authentication' => ['enabled' => false, 'status' => SecurityControlStatus::READY->value],
    ]);
    expect($passwordCheck())->toBeTrue('Completed changes count toward the score.');
});

test('firewall scores only when ready', function () {
    $this->actingAs($this->user);

    $firewallCheck = fn () => collect($this->server->refresh()->securityScore()['checks'])->firstWhere('key', 'firewall')['passed'];

    $this->server->firewall()->update(['status' => ServiceStatus::INSTALLING]);
    expect($firewallCheck())->toBeFalse();

    $this->server->firewall()->update(['status' => ServiceStatus::READY]);
    expect($firewallCheck())->toBeTrue();
});

test('root login excluded from score for root user servers', function () {
    $this->actingAs($this->user);

    $this->server->update(['ssh_user' => 'vito']);
    expect($this->server->refresh()->securityScore()['total'])->toBe(5);

    $this->server->update(['ssh_user' => 'root']);
    $score = $this->server->refresh()->securityScore();
    expect($score['total'])->toBe(4);
    expect(collect($score['checks'])->firstWhere('key', 'root_login'))->toBeNull();
});

test('install fail2ban', function () {
    SSH::fake();
    $this->actingAs($this->user);

    $this->post(route('security.fail2ban.install', $this->server), [
        'maxretry' => 3,
        'bantime' => '1h',
    ])->assertSessionDoesntHaveErrors();

    SSH::assertExecutedContains('install -y fail2ban');
    SSH::assertExecutedContains('backend = systemd');
    SSH::assertExecutedContains('jail.d/vito.local');

    $this->assertDatabaseHas('services', [
        'server_id' => $this->server->id,
        'name' => 'fail2ban',
        'type' => 'fail2ban',
        'status' => ServiceStatus::READY,
    ]);
});

test('fail2ban rejects shell injection in ignoreip', function () {
    SSH::fake();
    $this->actingAs($this->user);

    $this->post(route('security.fail2ban.install', $this->server), [
        'ignoreip' => '127.0.0.1 $(touch /tmp/pwned)',
    ])->assertSessionHasErrors('ignoreip');

    $this->assertDatabaseMissing('services', [
        'server_id' => $this->server->id,
        'name' => 'fail2ban',
    ]);
});

test('fail2ban rejects newline injection in bantime', function () {
    SSH::fake();
    $this->actingAs($this->user);

    $service = $this->server->services()->create([
        'type' => Fail2ban::type(),
        'name' => Fail2ban::id(),
        'version' => 'latest',
        'status' => ServiceStatus::READY,
    ]);

    $this->patch(route('security.fail2ban.update', $this->server), [
        'bantime' => "10m\nenabled",
    ])->assertSessionHasErrors('bantime');

    expect($service->fresh())->not->toBeNull();
});

test('uninstall fail2ban', function () {
    SSH::fake();
    $this->actingAs($this->user);

    $service = $this->server->services()->create([
        'type' => Fail2ban::type(),
        'name' => Fail2ban::id(),
        'version' => 'latest',
        'status' => ServiceStatus::READY,
    ]);

    $this->delete(route('security.fail2ban.destroy', $this->server))
        ->assertSessionDoesntHaveErrors();

    SSH::assertExecutedContains('purge -y fail2ban');
    $this->assertDatabaseMissing('services', ['id' => $service->id]);
});

test('install firewall', function () {
    SSH::fake();
    $this->actingAs($this->user);

    $this->server->services()->where('type', 'firewall')->delete();
    expect($this->server->refresh()->firewall())->toBeNull();

    $this->post(route('security.firewall.install', $this->server))
        ->assertSessionDoesntHaveErrors();

    $this->assertDatabaseHas('services', [
        'server_id' => $this->server->id,
        'name' => 'ufw',
        'type' => 'firewall',
        'status' => ServiceStatus::READY,
    ]);
});

test('security score reflects applied controls', function () {
    $this->actingAs($this->user);

    $score = $this->server->securityScore();
    expect($score['total'])->toBe(5);
    $firewallCheck = collect($score['checks'])->firstWhere('key', 'firewall');
    expect($firewallCheck['passed'])->toBeTrue();

    $this->server->update(['auto_update' => true]);
    $this->server->jsonUpdate('feature_data', 'security', [
        'password_authentication' => ['enabled' => false],
    ]);

    $after = $this->server->refresh()->securityScore();
    expect($after['score'])->toBeGreaterThan($score['score']);
});

test('auto update runner dispatches only due servers', function () {
    Queue::fake();
    $this->travelTo(now()->startOfDay()->setTime(3, 0));

    $this->server->update(['status' => 'ready', 'auto_update' => true, 'auto_update_schedule' => '0 3 * * *']);

    $notDue = Server::factory()->create([
        'user_id' => $this->user->id,
        'project_id' => $this->user->current_project_id,
        'status' => 'ready',
        'auto_update' => true,
        'auto_update_schedule' => '0 4 * * *',
    ]);

    $this->artisan('servers:auto-update')->assertSuccessful();

    Queue::assertPushed(UpdateJob::class, 1);
    Queue::assertPushed(UpdateJob::class, fn (UpdateJob $job) => vitoPestFeatureSecurityTestJobServerId($job) === $this->server->id);
    Queue::assertNotPushed(UpdateJob::class, fn (UpdateJob $job) => vitoPestFeatureSecurityTestJobServerId($job) === $notDue->id);
});

const VITO_UPDATES_OUTPUT = "VITO_PKG|curl|8.5.0-1|8.5.0-2|noble-updates,noble-security|regular\nVITO_PKG|libfoo|1.0|1.1|noble-updates|held_back\nVITO_PKG|linux-generic|6.8.0.49|6.8.0.50|noble-updates|kernel\nVITO_PKG|Bad;Name|1.0|1.1|noble-updates|held_back\nAvailable updates:2\nKernel updates:1";

/**
 * @param  list<array{name: string, current: string, candidate: string, security: bool, kind: string}>|null  $packages
 * @param  list<string>  $approved
 */
function vitoPestFeatureSecurityTestSeedPackages(Server $server, array $approved = [], ?array $packages = null, bool $kernelApproved = false): void
{
    $server->jsonUpdate('feature_data', 'package_updates', [
        'packages' => $packages ?? [
            ['name' => 'curl', 'current' => '8.5.0-1', 'candidate' => '8.5.0-2', 'security' => true, 'kind' => 'regular'],
            ['name' => 'libfoo', 'current' => '1.0', 'candidate' => '1.1', 'security' => false, 'kind' => 'held_back'],
            ['name' => 'linux-generic', 'current' => '6.8.0.49', 'candidate' => '6.8.0.50', 'security' => false, 'kind' => 'kernel'],
        ],
        'approved' => $approved,
        'kernel_approved' => $kernelApproved,
        'notified' => [],
    ]);
}

function vitoPestFeatureSecurityTestProjectMember(Server $server, UserRole $role): User
{
    $user = User::factory()->create();
    $server->project->users()->create([
        'user_id' => $user->id,
        'role' => $role,
    ]);

    return $user;
}

test('check updates stores packages', function () {
    Notification::fake();
    SSH::fake(VITO_UPDATES_OUTPUT);
    $this->actingAs($this->user);

    $this->post(route('servers.check-for-updates', $this->server))->assertSessionDoesntHaveErrors();

    $this->server->refresh();
    expect($this->server->feature_data['package_updates']['packages'])->toBe([
        ['name' => 'curl', 'current' => '8.5.0-1', 'candidate' => '8.5.0-2', 'security' => true, 'kind' => 'regular'],
        ['name' => 'libfoo', 'current' => '1.0', 'candidate' => '1.1', 'security' => false, 'kind' => 'held_back'],
        ['name' => 'linux-generic', 'current' => '6.8.0.49', 'candidate' => '6.8.0.50', 'security' => false, 'kind' => 'kernel'],
    ]);
    expect($this->server->updates)->toBe(2);
    expect($this->server->kernel_updates)->toBe(1);
});

test('check prunes approvals no longer held back', function () {
    Notification::fake();
    vitoPestFeatureSecurityTestSeedPackages($this->server, ['gone', 'libfoo']);
    SSH::fake(VITO_UPDATES_OUTPUT);

    $this->server->checkForUpdates();

    expect($this->server->refresh()->feature_data['package_updates']['approved'])->toBe(['libfoo']);
});

test('unclassified check keeps stored kinds and approvals', function () {
    Notification::fake();
    vitoPestFeatureSecurityTestSeedPackages($this->server, ['libfoo']);
    SSH::fake("VITO_PKG|libfoo|1.0|1.1|noble-updates|held_back\nAvailable updates:1\nKernel updates:0\nPackages classified:0");

    $this->server->checkForUpdates();

    $this->server->refresh();
    expect($this->server->feature_data['package_updates']['approved'])->toBe(['libfoo']);
    expect(array_column($this->server->feature_data['package_updates']['packages'], 'kind'))->toBe(['held_back']);
    expect($this->server->updates)->toBe(1);
});

test('unclassified check lists unknown packages as regular, keeps kernels and drops gone packages', function () {
    Notification::fake();
    vitoPestFeatureSecurityTestSeedPackages($this->server, ['libfoo']);
    SSH::fake("VITO_PKG|libbar|1.0|1.1|noble-updates|held_back\nVITO_PKG|linux-image-generic|6.8.0.49|6.8.0.50|noble-updates|kernel\nAvailable updates:1\nKernel updates:1\nPackages classified:0");

    $this->server->checkForUpdates();

    $stored = $this->server->refresh()->feature_data['package_updates'];
    expect(array_column($stored['packages'], 'kind', 'name'))->toBe(['libbar' => 'regular', 'linux-image-generic' => 'kernel']);
    expect($stored['approved'])->toBe([]);
    expect($stored['notified'])->toBe(['linux-image-generic' => '6.8.0.50']);
    Notification::assertSentTo($this->user, PackageUpdatesAwaitingAction::class,
        fn (PackageUpdatesAwaitingAction $notification) => $notification->packages === ['linux-image-generic']);
});

test('unclassified check with no packages clears stored state', function () {
    Notification::fake();
    vitoPestFeatureSecurityTestSeedPackages($this->server, ['libfoo'], null, true);
    SSH::fake("Available updates:0\nKernel updates:0\nPackages classified:0");

    $this->server->checkForUpdates();

    $stored = $this->server->refresh()->feature_data['package_updates'];
    expect($stored['packages'])->toBe([]);
    expect($stored['approved'])->toBe([]);
    expect($stored['kernel_approved'])->toBeFalse();
    Notification::assertNothingSent();
});

test('phased updates are not counted as ready to install', function () {
    Notification::fake();
    SSH::fake(implode("\n", [
        'VITO_PKG|apt|3.2.1ubuntu0.1|3.2.2ubuntu0.1|resolute-updates|held_back',
        'VITO_PKG|gpgv|2.4.8-4ubuntu3.1|2.4.8-4ubuntu3.2|resolute-updates|held_back',
        'VITO_PKG|libapt-pkg7.0|3.2.1ubuntu0.1|3.2.2ubuntu0.1|resolute-updates|held_back',
        'VITO_PKG|libldap-common|2.6.10+dfsg-1ubuntu5|2.6.13+dfsg-0ubuntu0.26.04.1|resolute-updates|held_back',
        'VITO_PKG|libldap2|2.6.10+dfsg-1ubuntu5|2.6.13+dfsg-0ubuntu0.26.04.1|resolute-updates|held_back',
        'VITO_PKG|tmux|3.6a-2ubuntu0.2|3.6a-2ubuntu0.3|resolute-updates|held_back',
        'Available updates:6',
        'Kernel updates:0',
        'Packages classified:1',
    ]));
    $this->actingAs($this->user);

    $this->post(route('servers.check-for-updates', $this->server))
        ->assertSessionHas('info', 'Updates ready to install: 0, held-back upgrades awaiting approval: 6');

    $this->server->refresh();
    expect($this->server->updateCounts())->toBe(['installable' => 0, 'awaiting_approval' => 6, 'kernel' => 0]);
    expect(collect($this->server->getWarnings())->pluck('key')->all())->toBe(['held_back_awaiting_approval']);
});

test('periodic check populates packages', function () {
    Notification::fake();
    SSH::fake(VITO_UPDATES_OUTPUT);

    CheckForUpdatesJob::dispatchSync($this->server);

    expect($this->server->refresh()->feature_data['package_updates']['packages'])->not->toBeEmpty();
});

test('emails admins on new held-back or kernel package', function () {
    Notification::fake();
    $admin = vitoPestFeatureSecurityTestProjectMember($this->server, UserRole::ADMIN);
    $member = vitoPestFeatureSecurityTestProjectMember($this->server, UserRole::USER);
    SSH::fake(VITO_UPDATES_OUTPUT);

    $this->server->checkForUpdates();

    Notification::assertSentTo([$this->user, $admin], PackageUpdatesAwaitingAction::class,
        fn (PackageUpdatesAwaitingAction $notification) => $notification->packages === ['libfoo', 'linux-generic']);
    Notification::assertNotSentTo($member, PackageUpdatesAwaitingAction::class);
});

test('does not re-send when the awaiting set is unchanged', function () {
    Notification::fake();
    vitoPestFeatureSecurityTestProjectMember($this->server, UserRole::ADMIN);
    SSH::fake(VITO_UPDATES_OUTPUT);

    $this->server->checkForUpdates();
    $this->server->checkForUpdates();

    Notification::assertSentTimes(PackageUpdatesAwaitingAction::class, 2);
});

test('sends again when a new awaiting package appears', function () {
    Notification::fake();
    SSH::fake(VITO_UPDATES_OUTPUT);
    $this->server->checkForUpdates();

    SSH::fake(VITO_UPDATES_OUTPUT."\nVITO_PKG|linux-image-generic|6.8.0.49|6.8.0.50|noble-updates|kernel");
    $this->server->checkForUpdates();

    Notification::assertSentTimes(PackageUpdatesAwaitingAction::class, 2);
    Notification::assertSentTo($this->user, PackageUpdatesAwaitingAction::class,
        fn (PackageUpdatesAwaitingAction $notification) => $notification->packages === ['linux-image-generic']);
});

test('sends again when a new version of a notified package appears', function () {
    Notification::fake();
    SSH::fake(VITO_UPDATES_OUTPUT);
    $this->server->checkForUpdates();
    $this->server->jsonUpdate('feature_data', 'package_updates', [...$this->server->refresh()->feature_data['package_updates'], 'ignored' => ['libfoo' => '1.1']]);

    SSH::fake("VITO_PKG|libfoo|1.0|1.2|noble-updates|held_back\nVITO_PKG|linux-generic|6.8.0.49|6.8.0.50|noble-updates|kernel\nAvailable updates:1\nKernel updates:1");
    $this->server->checkForUpdates();

    Notification::assertSentTimes(PackageUpdatesAwaitingAction::class, 2);
    Notification::assertSentTo($this->user, PackageUpdatesAwaitingAction::class,
        fn (PackageUpdatesAwaitingAction $notification) => $notification->packages === ['libfoo']);
    expect($this->server->refresh()->feature_data['package_updates']['notified'])->toBe(['libfoo' => '1.2', 'linux-generic' => '6.8.0.50']);
});

test('no email for regular-only updates', function () {
    Notification::fake();
    SSH::fake("VITO_PKG|curl|8.5.0-1|8.5.0-2|noble-updates,noble-security|regular\nAvailable updates:1\nKernel updates:0");

    $this->server->checkForUpdates();

    Notification::assertNothingSent();
});

test('upgrade script never prompts', function () {
    $script = view('ssh.os.upgrade', ['packages' => "'libfoo=1.1'", 'packageNames' => "'libfoo'", 'kernelPackages' => "'linux-generic=6.8.0.50'", 'kernelPackageNames' => "'linux-generic'"])->render();

    $lines = collect(explode("\n", $script))
        ->filter(fn (string $line) => str_contains($line, 'apt-get') && (str_contains($line, ' upgrade ') || str_contains($line, ' install ')));

    expect($lines)->not->toBeEmpty();
    $lines->each(fn (string $line) => expect($line)->toContain('--force-confdef')->toContain('--force-confold')->toContain('UCF_FORCE_CONFFOLD=1'));

    collect(explode("\n", $script))
        ->filter(fn (string $line) => str_contains($line, 'apt-get '))
        ->each(fn (string $line) => expect($line)->toContain('DEBIAN_FRONTEND=noninteractive')->toContain('< /dev/null'));
});

test('every apt command that can configure packages never prompts', function () {
    $commands = collect(File::allFiles(resource_path('views/ssh')))
        ->flatMap(fn (SplFileInfo $file) => collect(preg_split('/\n|&&|\|\||;|\|/', (string) preg_replace(['/\{\{.*?\}\}|\{!!.*?!!\}/', '/\s*\\\\\n\s*/'], ['blade', ' '], $file->getContents())))
            ->filter(fn (string $command) => preg_match('/\bapt(-get)?(?![^(]*\s-s\s)(\s+(blade|["$-]\S+(\s+[^\s-]\S*)?))*\s+(install|reinstall|upgrade|dist-upgrade|full-upgrade|remove|purge|autoremove|autopurge|build-dep|satisfy)\b|\bdpkg\s+(-\S+\s+)*(-i|--install|--configure)\b/', $command) === 1)
            ->map(fn (string $command) => $file->getRelativePathname().': '.trim($command)))
        ->values();

    expect($commands)->not->toBeEmpty()
        ->and($commands->reject(fn (string $command) => preg_match('/sudo DEBIAN_FRONTEND=noninteractive ([A-Z_]+=\S+ )*(apt(-get)?|dpkg) .*--force-confdef.*--force-confold/', $command) === 1)->all())->toBe([]);
});

test('detection script skips pinned packages and survives a failed simulation', function () {
    $script = view('ssh.os.available-updates')->render();

    expect($script)
        ->toContain('apt-mark showhold')
        ->toContain('|| SIMULATED=0')
        ->toContain('Packages classified:$SIMULATED')
        ->toContain('apt list --upgradable < /dev/null > "$UPGRADABLE" 2>/dev/null; then')
        ->toContain('exit 1')
        ->toContain('(name in pinned)')
        ->toContain('kind = (name in inst) ? "regular"')
        ->toContain('|| APT_UPDATE_STATUS=$?')
        ->toContain('Could not get lock')
        ->toContain('<<< "$APT_UPDATE"');
});

test('approval changes broadcast the server update', function () {
    Event::fake([SocketEvent::class]);
    vitoPestFeatureSecurityTestSeedPackages($this->server);
    $this->actingAs($this->user);

    $this->post(route('security.updates.approvals', $this->server), ['kernel' => true, 'approved' => true, 'candidates' => ['linux-generic' => '6.8.0.50']])
        ->assertSessionDoesntHaveErrors();

    Event::assertDispatched(SocketEvent::class, fn (SocketEvent $event): bool => $event->data->type === 'server.updated'
        && ($event->data->data['kernel_updates_approved'] ?? null) === true);
});

test('ignore held-back package hides it from the approval warning', function () {
    vitoPestFeatureSecurityTestSeedPackages($this->server, ['libfoo']);
    $this->actingAs($this->user);

    $this->post(route('security.updates.approvals', $this->server), ['package' => 'libfoo', 'candidate' => '1.1', 'ignored' => true])
        ->assertSessionDoesntHaveErrors();

    $this->server->refresh();
    $libfoo = collect($this->server->packageUpdates())->firstWhere('name', 'libfoo');
    expect($libfoo['ignored'])->toBeTrue();
    expect($this->server->feature_data['package_updates']['ignored'])->toBe(['libfoo' => '1.1']);
    expect($libfoo['approved'])->toBeFalse();
    expect($this->server->updateCounts()['awaiting_approval'])->toBe(0);
    expect(collect($this->server->getWarnings())->pluck('key'))->not->toContain('held_back_awaiting_approval');
});

test('unignore and approve clear the ignore', function () {
    vitoPestFeatureSecurityTestSeedPackages($this->server);
    $this->actingAs($this->user);

    $this->post(route('security.updates.approvals', $this->server), ['package' => 'libfoo', 'candidate' => '1.1', 'ignored' => true]);
    $this->post(route('security.updates.approvals', $this->server), ['package' => 'libfoo', 'candidate' => '1.1', 'ignored' => false])
        ->assertSessionDoesntHaveErrors();
    expect($this->server->refresh()->feature_data['package_updates']['ignored'])->toBe([]);

    $this->post(route('security.updates.approvals', $this->server), ['package' => 'libfoo', 'candidate' => '1.1', 'ignored' => true]);
    $this->post(route('security.updates.approvals', $this->server), ['package' => 'libfoo', 'candidate' => '1.1', 'approved' => true])
        ->assertSessionDoesntHaveErrors();
    $stored = $this->server->refresh()->feature_data['package_updates'];
    expect($stored['ignored'])->toBe([]);
    expect($stored['approved'])->toBe(['libfoo']);

    $this->post(route('security.updates.approvals', $this->server), ['package' => 'libfoo', 'candidate' => '1.1', 'ignored' => true])
        ->assertSessionDoesntHaveErrors();
    $stored = $this->server->refresh()->feature_data['package_updates'];
    expect($stored['approved'])->toBe([]);
    expect($stored['ignored'])->toBe(['libfoo' => '1.1']);
});

test('cannot ignore kernel updates or send approved and ignored together', function (array $input) {
    vitoPestFeatureSecurityTestSeedPackages($this->server);
    $this->actingAs($this->user);

    $this->post(route('security.updates.approvals', $this->server), $input)
        ->assertSessionHasErrors();
})->with([
    'kernel ignore' => [['kernel' => true, 'ignored' => true]],
    'both flags' => [['package' => 'libfoo', 'candidate' => '1.1', 'approved' => true, 'ignored' => true]],
]);

test('ignore clears back to pending when a new version is available', function () {
    Notification::fake();
    vitoPestFeatureSecurityTestSeedPackages($this->server);
    $this->server->jsonUpdate('feature_data', 'package_updates', [...$this->server->feature_data['package_updates'], 'ignored' => ['libfoo' => '1.1']]);
    expect($this->server->refresh()->updateCounts()['awaiting_approval'])->toBe(0);

    SSH::fake("VITO_PKG|libfoo|1.0|1.2|noble-updates|held_back\nAvailable updates:1\nKernel updates:0");
    $this->server->checkForUpdates();

    $this->server->refresh();
    $libfoo = collect($this->server->packageUpdates())->firstWhere('name', 'libfoo');
    expect($libfoo['candidate'])->toBe('1.2');
    expect($libfoo['ignored'])->toBeFalse();
    expect($libfoo['approved'])->toBeFalse();
    expect($this->server->feature_data['package_updates']['ignored'])->toBe([]);
    expect($this->server->updateCounts()['awaiting_approval'])->toBe(1);
    expect(collect($this->server->getWarnings())->firstWhere('key', 'held_back_awaiting_approval')['count'])->toBe(1);
});

test('approval requests with a non-string package are rejected as invalid', function () {
    vitoPestFeatureSecurityTestSeedPackages($this->server);
    $this->actingAs($this->user);

    $this->post(route('security.updates.approvals', $this->server), ['package' => ['libfoo'], 'candidate' => '1.1', 'approved' => true])
        ->assertSessionHasErrors('package');
});

test('version maps are compared exactly, ignoring key order', function () {
    expect(Server::sameCandidates(['b' => '2', 'a' => '1.1'], ['a' => '1.1', 'b' => '2']))->toBeTrue()
        ->and(Server::sameCandidates(['a' => '1.10'], ['a' => '1.1']))->toBeFalse()
        ->and(Server::sameCandidates(['a' => '1e3'], ['a' => '1000']))->toBeFalse()
        ->and(Server::sameCandidates(['a' => 1.1], ['a' => '1.1']))->toBeFalse()
        ->and(Server::sameCandidates(['a' => '1.1', 'b' => '2'], ['a' => '1.1']))->toBeFalse()
        ->and(Server::sameCandidates('1.1', ['a' => '1.1']))->toBeFalse();
});

test('approve all pending rejects numerically equal but different versions', function () {
    vitoPestFeatureSecurityTestSeedPackages($this->server, packages: [
        ['name' => 'libfoo', 'current' => '1.0', 'candidate' => '1.10', 'security' => false, 'kind' => 'held_back'],
    ]);
    $this->actingAs($this->user);

    $this->post(route('security.updates.approve-pending', $this->server), ['candidates' => ['libfoo' => '1.1']])
        ->assertSessionHasErrors('candidates');
});

test('kernel approval clears when a kernel version changes to a numerically equal string', function () {
    Notification::fake();
    vitoPestFeatureSecurityTestSeedPackages($this->server, packages: [
        ['name' => 'linux-generic', 'current' => '1.0', 'candidate' => '1.10', 'security' => false, 'kind' => 'kernel'],
    ], kernelApproved: true);
    SSH::fake("VITO_PKG|linux-generic|1.0|1.1|noble-updates|kernel\nAvailable updates:0\nKernel updates:1\nPackages classified:1");

    $this->server->checkForUpdates();

    expect($this->server->refresh()->kernelUpdatesApproved())->toBeFalse();
});

test('kernel approval does not cover a package newly classified as kernel', function () {
    Notification::fake();
    vitoPestFeatureSecurityTestSeedPackages($this->server, packages: [
        ['name' => 'linux-generic', 'current' => '1.0', 'candidate' => '1.1', 'security' => false, 'kind' => 'kernel'],
        ['name' => 'linux-tools-common', 'current' => '1.0', 'candidate' => '1.1', 'security' => false, 'kind' => 'regular'],
    ], kernelApproved: true);
    SSH::fake("VITO_PKG|linux-generic|1.0|1.1|noble-updates|kernel\nVITO_PKG|linux-tools-common|1.0|1.1|noble-updates|kernel\nAvailable updates:0\nKernel updates:2\nPackages classified:1");

    $this->server->checkForUpdates();

    expect($this->server->refresh()->kernelUpdatesApproved())->toBeFalse();
});

test('kernel approval survives a check with unchanged kernel versions', function () {
    Notification::fake();
    vitoPestFeatureSecurityTestSeedPackages($this->server, packages: [
        ['name' => 'linux-headers-generic', 'current' => '1.0', 'candidate' => '1.1', 'security' => false, 'kind' => 'kernel'],
        ['name' => 'linux-generic', 'current' => '1.0', 'candidate' => '1.1', 'security' => false, 'kind' => 'kernel'],
    ], kernelApproved: true);
    SSH::fake("VITO_PKG|linux-generic|1.0|1.1|noble-updates|kernel\nVITO_PKG|linux-headers-generic|1.0|1.1|noble-updates|kernel\nAvailable updates:0\nKernel updates:2\nPackages classified:1");

    $this->server->checkForUpdates();

    expect($this->server->refresh()->kernelUpdatesApproved())->toBeTrue();
});

test('skipped approved packages stay listed when the post-update check fails', function () {
    Queue::fake([CheckForUpdatesJob::class]);
    vitoPestFeatureSecurityTestSeedPackages($this->server, ['libfoo'], [
        ['name' => 'libfoo', 'current' => '1.0', 'candidate' => '1.1', 'security' => false, 'kind' => 'held_back'],
        ['name' => 'libbar', 'current' => '1.0', 'candidate' => '1.1', 'security' => false, 'kind' => 'held_back'],
    ]);
    $this->server->jsonUpdate('feature_data', 'package_updates', [...$this->server->feature_data['package_updates'], 'approved' => ['libfoo', 'libbar']]);
    SSH::fake("Skipped package:libfoo|would remove libbar\nPackages upgraded:1\nKernel upgraded:0\nReboot required:0");
    SSH::execWillFail('apt list --upgradable');

    (new UpdateJob($this->server))->handle();

    expect(array_column($this->server->refresh()->packageUpdates(), 'name'))->toBe(['libfoo']);
});

test('a failed notification does not fail the check and is retried', function () {
    Notification::shouldReceive('send')->once()->andThrow(new RuntimeException('mail down'));
    vitoPestFeatureSecurityTestSeedPackages($this->server, packages: []);
    SSH::fake("VITO_PKG|libfoo|1.0|1.1|noble-updates|held_back\nAvailable updates:1\nKernel updates:0\nPackages classified:1");

    $this->server->checkForUpdates();

    $stored = $this->server->refresh()->feature_data['package_updates'];
    expect(array_column($stored['packages'], 'name'))->toBe(['libfoo']);
    expect($stored['notified'])->toBe([]);
});

test('an older update check cannot overwrite a newer one', function () {
    Notification::fake();
    vitoPestFeatureSecurityTestSeedPackages($this->server);
    $this->server->jsonUpdate('feature_data', 'package_updates', [...$this->server->feature_data['package_updates'], 'approved' => ['libfoo'], 'check_started' => 1, 'checked' => 2]);
    SSH::fake("VITO_PKG|libfoo|1.0|1.2|noble-updates|held_back\nAvailable updates:1\nKernel updates:0\nPackages classified:1");

    $this->server->checkForUpdates();

    $stored = $this->server->refresh()->feature_data['package_updates'];
    expect(collect($stored['packages'])->firstWhere('name', 'libfoo')['candidate'])->toBe('1.1');
    expect($stored['approved'])->toBe(['libfoo']);
    expect($stored['checked'])->toBe(2);
});

test('update checks are ordered by a counter and record the newest result', function () {
    Notification::fake();
    vitoPestFeatureSecurityTestSeedPackages($this->server);
    SSH::fake("VITO_PKG|libfoo|1.0|1.2|noble-updates|held_back\nAvailable updates:1\nKernel updates:0\nPackages classified:1");

    $this->server->checkForUpdates();
    $this->server->checkForUpdates();

    $stored = $this->server->refresh()->feature_data['package_updates'];
    expect($stored['check_started'])->toBe(2)
        ->and($stored['checked'])->toBe(2)
        ->and(collect($stored['packages'])->firstWhere('name', 'libfoo')['candidate'])->toBe('1.2');
});

test('the post-update fallback supersedes checks that were already running', function () {
    vitoPestFeatureSecurityTestSeedPackages($this->server);
    $this->server->jsonUpdate('feature_data', 'package_updates', [...$this->server->feature_data['package_updates'], 'check_started' => 4, 'checked' => 2]);

    $this->server->forgetInstalledUpdates(['libfoo']);

    expect($this->server->refresh()->feature_data['package_updates']['checked'])->toBe(4);
});

test('approvals clear back to pending when a new version is available', function () {
    Notification::fake();
    vitoPestFeatureSecurityTestSeedPackages($this->server, ['libfoo'], kernelApproved: true);
    SSH::fake("VITO_PKG|libfoo|1.0|1.2|noble-updates|held_back\nVITO_PKG|linux-generic|6.8.0.49|6.8.0.51|noble-updates|kernel\nAvailable updates:1\nKernel updates:1");

    $this->server->checkForUpdates();

    $stored = $this->server->refresh()->feature_data['package_updates'];
    expect($stored['approved'])->toBe([]);
    expect($stored['kernel_approved'])->toBeFalse();
    expect($this->server->updateCounts()['awaiting_approval'])->toBe(1);
    Notification::assertSentTo($this->user, PackageUpdatesAwaitingAction::class,
        fn (PackageUpdatesAwaitingAction $notification) => $notification->packages === ['libfoo', 'linux-generic']);
});

test('approvals survive a check while the same version is still available', function () {
    Notification::fake();
    vitoPestFeatureSecurityTestSeedPackages($this->server, ['libfoo'], kernelApproved: true);
    SSH::fake("VITO_PKG|libfoo|1.0|1.1|noble-updates|held_back\nVITO_PKG|linux-generic|6.8.0.49|6.8.0.50|noble-updates|kernel\nAvailable updates:1\nKernel updates:1");

    $this->server->checkForUpdates();

    $stored = $this->server->refresh()->feature_data['package_updates'];
    expect($stored['approved'])->toBe(['libfoo']);
    expect($stored['kernel_approved'])->toBeTrue();
});

test('ignore survives a check while the same version is still held back', function () {
    Notification::fake();
    vitoPestFeatureSecurityTestSeedPackages($this->server);
    $this->server->jsonUpdate('feature_data', 'package_updates', [...$this->server->feature_data['package_updates'], 'ignored' => ['libfoo' => '1.1']]);
    SSH::fake("VITO_PKG|libfoo|1.0|1.1|noble-updates|held_back\nAvailable updates:1\nKernel updates:0");

    $this->server->checkForUpdates();

    expect($this->server->refresh()->feature_data['package_updates']['ignored'])->toBe(['libfoo' => '1.1']);
    expect($this->server->updateCounts()['awaiting_approval'])->toBe(0);
});

test('ignore is dropped once the package is no longer held back', function () {
    Notification::fake();
    vitoPestFeatureSecurityTestSeedPackages($this->server);
    $this->server->jsonUpdate('feature_data', 'package_updates', [...$this->server->feature_data['package_updates'], 'ignored' => ['libfoo' => '1.1']]);
    SSH::fake("VITO_PKG|libfoo|1.0|1.1|noble-updates|regular\nAvailable updates:1\nKernel updates:0");

    $this->server->checkForUpdates();

    $stored = $this->server->refresh()->feature_data['package_updates'];
    expect($stored['ignored'])->toBe([]);
    expect($this->server->updateCounts()['installable'])->toBe(1);
});

test('approve all pending approves only pending held-back packages', function () {
    vitoPestFeatureSecurityTestSeedPackages($this->server, ['libbar'], [
        ['name' => 'curl', 'current' => '8.5.0-1', 'candidate' => '8.5.0-2', 'security' => true, 'kind' => 'regular'],
        ['name' => 'libfoo', 'current' => '1.0', 'candidate' => '1.1', 'security' => false, 'kind' => 'held_back'],
        ['name' => 'libbar', 'current' => '1.0', 'candidate' => '1.1', 'security' => false, 'kind' => 'held_back'],
        ['name' => 'libbaz', 'current' => '1.0', 'candidate' => '1.1', 'security' => false, 'kind' => 'held_back'],
        ['name' => 'libqux', 'current' => '1.0', 'candidate' => '1.1', 'security' => false, 'kind' => 'held_back'],
        ['name' => 'linux-generic', 'current' => '6.8.0.49', 'candidate' => '6.8.0.50', 'security' => false, 'kind' => 'kernel'],
    ]);
    $this->server->jsonUpdate('feature_data', 'package_updates', [...$this->server->feature_data['package_updates'], 'ignored' => ['libbaz' => '1.1']]);
    $this->actingAs($this->user);

    $this->post(route('security.updates.approve-pending', $this->server), ['candidates' => ['libfoo' => '1.1', 'libqux' => '1.1']])
        ->assertSessionDoesntHaveErrors();

    $stored = $this->server->refresh()->feature_data['package_updates'];
    expect($stored['approved'])->toBe(['libbar', 'libfoo', 'libqux']);
    expect($stored['ignored'])->toBe(['libbaz' => '1.1']);
    expect($this->server->kernelUpdatesApproved())->toBeFalse();
    expect($this->server->updateCounts()['awaiting_approval'])->toBe(0);
});

test('approve all pending is rejected when the pending list changed', function (array $candidates) {
    vitoPestFeatureSecurityTestSeedPackages($this->server);
    $this->actingAs($this->user);

    $this->post(route('security.updates.approve-pending', $this->server), ['candidates' => $candidates])
        ->assertSessionHasErrors('candidates');

    expect($this->server->refresh()->feature_data['package_updates']['approved'])->toBe([]);
})->with([
    'newer version' => [['libfoo' => '1.0']],
    'new package' => [['libfoo' => '1.1', 'libnew' => '2.0']],
    'missing' => [[]],
]);

test('approvals work for package names containing dots', function () {
    vitoPestFeatureSecurityTestSeedPackages($this->server, packages: [
        ['name' => 'libpython3.12-minimal', 'current' => '3.12.3-1', 'candidate' => '3.12.3-1ubuntu0.2', 'security' => true, 'kind' => 'held_back'],
        ['name' => 'linux-image-6.8.0-50-generic', 'current' => '6.8.0-49.49', 'candidate' => '6.8.0-50.50', 'security' => false, 'kind' => 'kernel'],
    ]);
    $this->actingAs($this->user);

    $this->post(route('security.updates.approve-pending', $this->server), ['candidates' => ['libpython3.12-minimal' => '3.12.3-1ubuntu0.2']])
        ->assertSessionDoesntHaveErrors();
    $this->post(route('security.updates.approvals', $this->server), ['kernel' => true, 'approved' => true, 'candidates' => ['linux-image-6.8.0-50-generic' => '6.8.0-50.50']])
        ->assertSessionDoesntHaveErrors();

    $this->server->refresh();
    expect($this->server->feature_data['package_updates']['approved'])->toBe(['libpython3.12-minimal']);
    expect($this->server->kernelUpdatesApproved())->toBeTrue();
});

test('approvals report busy instead of failing while updates are being refreshed', function () {
    vitoPestFeatureSecurityTestSeedPackages($this->server);
    $lock = Mockery::mock(Lock::class);
    $lock->shouldReceive('block')->andThrow(new LockTimeoutException);
    Cache::shouldReceive('lock')->andReturn($lock);

    expect(fn () => app(ManageUpdateApproval::class)->update($this->server, ['package' => 'libfoo', 'candidate' => '1.1', 'approved' => true]))
        ->toThrow(ValidationException::class, 'Updates are being refreshed. Try again in a moment.');
});

test('security toggles report busy instead of failing while updates are being refreshed', function () {
    $lock = Mockery::mock(Lock::class);
    $lock->shouldReceive('block')->andThrow(new LockTimeoutException);
    Cache::shouldReceive('lock')->andReturn($lock);

    expect(fn () => app(ManagePasswordAuth::class)->update($this->server, ['enabled' => false]))
        ->toThrow(ValidationException::class, 'Updates are being refreshed. Try again in a moment.');
});

test('a failed password auth job marks the control failed even while the update lock is busy', function () {
    vitoPestFeatureSecurityTestSeedPackages($this->server, ['libfoo']);
    $this->server->jsonUpdate('feature_data', 'security', ['password_authentication' => ['enabled' => false, 'status' => SecurityControlStatus::UPDATING->value]]);
    $lock = Mockery::mock(Lock::class);
    $lock->shouldReceive('block')->andThrow(new LockTimeoutException);
    Cache::shouldReceive('lock')->andReturn($lock);

    (new ApplyPasswordAuthJob($this->server, false))->failed(new Exception('ssh failed'));

    $featureData = $this->server->refresh()->feature_data;
    expect($featureData['security']['password_authentication']['status'])->toBe(SecurityControlStatus::FAILED->value)
        ->and($featureData['security']['password_authentication']['enabled'])->toBeFalse()
        ->and($featureData['package_updates']['approved'])->toBe(['libfoo']);
});

test('approve all pending fails when nothing is pending', function () {
    vitoPestFeatureSecurityTestSeedPackages($this->server, ['libfoo']);
    $this->actingAs($this->user);

    $this->post(route('security.updates.approve-pending', $this->server))
        ->assertSessionHasErrors('package');
});

test('approve all pending requires update permission', function () {
    vitoPestFeatureSecurityTestSeedPackages($this->server);
    $this->actingAs(vitoPestFeatureSecurityTestProjectMember($this->server, UserRole::USER));

    $this->post(route('security.updates.approve-pending', $this->server))
        ->assertForbidden();
});

test('approval changes are rejected while the server is updating', function (string $route, array $input) {
    vitoPestFeatureSecurityTestSeedPackages($this->server, ['libfoo'], [
        ['name' => 'libfoo', 'current' => '1.0', 'candidate' => '1.1', 'security' => false, 'kind' => 'held_back'],
        ['name' => 'libbar', 'current' => '1.0', 'candidate' => '1.1', 'security' => false, 'kind' => 'held_back'],
    ]);
    $this->server->update(['status' => ServerStatus::UPDATING]);
    $before = $this->server->refresh()->feature_data;
    $this->actingAs($this->user);

    $this->post(route($route, $this->server), $input)
        ->assertSessionHasErrors(['package' => 'Updates are being applied. Try again once the update run finishes.']);

    expect($this->server->refresh()->feature_data)->toBe($before);
})->with([
    'approve' => ['security.updates.approvals', ['package' => 'libbar', 'candidate' => '1.1', 'approved' => true]],
    'revoke' => ['security.updates.approvals', ['package' => 'libfoo', 'candidate' => '1.1', 'approved' => false]],
    'ignore' => ['security.updates.approvals', ['package' => 'libbar', 'candidate' => '1.1', 'ignored' => true]],
    'approve pending' => ['security.updates.approve-pending', ['candidates' => ['libbar' => '1.1']]],
]);

test('approve held-back package', function () {
    vitoPestFeatureSecurityTestSeedPackages($this->server);
    $this->actingAs($this->user);

    $this->post(route('security.updates.approvals', $this->server), [
        'package' => 'libfoo',
        'candidate' => '1.1',
        'approved' => true,
    ])->assertSessionDoesntHaveErrors();

    expect($this->server->refresh()->feature_data['package_updates']['approved'])->toBe(['libfoo']);
});

test('revoke update approval', function () {
    vitoPestFeatureSecurityTestSeedPackages($this->server, ['libfoo']);
    $this->actingAs($this->user);

    $this->post(route('security.updates.approvals', $this->server), [
        'package' => 'libfoo',
        'candidate' => '1.1',
        'approved' => false,
    ])->assertSessionDoesntHaveErrors();

    expect($this->server->refresh()->feature_data['package_updates']['approved'])->toBe([]);
});

test('cannot approve packages that are not held back', function (string $package) {
    vitoPestFeatureSecurityTestSeedPackages($this->server);
    $this->actingAs($this->user);

    $this->post(route('security.updates.approvals', $this->server), [
        'package' => $package,
        'candidate' => '1.1',
        'approved' => true,
    ])->assertSessionHasErrors('package');

    expect($this->server->refresh()->feature_data['package_updates']['approved'])->toBe([]);
})->with([
    'regular' => ['curl'],
    'kernel' => ['linux-generic'],
    'unknown' => ['nope'],
    'injection' => ['libfoo; rm -rf /'],
]);

test('approval requires update permission', function () {
    vitoPestFeatureSecurityTestSeedPackages($this->server);
    $member = vitoPestFeatureSecurityTestProjectMember($this->server, UserRole::USER);
    $member->update(['current_project_id' => $this->server->project_id]);
    $this->actingAs($member);

    $this->post(route('security.updates.approvals', $this->server), [
        'package' => 'libfoo',
        'candidate' => '1.1',
        'approved' => true,
    ])->assertForbidden();
});

test('update installs approved packages and clears approvals', function () {
    vitoPestFeatureSecurityTestSeedPackages($this->server, ['libfoo']);
    SSH::fake("VITO_PKG|libfoo|1.0|1.1|noble-updates|held_back\nPackages upgraded:2\nReboot required:0\nAvailable updates:1\nKernel updates:0");

    app(Update::class)->update($this->server);

    SSH::assertExecutedContains("HELD_BACK=$(vito_current_pins 'libfoo=1.1')");
    SSH::assertExecutedContains("apt-mark showauto 'libfoo'");
    expect($this->server->refresh()->feature_data['package_updates']['approved'])->toBe([]);
});

test('approved install template refuses removals', function () {
    $script = view('ssh.os.upgrade', ['packages' => "'libfoo=1.1'", 'packageNames' => "'libfoo'", 'kernelPackages' => "'linux-generic=6.8.0.50'", 'kernelPackageNames' => "'linux-generic'"])->render();

    $lines = collect(explode("\n", $script))->filter(fn (string $line) => str_contains($line, 'install --only-upgrade') && str_contains($line, ' -y '));

    expect($lines)->toHaveCount(2);
    $lines->each(fn (string $line) => expect($line)->toContain('--no-remove'));
});

test('upgrade script installs regular, then held-back, then kernel packages', function () {
    $lines = collect(explode("\n", view('ssh.os.upgrade', ['packages' => "'libfoo=1.1'", 'packageNames' => "'libfoo'", 'kernelPackages' => "'linux-generic=6.8.0.50'", 'kernelPackageNames' => "'linux-generic'"])->render()));

    $upgrade = $lines->search(fn (string $line) => str_contains($line, ' upgrade -y'));
    $autoremove = $lines->search(fn (string $line) => str_contains($line, 'autoremove -y'));
    $heldBack = $lines->search(fn (string $line) => str_contains($line, 'install --only-upgrade --no-remove -y $HELD_BACK'));
    $kernel = $lines->search(fn (string $line) => str_contains($line, 'install --only-upgrade --no-remove -y $KERNEL'));

    expect($lines->contains("HELD_BACK=$(vito_current_pins 'libfoo=1.1') || true"))->toBeTrue()
        ->and($lines->contains(fn (string $line) => str_starts_with($line, "KERNEL=$(vito_current_pins 'linux-generic=6.8.0.50') || { KERNEL=\"\"; printf '%s|approved kernel version is no longer the candidate\\n' 'linux-generic' >> \"\$SKIPPED_LOG\"; }")))->toBeTrue();

    expect($upgrade)->toBeInt()
        ->and($autoremove)->toBeGreaterThan($upgrade)
        ->and($heldBack)->toBeGreaterThan($autoremove)
        ->and($kernel)->toBeGreaterThan($heldBack);
});

test('upgrade script checks approved pins before installing them', function () {
    $lines = collect(explode("\n", view('ssh.os.upgrade', ['packages' => "'libfoo=1.1'", 'packageNames' => "'libfoo'", 'kernelPackages' => "'linux-generic=6.8.0.50'", 'kernelPackageNames' => "'linux-generic'"])->render()));

    $heldBackCheck = $lines->search(fn (string $line) => str_contains($line, 'HELD_BACK=$(vito_unblocked $HELD_BACK)'));
    $heldBackCombined = $lines->search(fn (string $line) => str_contains($line, 'HELD_BACK_BLOCKER=$(vito_blocker $HELD_BACK)'));
    $heldBack = $lines->search(fn (string $line) => str_contains($line, 'install --only-upgrade --no-remove -y $HELD_BACK'));
    $kernelCheck = $lines->search(fn (string $line) => str_contains($line, 'vito_blocker $KERNEL'));
    $kernel = $lines->search(fn (string $line) => str_contains($line, 'install --only-upgrade --no-remove -y $KERNEL'));
    $guardOn = $lines->search(fn (string $line) => $line === 'VITO_KERNEL_GUARD=1');
    $guardOff = $lines->search(fn (string $line) => $line === 'VITO_KERNEL_GUARD=0');

    expect($guardOn)->toBeInt()
        ->and($heldBackCheck)->toBeGreaterThan($guardOn)
        ->and($heldBackCombined)->toBeGreaterThan($heldBackCheck)
        ->and($heldBack)->toBeGreaterThan($heldBackCombined)
        ->and($guardOff)->toBeGreaterThan($heldBack)
        ->and($kernelCheck)->toBeGreaterThan($guardOff)
        ->and($kernel)->toBeGreaterThan($kernelCheck)
        ->and($lines->implode("\n"))->toContain(OS::KERNEL_PACKAGE);
});

test('skip reasons are recorded and shown until the candidate changes', function () {
    Notification::fake();
    vitoPestFeatureSecurityTestSeedPackages($this->server, ['libfoo'], kernelApproved: true);
    SSH::fake("Skipped package:libfoo|would remove libbar\nSkipped package:linux-generic|Unable to correct problems\nVITO_PKG|libfoo|1.0|1.1|noble-updates|held_back\nVITO_PKG|linux-generic|6.8.0.49|6.8.0.50|noble-updates|kernel\nPackages upgraded:0\nKernel upgraded:0\nReboot required:0\nAvailable updates:0\nKernel updates:1\nPackages classified:1");

    (new UpdateJob($this->server))->handle();

    $reasons = array_column($this->server->refresh()->packageUpdates(), 'skipped_reason', 'name');
    expect($reasons)->toBe(['libfoo' => 'would remove libbar', 'linux-generic' => 'Unable to correct problems']);
    SSH::assertNotExecutedContains('sudo reboot');

    SSH::fake("VITO_PKG|libfoo|1.0|1.2|noble-updates|held_back\nVITO_PKG|linux-generic|6.8.0.49|6.8.0.50|noble-updates|kernel\nAvailable updates:0\nKernel updates:1\nPackages classified:1");
    $this->server->checkForUpdates();

    $reasons = array_column($this->server->refresh()->packageUpdates(), 'skipped_reason', 'name');
    expect($reasons)->toBe(['libfoo' => null, 'linux-generic' => 'Unable to correct problems']);
});

test('a failed update run restores the approvals it consumed', function () {
    Notification::fake();
    vitoPestFeatureSecurityTestSeedPackages($this->server, ['libfoo'], kernelApproved: true);
    SSH::fake();
    SSH::execWillFail('apt-get clean');

    app(Update::class)->update($this->server);

    $this->server->refresh();
    expect($this->server->feature_data['package_updates']['approved'])->toBe(['libfoo'])
        ->and($this->server->kernelUpdatesApproved())->toBeTrue();
    Notification::assertSentTo($this->notificationChannel, ServerUpdateFailed::class);
});

test('restore skips approvals whose candidate changed or that were ignored, and keeps approvals made since', function () {
    vitoPestFeatureSecurityTestSeedPackages($this->server, ['libbar'], [
        ['name' => 'libfoo', 'current' => '1.0', 'candidate' => '1.2', 'security' => false, 'kind' => 'held_back'],
        ['name' => 'libbar', 'current' => '1.0', 'candidate' => '1.1', 'security' => false, 'kind' => 'held_back'],
        ['name' => 'libbaz', 'current' => '1.0', 'candidate' => '1.1', 'security' => false, 'kind' => 'held_back'],
    ]);
    $this->server->jsonUpdate('feature_data', 'package_updates', [...$this->server->feature_data['package_updates'], 'ignored' => ['libbaz' => '1.1']]);

    app(ManageUpdateApproval::class)->restore($this->server, [
        'held_back' => ['libfoo' => '1.1', 'libbaz' => '1.1', 'libbar' => '1.1'],
        'kernel' => ['linux-generic' => '6.8.0.49'],
        'project_id' => $this->server->project_id,
    ]);

    $this->server->refresh();
    expect($this->server->feature_data['package_updates']['approved'])->toBe(['libbar'])
        ->and($this->server->kernelUpdatesApproved())->toBeFalse();
});

test('approvals are rejected when the shown version is out of date', function (array $input) {
    vitoPestFeatureSecurityTestSeedPackages($this->server);
    $this->actingAs($this->user);

    $this->post(route('security.updates.approvals', $this->server), $input)
        ->assertSessionHasErrors();

    $stored = $this->server->refresh()->feature_data['package_updates'];
    expect($stored['approved'])->toBe([]);
    expect($stored['kernel_approved'])->toBeFalse();
})->with([
    'package approve' => [['package' => 'libfoo', 'candidate' => '1.0', 'approved' => true]],
    'package ignore' => [['package' => 'libfoo', 'candidate' => '1.0', 'ignored' => true]],
    'package missing candidate' => [['package' => 'libfoo', 'approved' => true]],
    'kernel approve' => [['kernel' => true, 'approved' => true, 'candidates' => ['linux-generic' => '6.8.0.49']]],
    'kernel missing candidates' => [['kernel' => true, 'approved' => true]],
]);

test('manual update is refused when the kernel approval changed after confirming', function (bool $confirmed, bool $approved) {
    Queue::fake();
    vitoPestFeatureSecurityTestSeedPackages($this->server, kernelApproved: $approved);
    $this->actingAs($this->user);

    $this->post(route('servers.update', $this->server), ['kernel_approved' => $confirmed])
        ->assertSessionHasErrors('kernel_approved');

    Queue::assertNothingPushed();
})->with([
    'approved after confirm' => [false, true],
    'revoked after confirm' => [true, false],
]);

test('update confirmed without kernel approval leaves a later kernel approval untouched', function () {
    vitoPestFeatureSecurityTestSeedPackages($this->server, ['libfoo'], kernelApproved: true);
    SSH::fake("VITO_PKG|linux-generic|6.8.0.49|6.8.0.50|noble-updates|kernel\nPackages upgraded:1\nKernel upgraded:0\nReboot required:0\nAvailable updates:0\nKernel updates:1\nPackages classified:1");

    (new UpdateJob($this->server, kernelConfirmed: false))->handle();

    SSH::assertNotExecutedContains('vito_current_pins \'linux-generic');
    SSH::assertNotExecutedContains('sudo reboot');
    expect($this->server->refresh()->kernelUpdatesApproved())->toBeTrue();
});

test('approvals made during an update run survive a failed post-update check', function () {
    Queue::fake([CheckForUpdatesJob::class]);
    vitoPestFeatureSecurityTestSeedPackages($this->server, packages: [
        ['name' => 'libfoo', 'current' => '1.0', 'candidate' => '1.1', 'security' => false, 'kind' => 'held_back'],
        ['name' => 'libbar', 'current' => '1.0', 'candidate' => '1.1', 'security' => false, 'kind' => 'held_back'],
    ]);
    SSH::fake('Packages upgraded:0');
    SSH::execWillFail('apt list --upgradable');
    $this->server->jsonUpdate('feature_data', 'package_updates', [...$this->server->feature_data['package_updates'], 'approved' => ['libbar']]);

    $this->server->forgetInstalledUpdates([]);

    expect($this->server->refresh()->feature_data['package_updates']['approved'])->toBe(['libbar']);
});

test('approve and revoke kernel updates', function () {
    vitoPestFeatureSecurityTestSeedPackages($this->server);
    $this->actingAs($this->user);

    $this->post(route('security.updates.approvals', $this->server), ['kernel' => true, 'approved' => true, 'candidates' => ['linux-generic' => '6.8.0.50']])
        ->assertSessionDoesntHaveErrors();
    expect($this->server->refresh()->kernelUpdatesApproved())->toBeTrue();

    $this->post(route('security.updates.approvals', $this->server), ['kernel' => true, 'approved' => false])
        ->assertSessionDoesntHaveErrors();
    expect($this->server->refresh()->kernelUpdatesApproved())->toBeFalse();
});

test('cannot approve kernel updates when none are pending', function () {
    vitoPestFeatureSecurityTestSeedPackages($this->server, packages: [
        ['name' => 'curl', 'current' => '8.5.0-1', 'candidate' => '8.5.0-2', 'security' => true, 'kind' => 'regular'],
    ]);
    $this->actingAs($this->user);

    $this->post(route('security.updates.approvals', $this->server), ['kernel' => true, 'approved' => true, 'candidates' => ['linux-generic' => '6.8.0.50']])
        ->assertSessionHasErrors('kernel');

    expect($this->server->refresh()->kernelUpdatesApproved())->toBeFalse();
});

test('update installs approved kernel packages and restarts the server', function () {
    vitoPestFeatureSecurityTestSeedPackages($this->server, ['libfoo'], kernelApproved: true);
    SSH::fake("Packages upgraded:3\nKernel upgraded:2\nReboot required:1\nAvailable updates:0\nKernel updates:0");

    app(Update::class)->update($this->server);

    SSH::assertExecutedContains("HELD_BACK=$(vito_current_pins 'libfoo=1.1')");
    SSH::assertExecutedContains("KERNEL=$(vito_current_pins 'linux-generic=6.8.0.50')");
    SSH::assertExecutedContains('sudo reboot');
    $this->server->refresh();
    expect($this->server->status)->toBe(ServerStatus::DISCONNECTED);
    expect($this->server->kernelUpdatesApproved())->toBeFalse();
});

test('update does not restart when the approved kernel step installed nothing', function () {
    vitoPestFeatureSecurityTestSeedPackages($this->server, kernelApproved: true);
    SSH::fake("Packages upgraded:0\nKernel upgraded:0\nReboot required:0\nAvailable updates:0\nKernel updates:0");

    app(Update::class)->update($this->server);

    SSH::assertExecutedContains("KERNEL=$(vito_current_pins 'linux-generic=6.8.0.50')");
    SSH::assertNotExecutedContains('sudo reboot');
    expect($this->server->refresh()->status)->not->toBe(ServerStatus::DISCONNECTED);
});

test('debian servers detect a pending reboot from the running kernel', function (OperatingSystem $os, bool $kernelCheck) {
    $this->server->update(['os' => $os]);
    SSH::fake("Packages upgraded:0\nKernel upgraded:0\nReboot required:1\nreboot_required:1");

    expect($this->server->os()->upgrade()['reboot_required'])->toBeTrue();
    expect($this->server->os()->resourceInfo()['reboot_required'])->toBeTrue();

    $kernelCheck
        ? SSH::assertExecutedContains('dpkg-query -W')
        : SSH::assertNotExecutedContains('dpkg-query -W');
    SSH::assertExecutedContains('[ -f /var/run/reboot-required ]');
})->with([
    'debian 12' => [OperatingSystem::DEBIAN12, true],
    'debian 13' => [OperatingSystem::DEBIAN13, true],
    'ubuntu 24' => [OperatingSystem::UBUNTU24, false],
]);

test('upgrade rejects unsafe package versions', function () {
    SSH::fake();

    expect(fn () => $this->server->os()->upgrade(['libfoo' => '1.1; reboot']))
        ->toThrow(SSHCommandError::class);
});

test('foreign architecture packages keep their qualifier', function () {
    SSH::fake("VITO_PKG|libfoo:i386|1.0|1.1|noble-updates|held_back\nAvailable updates:1\nKernel updates:0\nPackages classified:1");

    expect($this->server->os()->availableUpdates()['packages'][0]['name'])->toBe('libfoo:i386');
});

test('update still restarts for approved kernels when the post-update check fails', function () {
    Queue::fake([CheckForUpdatesJob::class]);
    vitoPestFeatureSecurityTestSeedPackages($this->server, kernelApproved: true);
    SSH::fake("Packages upgraded:2\nKernel upgraded:1\nReboot required:1");
    SSH::execWillFail('apt list --upgradable');

    app(Update::class)->update($this->server);

    SSH::assertExecutedContains('sudo reboot');
    expect($this->server->refresh()->status)->toBe(ServerStatus::DISCONNECTED);
    $this->assertDatabaseHas('server_logs', ['server_id' => $this->server->id, 'type' => 'check-for-updates-failed']);
    Queue::assertPushed(CheckForUpdatesJob::class);
    $this->server->refresh();
    expect(array_column($this->server->packageUpdates(), 'name'))->toBe(['libfoo']);
    expect($this->server->kernel_updates)->toBe(0);
    expect($this->server->updateCounts())->toBe(['installable' => 0, 'awaiting_approval' => 1, 'kernel' => 0]);
});

test('update without kernel approval does not restart the server', function () {
    vitoPestFeatureSecurityTestSeedPackages($this->server, ['libfoo']);
    SSH::fake("Packages upgraded:3\nReboot required:1\nAvailable updates:0\nKernel updates:1");

    app(Update::class)->update($this->server);

    SSH::assertNotExecutedContains("'linux-generic'");
    SSH::assertNotExecutedContains('sudo reboot');
    expect($this->server->refresh()->status)->not->toBe(ServerStatus::DISCONNECTED);
});

test('check prunes kernel approval when no kernel updates are pending', function () {
    Notification::fake();
    vitoPestFeatureSecurityTestSeedPackages($this->server, kernelApproved: true);
    SSH::fake("VITO_PKG|curl|8.5.0-1|8.5.0-2|noble-updates,noble-security|regular\nAvailable updates:1\nKernel updates:0");

    $this->server->checkForUpdates();

    expect($this->server->refresh()->kernelUpdatesApproved())->toBeFalse();
});

test('check keeps kernel approval while kernel updates are pending', function () {
    Notification::fake();
    vitoPestFeatureSecurityTestSeedPackages($this->server, kernelApproved: true);
    SSH::fake(VITO_UPDATES_OUTPUT);

    $this->server->checkForUpdates();

    expect($this->server->refresh()->kernelUpdatesApproved())->toBeTrue();
});

test('warnings count installable updates, held-back awaiting approval and kernel approval', function () {
    vitoPestFeatureSecurityTestSeedPackages($this->server, ['libfoo'], [
        ['name' => 'curl', 'current' => '8.5.0-1', 'candidate' => '8.5.0-2', 'security' => true, 'kind' => 'regular'],
        ['name' => 'libfoo', 'current' => '1.0', 'candidate' => '1.1', 'security' => false, 'kind' => 'held_back'],
        ['name' => 'libbar', 'current' => '2.0', 'candidate' => '2.1', 'security' => false, 'kind' => 'held_back'],
        ['name' => 'libbaz', 'current' => '3.0', 'candidate' => '3.1', 'security' => false, 'kind' => 'held_back'],
        ['name' => 'linux-generic', 'current' => '6.8.0.49', 'candidate' => '6.8.0.50', 'security' => false, 'kind' => 'kernel'],
    ], kernelApproved: true);
    $this->server->update(['updates' => 4, 'kernel_updates' => 1]);

    expect($this->server->refresh()->getWarnings())->toBe([
        ['key' => 'updates_available', 'count' => 2],
        ['key' => 'held_back_awaiting_approval', 'count' => 2],
        ['key' => 'kernel_update_available', 'count' => 1, 'approved' => true],
    ]);
});

test('updates warning falls back to the stored count without package data', function () {
    $this->server->update(['updates' => 5, 'kernel_updates' => 1]);

    expect($this->server->refresh()->getWarnings())->toBe([
        ['key' => 'updates_available', 'count' => 5],
        ['key' => 'kernel_update_available', 'count' => 1, 'approved' => false],
    ]);
});

test('server resource exposes kernel approval', function () {
    vitoPestFeatureSecurityTestSeedPackages($this->server, kernelApproved: true);

    $resource = (new ServerResource($this->server->refresh()))->toArray(new Request);

    expect($resource['kernel_updates_approved'])->toBeTrue();
});

test('server resource counts only installable updates', function () {
    vitoPestFeatureSecurityTestSeedPackages($this->server);
    $this->server->update(['updates' => 2]);

    expect((new ServerResource($this->server->refresh()))->toArray(new Request)['updates'])->toBe(1);

    vitoPestFeatureSecurityTestSeedPackages($this->server, ['libfoo']);

    expect((new ServerResource($this->server->refresh()))->toArray(new Request)['updates'])->toBe(2);
});

test('update without approvals does not install extras', function () {
    vitoPestFeatureSecurityTestSeedPackages($this->server);
    SSH::fake("Packages upgraded:2\nReboot required:0\nAvailable updates:0\nKernel updates:0");

    app(Update::class)->update($this->server);

    SSH::assertNotExecutedContains('--only-upgrade');
});

test('see updates page', function () {
    vitoPestFeatureSecurityTestSeedPackages($this->server, ['libfoo']);
    $this->actingAs($this->user);

    $this->get(route('security.updates', $this->server))
        ->assertSuccessful()
        ->assertInertia(fn (AssertableInertia $page) => $page->component('security/updates')
            ->has('packages', 3)
            ->where('packages.1.name', 'libfoo')
            ->where('packages.1.approved', true)
            ->where('packages.1.skipped_reason', null)
            ->where('packages.0.approved', false)
            ->where('can.update', true));
});

test('updates page hides write controls from members without update permission', function () {
    vitoPestFeatureSecurityTestSeedPackages($this->server);
    $member = vitoPestFeatureSecurityTestProjectMember($this->server, UserRole::USER);
    $member->update(['current_project_id' => $this->server->project_id]);
    $this->actingAs($member);

    $this->get(route('security.updates', $this->server))
        ->assertSuccessful()
        ->assertInertia(fn (AssertableInertia $page) => $page->component('security/updates')
            ->where('can.update', false));
});

test('updates page shows automatic updates off', function () {
    $this->server->update(['auto_update' => false]);
    $this->actingAs($this->user);

    $this->get(route('security.updates', $this->server))
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('autoUpdate.enabled', false)
            ->where('autoUpdate.next_run_at', null));
});

test('updates page shows the next automatic update run', function () {
    $this->travelTo(now()->setTimezone(config('app.timezone'))->setDate(2026, 12, 15)->setTime(10, 0));
    $this->server->update(['auto_update' => true, 'auto_update_schedule' => '30 3 * * *']);
    $this->actingAs($this->user);

    $this->get(route('security.updates', $this->server))
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('autoUpdate.enabled', true)
            ->where('autoUpdate.schedule', '30 3 * * *')
            ->where('autoUpdate.timezone', config('app.timezone'))
            ->where('autoUpdate.next_run_at', now()->setDate(2026, 12, 16)->setTime(3, 30)->toIso8601String()));
});

function vitoPestFeatureSecurityTestJobServerId(UpdateJob $job): int
{
    $reflection = new ReflectionClass($job);
    $property = $reflection->getProperty('server');

    /** @var Server $server */
    $server = $property->getValue($job);

    return $server->id;
}

test('restore does nothing after the server moved to another project', function () {
    vitoPestFeatureSecurityTestSeedPackages($this->server, ['libfoo'], kernelApproved: true);
    $consumed = app(ManageUpdateApproval::class)->consume($this->server);
    $this->server->update(['project_id' => Project::factory()->create()->id]);

    app(ManageUpdateApproval::class)->restore($this->server, $consumed);

    $this->server->refresh();
    expect($this->server->feature_data['package_updates']['approved'])->toBe([])
        ->and($this->server->kernelUpdatesApproved())->toBeFalse();
});

test('an update run does not restart a server that moved to another project mid-run', function () {
    Notification::fake();
    vitoPestFeatureSecurityTestSeedPackages($this->server, kernelApproved: true);
    $newProject = Project::factory()->create();
    $moved = false;
    Event::listen('eloquent.saved: '.Server::class, function (Server $server) use ($newProject, &$moved): void {
        if (! $moved) {
            $moved = true;
            Server::query()->whereKey($server->id)->update(['project_id' => $newProject->id]);
        }
    });
    SSH::fake("VITO_PKG|linux-generic|6.8.0.49|6.8.0.50|noble-updates|kernel\nPackages upgraded:1\nKernel upgraded:1\nReboot required:1\nAvailable updates:0\nKernel updates:0\nPackages classified:1");

    (new UpdateJob($this->server))->handle();

    $this->assertDatabaseHas('servers', ['id' => $this->server->id, 'project_id' => $newProject->id]);
    SSH::assertNotExecutedContains('sudo reboot');
});

test('a queued update run does nothing once the server moved to another project', function () {
    Notification::fake();
    vitoPestFeatureSecurityTestSeedPackages($this->server, ['libfoo'], kernelApproved: true);
    $job = new UpdateJob($this->server);
    $this->server->update(['project_id' => Project::factory()->create()->id]);
    SSH::fake('Packages upgraded:0');

    $job->handle();

    SSH::assertNotExecutedContains('apt-get');
    $stored = $this->server->refresh()->feature_data['package_updates'];
    expect($stored['approved'])->toBe(['libfoo'])
        ->and($this->server->kernelUpdatesApproved())->toBeTrue();
});

test('an update job waits while a transfer holds the run lock', function () {
    vitoPestFeatureSecurityTestSeedPackages($this->server, ['libfoo']);
    $runLock = $this->server->updateRunLock();
    $runLock->get();
    SSH::fake('Packages upgraded:0');

    try {
        (new UpdateJob($this->server))->handle();
    } finally {
        $runLock->release();
    }

    SSH::assertNotExecutedContains('apt-get');
    expect($this->server->refresh()->feature_data['package_updates']['approved'])->toBe(['libfoo']);
});

test('an approval change is rejected when the server moved to another project while waiting', function () {
    vitoPestFeatureSecurityTestSeedPackages($this->server, ['libfoo']);
    $stale = Server::query()->findOrFail($this->server->id);
    Server::query()->whereKey($this->server->id)->update(['project_id' => Project::factory()->create()->id]);

    expect(fn () => app(ManageUpdateApproval::class)->update($stale, ['package' => 'libfoo', 'candidate' => '1.1', 'approved' => true]))
        ->toThrow(ValidationException::class, 'This server was moved to another project.');
});

const VITO_APT_REPOSITORIES_OUTPUT = "VITO_APT_FILE|/etc/apt/sources.list|aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa\n"
    ."|deb http://archive.ubuntu.com/ubuntu noble main\n"
    ."|deb http://archive.ubuntu.com/ubuntu noble-updates main\n\n"
    ."VITO_APT_FILE|/etc/apt/sources.list.d/php.list|bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb\n"
    ."|deb [signed-by=/usr/share/keyrings/sury-php-archive-keyring.gpg] https://packages.sury.org/php/ noble main\n"
    ."|# deb-src https://packages.sury.org/php/ noble main\n\n"
    ."VITO_APT_FILE|/etc/apt/sources.list.d/vito-acme.sources|cccccccccccccccccccccccccccccccccccccccccccccccccccccccccccccccc\n"
    ."|Types: deb\n|URIs: https://apt.acme.test/\n|Suites: stable\n|Components: main\n|Signed-By: /etc/apt/keyrings/vito-acme.gpg\n\n"
    ."VITO_APT_UPDATE\n"
    ."|Hit:1 http://archive.ubuntu.com/ubuntu noble InRelease\n"
    ."|Err:2 https://apt.acme.test stable InRelease\n"
    ."|  Could not resolve 'apt.acme.test'\n"
    ."|W: Failed to fetch https://apt.acme.test/dists/stable/InRelease  Could not resolve 'apt.acme.test'\n"
    ."|E: Something unrelated\n\n";

const VITO_APT_SOURCES_LIST_HASH = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

function vitoPestFeatureSecurityTestSeedRepositories(Server $server, string $output = VITO_APT_REPOSITORIES_OUTPUT): void
{
    $result = AptRepositories::parse($output);

    $server->jsonUpdate('feature_data', 'apt_repositories', [
        'status' => SecurityControlStatus::READY->value,
        'started_at' => null,
        'error' => null,
        'checked_at' => now()->toIso8601String(),
        'health_checked' => true,
        'files' => $result['files'],
        'general_errors' => $result['general_errors'],
        'repositories' => $result['repositories'],
        'keys' => $result['keys'],
        'codename' => $result['codename'],
    ]);
}

/**
 * @return array<string, mixed>
 */
function vitoPestFeatureSecurityTestRepositoryIdentity(string $file, int $line, string $uri, string $hash): array
{
    return ['file' => $file, 'line' => $line, 'uri' => $uri, 'hash' => $hash];
}

test('see repositories page', function () {
    vitoPestFeatureSecurityTestSeedRepositories($this->server);
    $this->actingAs($this->user);

    $this->get(route('security.repositories', $this->server))
        ->assertSuccessful()
        ->assertInertia(fn (AssertableInertia $page) => $page->component('security/repositories')
            ->has('repositories', 5)
            ->where('status', 'active')
            ->where('updating', false)
            ->where('ppa_supported', true)
            ->where('can.manage', true)
            ->where('files', fn ($files): bool => collect($files)->get('/etc/apt/sources.list') === VITO_APT_SOURCES_LIST_HASH));
});

test('read-only members see the repositories page without write access', function () {
    vitoPestFeatureSecurityTestSeedRepositories($this->server);
    $this->actingAs(vitoPestFeatureSecurityTestProjectMember($this->server, UserRole::USER));

    $this->get(route('security.repositories', $this->server))
        ->assertSuccessful()
        ->assertInertia(fn (AssertableInertia $page) => $page->where('can.manage', false));
});

test('the update check stores repositories and their health in one call', function () {
    Notification::fake();
    SSH::fake(VITO_UPDATES_OUTPUT."\n".VITO_APT_REPOSITORIES_OUTPUT);
    $this->actingAs($this->user);

    $this->post(route('servers.check-for-updates', $this->server))->assertSessionDoesntHaveErrors();

    SSH::assertExecutedContains('VITO_APT_FILE|');
    $this->server->refresh();
    $stored = $this->server->feature_data['apt_repositories'];
    expect($this->server->feature_data['package_updates']['packages'])->toHaveCount(3)
        ->and($this->server->feature_data['package_updates'])->not->toHaveKey('apt_errors')
        ->and($stored['status'])->toBe(SecurityControlStatus::READY->value)
        ->and($stored['error'])->toBeNull()
        ->and($stored['health_checked'])->toBeTrue()
        ->and($stored['checked_at'])->not->toBeNull()
        ->and($stored['files'])->toHaveKey('/etc/apt/sources.list', VITO_APT_SOURCES_LIST_HASH)
        ->and($stored['repositories'])->toHaveCount(5)
        ->and($stored['repositories'][4]['errors'])->toBe(["Could not resolve 'apt.acme.test'"])
        ->and($stored['general_errors'])->toBe(['E: Something unrelated']);
});

test('the update check stores installed package counts per repository', function () {
    Notification::fake();
    SSH::fake(VITO_UPDATES_OUTPUT."\n".VITO_APT_REPOSITORIES_OUTPUT.implode("\n", [
        'VITO_APT_PKGS_BEGIN',
        'VITO_APT_LIST|http://archive.ubuntu.com/ubuntu/ noble main',
        'VITO_APT_LIST|http://archive.ubuntu.com/ubuntu/ noble-updates main',
        'VITO_APT_LIST|https://packages.sury.org/php/ noble main',
        'VITO_APT_PKGS|12|http://archive.ubuntu.com/ubuntu/ noble main',
        'VITO_APT_PKGS|5|http://archive.ubuntu.com/ubuntu/ noble main|http://archive.ubuntu.com/ubuntu/ noble-updates main',
        'VITO_APT_PKGS|7|https://packages.sury.org/php/ noble main',
        'VITO_APT_PKGS_DONE',
    ])."\n");
    $this->actingAs($this->user);

    $this->post(route('servers.check-for-updates', $this->server))->assertSessionDoesntHaveErrors();

    SSH::assertExecutedContains('apt-get indextargets');
    expect($this->server->refresh()->feature_data['apt_repositories']['package_counts']['lists'])->toHaveCount(3);

    $this->get(route('security.repositories', $this->server))
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('repositories.0.installed_packages', 17)
            ->where('repositories.1.installed_packages', 5)
            ->where('repositories.2.installed_packages', 7)
            ->where('repositories.3.installed_packages', null)
            ->where('repositories.4.uris.0', 'https://apt.acme.test/')
            ->where('repositories.4.installed_packages', null));
});

test('a repository change keeps the last package counts', function () {
    Queue::fake([CheckForUpdatesJob::class]);
    SSH::fake(VITO_APT_REPOSITORIES_OUTPUT);
    vitoPestFeatureSecurityTestSeedRepositories($this->server);
    $counts = ['lists' => ['http://archive.ubuntu.com/ubuntu noble main'], 'counts' => [['count' => 3, 'keys' => ['http://archive.ubuntu.com/ubuntu noble main']]]];
    $this->server->jsonUpdate('feature_data', 'apt_repositories', [...$this->server->feature_data['apt_repositories'], 'package_counts' => $counts]);
    $this->actingAs($this->user);

    $this->post(route('security.repositories.toggle', $this->server), [
        ...vitoPestFeatureSecurityTestRepositoryIdentity('/etc/apt/sources.list', 2, 'http://archive.ubuntu.com/ubuntu', VITO_APT_SOURCES_LIST_HASH),
        'enabled' => false,
    ])->assertSessionDoesntHaveErrors();

    expect($this->server->refresh()->feature_data['apt_repositories']['package_counts'])->toBe($counts);
});

test('the update check keeps a running repository operation state', function () {
    Notification::fake();
    $startedAt = now()->toIso8601String();
    $this->server->jsonUpdate('feature_data', 'apt_repositories', ['status' => SecurityControlStatus::UPDATING->value, 'started_at' => $startedAt, 'error' => null]);
    SSH::fake(VITO_UPDATES_OUTPUT."\n".VITO_APT_REPOSITORIES_OUTPUT);

    $this->server->checkForUpdates();

    $stored = $this->server->refresh()->feature_data['apt_repositories'];
    expect($stored['status'])->toBe(SecurityControlStatus::UPDATING->value)
        ->and($stored['started_at'])->toBe($startedAt)
        ->and($stored['repositories'])->toHaveCount(5);
});

test('the update check right after a repository operation keeps its message once', function () {
    Notification::fake();
    $this->server->jsonUpdate('feature_data', 'apt_repositories', ['status' => SecurityControlStatus::READY->value, 'error' => AptRepositories::STALE_MESSAGE, 'keep_error' => true]);
    SSH::fake(VITO_UPDATES_OUTPUT."\n".VITO_APT_REPOSITORIES_OUTPUT);

    $this->server->checkForUpdates();
    expect($this->server->refresh()->feature_data['apt_repositories']['error'])->toBe(AptRepositories::STALE_MESSAGE);

    $this->server->checkForUpdates();
    expect($this->server->refresh()->feature_data['apt_repositories']['error'])->toBeNull();
});

test('the update check clears a failed operation message and its own notices', function (string $status, string $error) {
    Notification::fake();
    $this->server->jsonUpdate('feature_data', 'apt_repositories', ['status' => $status, 'error' => $error, 'keep_error' => false]);
    SSH::fake(VITO_UPDATES_OUTPUT."\n".VITO_APT_REPOSITORIES_OUTPUT);

    $this->server->checkForUpdates();

    $stored = $this->server->refresh()->feature_data['apt_repositories'];
    expect($stored['error'])->toBeNull()
        ->and($stored['status'])->toBe(SecurityControlStatus::READY->value);
})->with([
    'failed operation' => [SecurityControlStatus::FAILED->value, 'add-apt-repository could not add the PPA.'],
    'busy notice' => [SecurityControlStatus::READY->value, AptRepositories::BUSY_MESSAGE],
    'unreadable notice' => [SecurityControlStatus::READY->value, AptRepositories::UNREADABLE_MESSAGE],
]);

test('the update check reports unreadable sources instead of healthy repositories', function () {
    Notification::fake();
    SSH::fake(VITO_UPDATES_OUTPUT."\n".str_replace('|E: Something unrelated', "|E: Malformed entry 1 in list file /etc/apt/sources.list.d/broken.list (Component)\n|E: The list of sources could not be read.", VITO_APT_REPOSITORIES_OUTPUT));

    $this->server->checkForUpdates();

    $stored = $this->server->refresh()->feature_data['apt_repositories'];
    expect($stored['health_checked'])->toBeFalse()
        ->and($stored['error'])->toBe(AptRepositories::UNREADABLE_MESSAGE)
        ->and($stored['general_errors'])->toContain('E: The list of sources could not be read.');
});

test('a repository change reports health as unknown when apt is busy', function () {
    Queue::fake([CheckForUpdatesJob::class]);
    SSH::fake('VITO_APT_FILE|/etc/apt/sources.list|'.VITO_APT_SOURCES_LIST_HASH."\n|deb http://archive.ubuntu.com/ubuntu noble main\n|deb http://archive.ubuntu.com/ubuntu noble-updates main\n\nVITO_APT_UPDATE\n|E: Could not get lock /var/lib/apt/lists/lock. It is held by process 1234 (apt-get)\n\n");
    vitoPestFeatureSecurityTestSeedRepositories($this->server);
    $this->actingAs($this->user);

    $this->post(route('security.repositories.toggle', $this->server), [
        ...vitoPestFeatureSecurityTestRepositoryIdentity('/etc/apt/sources.list', 1, 'http://archive.ubuntu.com/ubuntu', VITO_APT_SOURCES_LIST_HASH),
        'enabled' => false,
    ])->assertSessionDoesntHaveErrors();

    $stored = $this->server->refresh()->feature_data['apt_repositories'];
    expect($stored['health_checked'])->toBeFalse()
        ->and($stored['error'])->toBe(AptRepositories::BUSY_MESSAGE);
});

test('a failed repository operation is recorded', function () {
    Queue::fake([CheckForUpdatesJob::class]);
    SSH::fake()->execWillFail();
    vitoPestFeatureSecurityTestSeedRepositories($this->server);
    $this->actingAs($this->user);

    $this->post(route('security.repositories.toggle', $this->server), [
        ...vitoPestFeatureSecurityTestRepositoryIdentity('/etc/apt/sources.list', 1, 'http://archive.ubuntu.com/ubuntu', VITO_APT_SOURCES_LIST_HASH),
        'enabled' => false,
    ])->assertSessionDoesntHaveErrors();

    $stored = $this->server->refresh()->feature_data['apt_repositories'];
    expect($stored['status'])->toBe(SecurityControlStatus::FAILED->value)
        ->and($stored['error'])->toBe('Repository operation failed. See the server logs for details.')
        ->and($stored['repositories'])->toHaveCount(5);
    $this->assertDatabaseHas('server_logs', ['server_id' => $this->server->id, 'type' => 'apt-repositories-toggle-failed']);
    Queue::assertNotPushed(CheckForUpdatesJob::class);
});

test('a failed repository operation stores the script message', function () {
    Queue::fake([CheckForUpdatesJob::class]);
    $log = ServerLog::log($this->server, 'apt-repository-add', "Downloading\nVITO_APT_MSG|could not download signing key\n");

    (new ManageAptRepositoriesJob($this->server, 'add'))->failed(new SSHCommandError('SSH command failed with an error', log: $log));

    expect($this->server->refresh()->feature_data['apt_repositories']['error'])->toBe('could not download signing key');
    Queue::assertNotPushed(CheckForUpdatesJob::class);
});

test('a repository operation is refused while another one is running', function () {
    Queue::fake();
    vitoPestFeatureSecurityTestSeedRepositories($this->server);
    $this->actingAs($this->user);
    $remove = vitoPestFeatureSecurityTestRepositoryIdentity('/etc/apt/sources.list', 1, 'http://archive.ubuntu.com/ubuntu', VITO_APT_SOURCES_LIST_HASH);
    $this->server->jsonUpdate('feature_data', 'apt_repositories', [...$this->server->feature_data['apt_repositories'], 'status' => SecurityControlStatus::UPDATING->value, 'started_at' => now()->toIso8601String()]);

    $this->post(route('security.repositories.remove', $this->server), $remove)->assertSessionHasErrors('repository');
    Queue::assertNothingPushed();

    $this->server->jsonUpdate('feature_data', 'apt_repositories', [...$this->server->feature_data['apt_repositories'], 'started_at' => now()->subMinutes(71)->toIso8601String()]);

    $this->post(route('security.repositories.remove', $this->server), $remove)->assertSessionDoesntHaveErrors();
    Queue::assertPushed(ManageAptRepositoriesJob::class);
    expect($this->server->refresh()->feature_data['apt_repositories']['status'])->toBe(SecurityControlStatus::UPDATING->value);
});

test('a repository operation is refused while an update run is in progress', function () {
    Queue::fake();
    vitoPestFeatureSecurityTestSeedRepositories($this->server);
    $this->server->update(['status' => ServerStatus::UPDATING]);
    $this->actingAs($this->user);

    $this->post(route('security.repositories.remove', $this->server), vitoPestFeatureSecurityTestRepositoryIdentity('/etc/apt/sources.list', 1, 'http://archive.ubuntu.com/ubuntu', VITO_APT_SOURCES_LIST_HASH))
        ->assertSessionHasErrors(['repository' => 'Updates are being applied. Try again once the update run finishes.']);
    Queue::assertNothingPushed();
});

test('a failed queue dispatch releases the repository operation reservation', function () {
    vitoPestFeatureSecurityTestSeedRepositories($this->server);
    $this->mock(Dispatcher::class)->shouldReceive('dispatch')->andThrow(new RuntimeException('queue down'));

    expect(fn () => app(ManageAptRepositories::class)->remove($this->server, vitoPestFeatureSecurityTestRepositoryIdentity('/etc/apt/sources.list', 1, 'http://archive.ubuntu.com/ubuntu', VITO_APT_SOURCES_LIST_HASH)))
        ->toThrow(RuntimeException::class, 'queue down');

    expect($this->server->refresh()->feature_data['apt_repositories']['status'])->toBe('ready');
});

test('repository changes are refused on files too large to read in full', function () {
    Queue::fake();
    vitoPestFeatureSecurityTestSeedRepositories($this->server);
    $this->server->jsonUpdate('feature_data', 'apt_repositories', [...$this->server->feature_data['apt_repositories'], 'truncated' => ['/etc/apt/sources.list']]);
    $this->actingAs($this->user);

    $this->post(route('security.repositories.remove', $this->server), vitoPestFeatureSecurityTestRepositoryIdentity('/etc/apt/sources.list', 1, 'http://archive.ubuntu.com/ubuntu', VITO_APT_SOURCES_LIST_HASH))
        ->assertSessionHasErrors(['repository' => '/etc/apt/sources.list is too large for Vito to read in full, so Vito does not change it. Edit it on the server instead.']);
    Queue::assertNothingPushed();
});

test('a repository operation bumps the revision so an in-flight check does not overwrite its listing', function () {
    Notification::fake();
    vitoPestFeatureSecurityTestSeedRepositories($this->server);
    SSH::fake(VITO_UPDATES_OUTPUT."\n".str_replace('noble-updates main', 'noble-backports main', VITO_APT_REPOSITORIES_OUTPUT));
    $server = new class extends Server
    {
        protected $table = 'servers';

        public function os(): OS
        {
            Server::query()->whereKey($this->id)->update(['feature_data->apt_repositories->revision' => 1]);

            return parent::os();
        }
    };
    $server->setRawAttributes($this->server->getAttributes(), true);
    $server->exists = true;
    $before = $this->server->refresh()->feature_data['apt_repositories']['repositories'];

    $server->checkForUpdates();

    $stored = $this->server->refresh()->feature_data['apt_repositories'];
    expect($stored['repositories'])->toBe($before)
        ->and($stored['revision'])->toBe(1)
        ->and($this->server->feature_data['package_updates']['packages'])->toHaveCount(3);
});

test('repository scripts never follow symlinks into live apt files', function () {
    $identity = ['file' => "'/etc/apt/sources.list.d/a.list'", 'hash' => "'h'", 'keyring' => "'/etc/apt/keyrings/vito-a.gpg'", 'format' => 'list', 'line' => 1, 'endLine' => 1, 'deleteWhenEmpty' => true];

    expect(view('ssh.os.apt-repository-remove', $identity)->render())
        ->toContain("sudo grep -qsF '/etc/apt/keyrings/vito-a.gpg' /etc/apt/sources.list /etc/apt/sources.list.d/*.list /etc/apt/sources.list.d/*.sources");
});

test('repository changes require manage permission', function () {
    Queue::fake();
    vitoPestFeatureSecurityTestSeedRepositories($this->server);
    $this->actingAs(vitoPestFeatureSecurityTestProjectMember($this->server, UserRole::USER));

    $this->post(route('security.repositories.remove', $this->server), vitoPestFeatureSecurityTestRepositoryIdentity('/etc/apt/sources.list', 1, 'http://archive.ubuntu.com/ubuntu', VITO_APT_SOURCES_LIST_HASH))->assertForbidden();
    Queue::assertNothingPushed();
});

test('disable a repository', function () {
    Queue::fake([CheckForUpdatesJob::class]);
    SSH::fake(VITO_APT_REPOSITORIES_OUTPUT);
    vitoPestFeatureSecurityTestSeedRepositories($this->server);
    $this->actingAs($this->user);

    $this->post(route('security.repositories.toggle', $this->server), [
        ...vitoPestFeatureSecurityTestRepositoryIdentity('/etc/apt/sources.list', 2, 'http://archive.ubuntu.com/ubuntu', VITO_APT_SOURCES_LIST_HASH),
        'enabled' => false,
    ])->assertSessionDoesntHaveErrors();

    SSH::assertExecutedContains("sha256sum '/etc/apt/sources.list'");
    SSH::assertExecutedContains("sudo sed -i '2s/^/# /' '/etc/apt/sources.list'");
    SSH::assertExecutedContains('VITO_STALE');
    expect($this->server->refresh()->feature_data['apt_repositories']['status'])->toBe(SecurityControlStatus::READY->value);
    Queue::assertPushed(CheckForUpdatesJob::class);
});

test('enable a disabled entry and disable a deb822 stanza', function () {
    Queue::fake([CheckForUpdatesJob::class]);
    SSH::fake(VITO_APT_REPOSITORIES_OUTPUT);
    vitoPestFeatureSecurityTestSeedRepositories($this->server);
    $this->actingAs($this->user);

    $this->post(route('security.repositories.toggle', $this->server), [
        ...vitoPestFeatureSecurityTestRepositoryIdentity('/etc/apt/sources.list.d/php.list', 2, 'https://packages.sury.org/php/', str_repeat('b', 64)),
        'enabled' => true,
    ])->assertSessionDoesntHaveErrors();
    SSH::assertExecutedContains("sudo sed -i -E '2s/^[[:space:]]*#[[:space:]]*//' '/etc/apt/sources.list.d/php.list'");

    $this->post(route('security.repositories.toggle', $this->server), [
        ...vitoPestFeatureSecurityTestRepositoryIdentity('/etc/apt/sources.list.d/vito-acme.sources', 1, 'https://apt.acme.test/', str_repeat('c', 64)),
        'enabled' => false,
    ])->assertSessionDoesntHaveErrors();
    SSH::assertExecutedContains("sudo sed -i '5a Enabled: no' '/etc/apt/sources.list.d/vito-acme.sources'");
});

test('repository changes are rejected when the listing is out of date', function (array $input) {
    Queue::fake();
    vitoPestFeatureSecurityTestSeedRepositories($this->server);
    $this->actingAs($this->user);

    $this->post(route('security.repositories.toggle', $this->server), [...$input, 'enabled' => false])->assertSessionHasErrors();
    $this->post(route('security.repositories.remove', $this->server), $input)->assertSessionHasErrors();
    Queue::assertNothingPushed();
})->with([
    'wrong line' => [vitoPestFeatureSecurityTestRepositoryIdentity('/etc/apt/sources.list', 3, 'http://archive.ubuntu.com/ubuntu', VITO_APT_SOURCES_LIST_HASH)],
    'wrong uri' => [vitoPestFeatureSecurityTestRepositoryIdentity('/etc/apt/sources.list', 1, 'http://other.test/ubuntu', VITO_APT_SOURCES_LIST_HASH)],
    'wrong hash' => [vitoPestFeatureSecurityTestRepositoryIdentity('/etc/apt/sources.list', 1, 'http://archive.ubuntu.com/ubuntu', str_repeat('d', 64))],
    'unsafe file' => [vitoPestFeatureSecurityTestRepositoryIdentity('/etc/apt/sources.list;reboot', 1, 'http://archive.ubuntu.com/ubuntu', VITO_APT_SOURCES_LIST_HASH)],
    'non-string file' => [['file' => ['x'], 'line' => 1, 'uri' => 'http://archive.ubuntu.com/ubuntu', 'hash' => VITO_APT_SOURCES_LIST_HASH]],
]);

test('a repository file changed on the server refreshes the list', function () {
    Queue::fake([CheckForUpdatesJob::class]);
    SSH::fake("VITO_STALE\n".VITO_APT_REPOSITORIES_OUTPUT);
    vitoPestFeatureSecurityTestSeedRepositories($this->server);
    $this->actingAs($this->user);

    $this->post(route('security.repositories.toggle', $this->server), [
        ...vitoPestFeatureSecurityTestRepositoryIdentity('/etc/apt/sources.list', 1, 'http://archive.ubuntu.com/ubuntu', VITO_APT_SOURCES_LIST_HASH),
        'enabled' => false,
    ])->assertSessionDoesntHaveErrors();

    $stored = $this->server->refresh()->feature_data['apt_repositories'];
    expect($stored['status'])->toBe(SecurityControlStatus::READY->value)
        ->and($stored['error'])->toBe('The repository file changed on the server; the list was refreshed, try again.')
        ->and($stored['repositories'])->toHaveCount(5);
});

test('add a repository', function () {
    Queue::fake([CheckForUpdatesJob::class]);
    SSH::fake(VITO_APT_REPOSITORIES_OUTPUT);
    $this->actingAs($this->user);

    $this->post(route('security.repositories.store', $this->server), [
        'type' => 'repository',
        'name' => 'other',
        'uri' => 'https://apt.other.test/debian',
        'suites' => ['stable'],
        'components' => ['main', 'extra'],
        'architectures' => ['amd64'],
        'key_url' => 'https://apt.other.test/key.asc',
    ])->assertSessionDoesntHaveErrors();

    SSH::assertExecutedContains("'/etc/apt/sources.list.d/vito-other.sources'");
    SSH::assertExecutedContains("'/etc/apt/keyrings/vito-other.gpg'");
    SSH::assertExecutedContains('--dearmor');
    SSH::assertExecutedContains("--proto '=https'");
    SSH::assertExecutedContains("'https://apt.other.test/key.asc'");
    SSH::assertExecutedContains("Types: deb\nURIs: https://apt.other.test/debian\nSuites: stable\nComponents: main extra\nArchitectures: amd64\nSigned-By: /etc/apt/keyrings/vito-other.gpg'");
    Queue::assertPushed(CheckForUpdatesJob::class);
});

test('add a flat repository without a key', function () {
    Queue::fake([CheckForUpdatesJob::class]);
    SSH::fake(VITO_APT_REPOSITORIES_OUTPUT);
    $this->actingAs($this->user);

    $this->post(route('security.repositories.store', $this->server), [
        'type' => 'repository',
        'name' => 'flat',
        'uri' => 'https://flat.test/repo',
        'suites' => ['./'],
        'components' => [],
    ])->assertSessionDoesntHaveErrors();

    SSH::assertExecutedContains("'Types: deb\nURIs: https://flat.test/repo\nSuites: ./'");
    SSH::assertNotExecutedContains('curl');
});

test('invalid repositories are rejected', function (array $input, string $error) {
    Queue::fake();
    vitoPestFeatureSecurityTestSeedRepositories($this->server);
    $this->actingAs($this->user);

    $this->post(route('security.repositories.store', $this->server), [
        'type' => 'repository',
        'name' => 'other',
        'uri' => 'https://apt.other.test/debian',
        'suites' => ['stable'],
        'components' => ['main'],
        ...$input,
    ])->assertSessionHasErrors($error);
    Queue::assertNothingPushed();
})->with([
    'ftp uri' => [['uri' => 'ftp://apt.other.test/debian'], 'uri'],
    'uri with a space' => [['uri' => 'https://apt.other.test/de bian'], 'uri'],
    'uri with a quote' => [['uri' => "https://apt.other.test/it's"], 'uri'],
    'suite injection' => [['suites' => ['noble;id']], 'suites.0'],
    'component injection' => [['components' => ['$(x)']], 'components.0'],
    'flat suite with components' => [['suites' => ['./'], 'components' => ['main']], 'components'],
    'flat suite mixed with a normal suite' => [['suites' => ['stable', './'], 'components' => []], 'suites'],
    'missing components' => [['components' => []], 'components'],
    'insecure key url' => [['key_url' => 'http://apt.other.test/key.asc'], 'key_url'],
    'duplicate name' => [['name' => 'acme'], 'name'],
    'unsafe name' => [['name' => 'Acme;x'], 'name'],
]);

test('add a ppa on ubuntu', function () {
    Queue::fake([CheckForUpdatesJob::class]);
    SSH::fake(VITO_APT_REPOSITORIES_OUTPUT);
    $this->actingAs($this->user);

    $this->post(route('security.repositories.store', $this->server), [
        'type' => 'ppa',
        'ppa' => 'ppa:ondrej/nginx',
    ])->assertSessionDoesntHaveErrors();

    SSH::assertExecutedContains("add-apt-repository -y -n 'ppa:ondrej/nginx'");
});

test('ppas are rejected on debian and when unsafe', function (OperatingSystem $os, string $ppa) {
    Queue::fake();
    $this->server->update(['os' => $os]);
    $this->actingAs($this->user);

    $this->post(route('security.repositories.store', $this->server), ['type' => 'ppa', 'ppa' => $ppa])->assertSessionHasErrors('ppa');
    Queue::assertNothingPushed();
})->with([
    'debian' => [OperatingSystem::DEBIAN12, 'ppa:ondrej/nginx'],
    'injection' => [OperatingSystem::UBUNTU24, 'ppa:foo/bar;reboot'],
]);

test('remove a repository added in vito with its keyring', function () {
    Queue::fake([CheckForUpdatesJob::class]);
    SSH::fake(VITO_APT_REPOSITORIES_OUTPUT);
    vitoPestFeatureSecurityTestSeedRepositories($this->server);
    $this->actingAs($this->user);

    $this->post(route('security.repositories.remove', $this->server), vitoPestFeatureSecurityTestRepositoryIdentity('/etc/apt/sources.list.d/vito-acme.sources', 1, 'https://apt.acme.test/', str_repeat('c', 64)))
        ->assertSessionDoesntHaveErrors();

    SSH::assertExecutedContains("sudo sed -i '1,5d' '/etc/apt/sources.list.d/vito-acme.sources'");
    SSH::assertExecutedContains("sudo rm -f '/etc/apt/sources.list.d/vito-acme.sources'");
    SSH::assertExecutedContains("grep -qvE '^[[:space:]]*(#|$)'");
    SSH::assertExecutedContains("sudo rm -f '/etc/apt/keyrings/vito-acme.gpg'");
    Queue::assertPushed(CheckForUpdatesJob::class);
});

test('remove a service repository keeps its keyring and other entries', function () {
    Queue::fake([CheckForUpdatesJob::class]);
    SSH::fake(VITO_APT_REPOSITORIES_OUTPUT);
    vitoPestFeatureSecurityTestSeedRepositories($this->server);
    $this->actingAs($this->user);

    $this->post(route('security.repositories.remove', $this->server), vitoPestFeatureSecurityTestRepositoryIdentity('/etc/apt/sources.list.d/php.list', 1, 'https://packages.sury.org/php/', str_repeat('b', 64)))
        ->assertSessionDoesntHaveErrors();

    SSH::assertExecutedContains("sudo sed -i '1,1d' '/etc/apt/sources.list.d/php.list'");
    SSH::assertExecutedContains("grep -qE '^[[:space:]]*#?[[:space:]]*deb(-src)?[[:space:]]' '/etc/apt/sources.list.d/php.list'");
    SSH::assertNotExecutedContains('keyrings');
});

test('remove never deletes the main sources list', function () {
    Queue::fake([CheckForUpdatesJob::class]);
    SSH::fake(VITO_APT_REPOSITORIES_OUTPUT);
    vitoPestFeatureSecurityTestSeedRepositories($this->server);
    $this->actingAs($this->user);

    $this->post(route('security.repositories.remove', $this->server), vitoPestFeatureSecurityTestRepositoryIdentity('/etc/apt/sources.list', 1, 'http://archive.ubuntu.com/ubuntu', VITO_APT_SOURCES_LIST_HASH))
        ->assertSessionDoesntHaveErrors();

    SSH::assertExecutedContains("sudo sed -i '1,1d' '/etc/apt/sources.list'");
    SSH::assertNotExecutedContains("rm -f '/etc/apt/sources.list'");
});

test('a removal shifts lines so an old request for the next entry is refused', function () {
    Queue::fake([CheckForUpdatesJob::class]);
    $after = 'dddddddddddddddddddddddddddddddddddddddddddddddddddddddddddddddd';
    SSH::fake("VITO_APT_FILE|/etc/apt/sources.list|{$after}\n|deb http://archive.ubuntu.com/ubuntu noble-updates main\n\nVITO_APT_UPDATE\n\n");
    vitoPestFeatureSecurityTestSeedRepositories($this->server);
    $this->actingAs($this->user);

    $this->post(route('security.repositories.remove', $this->server), vitoPestFeatureSecurityTestRepositoryIdentity('/etc/apt/sources.list', 1, 'http://archive.ubuntu.com/ubuntu', VITO_APT_SOURCES_LIST_HASH))
        ->assertSessionDoesntHaveErrors();
    expect($this->server->refresh()->feature_data['apt_repositories']['files'])->toBe(['/etc/apt/sources.list' => $after]);

    $this->post(route('security.repositories.remove', $this->server), vitoPestFeatureSecurityTestRepositoryIdentity('/etc/apt/sources.list', 2, 'http://archive.ubuntu.com/ubuntu', VITO_APT_SOURCES_LIST_HASH))
        ->assertSessionHasErrors('repository');
});

test('the update check tolerates failing repositories', function () {
    $script = view('ssh.os.available-updates')->render();

    expect($script)
        ->toContain('|| APT_UPDATE_STATUS=$?')
        ->toContain('VITO_APT_FILE|$f|')
        ->toContain('head -c 65536')
        ->toContain('echo VITO_APT_UPDATE')
        ->toContain("sed -E '".AptRepositories::REDACT."; s/^/|/'")
        ->not->toContain('VITO_APT_ERR');
});

test('a busy apt lock fails the update check and keeps the stored repositories', function () {
    vitoPestFeatureSecurityTestSeedRepositories($this->server);
    $before = $this->server->refresh()->feature_data['apt_repositories'];
    SSH::fake()->execWillFail();

    expect(fn () => $this->server->checkForUpdates())->toThrow(SSHCommandError::class);

    expect($this->server->refresh()->feature_data['apt_repositories'])->toBe($before);
});

test('apt update waits for the lists lock before giving up', function (string $view, array $data, int $wait) {
    $script = view($view, $data)->render();

    expect($script)
        ->toContain('APT_UPDATE_DEADLINE=$(( $(date +%s) + '.$wait.' ))')
        ->toContain('sleep 5');
})->with([
    'update check' => ['ssh.os.available-updates', [], 20],
    'upgrade' => ['ssh.os.upgrade', ['packages' => '', 'packageNames' => '', 'kernelPackages' => '', 'kernelPackageNames' => ''], 300],
]);

test('upgrade script tolerates failing repositories but not a busy apt lock', function () {
    $script = view('ssh.os.upgrade', ['packages' => '', 'packageNames' => '', 'kernelPackages' => '', 'kernelPackageNames' => ''])->render();

    expect($script)
        ->toContain('|| APT_UPDATE_STATUS=$?')
        ->toContain('Could not get lock')
        ->toContain('<<< "$APT_UPDATE"')
        ->toContain('VITO_SSH_ERROR: apt is busy')
        ->toContain('echo VITO_APT_UPDATE');
    collect(explode("\n", $script))
        ->filter(fn (string $line) => str_contains($line, 'apt-get update'))
        ->each(fn (string $line) => expect($line)->toContain('APT_UPDATE=$('));
});

test('an update run completes when a repository fails', function () {
    Notifier::spy();
    SSH::fake("Packages upgraded:1\nKernel upgraded:0\nReboot required:0\nAvailable updates:0\nKernel updates:0\n".VITO_APT_REPOSITORIES_OUTPUT);

    app(Update::class)->update($this->server);

    Notifier::shouldNotHaveReceived('send');
    $this->assertDatabaseMissing('server_logs', ['server_id' => $this->server->id, 'type' => 'update-server-failed']);
    expect($this->server->refresh()->feature_data['apt_repositories']['repositories'][4]['errors'])->toBe(["Could not resolve 'apt.acme.test'"]);
});

test('updates page links failing repositories', function () {
    vitoPestFeatureSecurityTestSeedRepositories($this->server);
    $this->actingAs($this->user);

    $this->get(route('security.updates', $this->server))
        ->assertInertia(fn (AssertableInertia $page) => $page->where('aptErrors', ["https://apt.acme.test/: Could not resolve 'apt.acme.test'", 'E: Something unrelated']));
});

test('repositories that are already configured cannot be added again', function (string $uri, array $suites) {
    Queue::fake();
    vitoPestFeatureSecurityTestSeedRepositories($this->server);
    $this->actingAs($this->user);

    $this->post(route('security.repositories.store', $this->server), [
        'type' => 'repository',
        'name' => 'again',
        'uri' => $uri,
        'suites' => $suites,
        'components' => ['main'],
    ])->assertSessionHasErrors('uri');
    Queue::assertNothingPushed();
})->with([
    'same uri' => ['https://apt.acme.test/', ['stable']],
    'case and trailing slash' => ['https://APT.acme.test', ['stable', 'testing']],
    'service repository' => ['https://packages.sury.org/php', ['noble']],
]);

test('the same uri with another suite can be added', function () {
    Queue::fake();
    vitoPestFeatureSecurityTestSeedRepositories($this->server);
    $this->actingAs($this->user);

    $this->post(route('security.repositories.store', $this->server), [
        'type' => 'repository',
        'name' => 'testing',
        'uri' => 'https://apt.acme.test',
        'suites' => ['testing'],
        'components' => ['main'],
    ])->assertSessionDoesntHaveErrors();
    Queue::assertPushed(ManageAptRepositoriesJob::class);
});

test('a failed repository change keeps retrying the lock to record the failure', function () {
    Event::fake([SocketEvent::class]);
    vitoPestFeatureSecurityTestSeedRepositories($this->server);
    $this->server->jsonUpdate('feature_data', 'apt_repositories', [...$this->server->feature_data['apt_repositories'], 'status' => SecurityControlStatus::UPDATING->value]);
    $busy = 0;
    $lock = Mockery::mock(Lock::class);
    $lock->shouldReceive('block')->andReturnUsing(function (int $seconds, callable $callback) use (&$busy): mixed {
        if (++$busy <= 5) {
            throw new LockTimeoutException;
        }

        return $callback();
    });
    Cache::shouldReceive('lock')->andReturn($lock);

    (new ManageAptRepositoriesJob($this->server, 'toggle'))->failed(new RuntimeException('failed'));

    expect($busy)->toBe(6)
        ->and($this->server->refresh()->feature_data['apt_repositories']['status'])->toBe(SecurityControlStatus::FAILED->value);
});

test('a lock timeout while saving the result fails the job instead of running the change again', function () {
    Queue::fake([CheckForUpdatesJob::class]);
    Event::fake([SocketEvent::class]);
    SSH::fake(VITO_APT_REPOSITORIES_OUTPUT);
    $repository = AptRepositories::parse(VITO_APT_REPOSITORIES_OUTPUT)['repositories'][0];
    $uniqueLock = Mockery::mock(Lock::class);
    $uniqueLock->shouldReceive('get')->andReturn(true);
    $uniqueLock->shouldReceive('release')->andReturn(true);
    $stateLock = Mockery::mock(Lock::class);
    $stateLock->shouldReceive('block')->andThrow(new LockTimeoutException);
    Cache::shouldReceive('lock')->andReturnUsing(fn (string $key) => str_starts_with($key, 'unique-queue:') || str_ends_with($key, ':update-run') ? $uniqueLock : $stateLock);

    $job = (new ManageAptRepositoriesJob($this->server, 'toggle', ['repository' => $repository, 'hash' => VITO_APT_SOURCES_LIST_HASH, 'enabled' => false]))->withFakeQueueInteractions();
    $job->handle();

    $job->assertFailedWith(RuntimeException::class);
    $job->assertNotReleased();
    expect(SSH::getExecutedCommands())->toHaveCount(1);
    Queue::assertNotPushed(CheckForUpdatesJob::class);

    $job->failed(new RuntimeException('Could not save the repository list. Run a check to refresh it.', previous: new LockTimeoutException));

    $this->assertDatabaseHas('server_logs', ['server_id' => $this->server->id, 'type' => 'apt-repositories-toggle-failed']);
});

test('a job that could not save its result marks the operation as failed', function () {
    Queue::fake([CheckForUpdatesJob::class]);
    $this->server->jsonUpdate('feature_data', 'apt_repositories', ['status' => SecurityControlStatus::UPDATING->value, 'started_at' => now()->toIso8601String()]);

    (new ManageAptRepositoriesJob($this->server, 'toggle'))->failed(new RuntimeException('Could not save the repository list. Run a check to refresh it.', previous: new LockTimeoutException));

    $stored = $this->server->refresh()->feature_data['apt_repositories'];
    expect($stored['status'])->toBe(SecurityControlStatus::FAILED->value)
        ->and($stored['error'])->toBe('Could not save the repository list. Run a check to refresh it.');
});

const VITO_APT_UNREADABLE_OUTPUT = "Packages upgraded:2\nKernel upgraded:1\nReboot required:1\n"
    ."VITO_APT_FILE|/etc/apt/sources.list|aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa\n"
    ."|deb http://archive.ubuntu.com/ubuntu noble main\n"
    ."|deb http://archive.ubuntu.com/ubuntu noble-updates main\n\n"
    ."VITO_APT_FILE|/etc/apt/sources.list.d/php.list|bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb\n"
    ."|deb [signed-by=/usr/share/keyrings/sury-php-archive-keyring.gpg] https://packages.sury.org/php/ noble main\n"
    ."|# deb-src https://packages.sury.org/php/ noble main\n\n"
    ."VITO_APT_FILE|/etc/apt/sources.list.d/vito-acme.sources|cccccccccccccccccccccccccccccccccccccccccccccccccccccccccccccccc\n"
    ."|Types: deb\n|URIs: https://apt.acme.test/\n|Suites: stable\n|Components: main\n|Signed-By: /etc/apt/keyrings/vito-acme.gpg\n\n"
    ."VITO_APT_UPDATE\n"
    ."|E: Malformed entry 1 in list file /etc/apt/sources.list.d/broken.list (Component)\n"
    ."|E: The list of sources could not be read.\n\n"
    ."VITO_PACKAGES_UNAVAILABLE\n";

test('the update check stores repository health when apt cannot read the sources', function () {
    Notification::fake();
    vitoPestFeatureSecurityTestSeedPackages($this->server, ['libfoo']);
    $packages = $this->server->refresh()->feature_data['package_updates'];
    SSH::fake(VITO_APT_UNREADABLE_OUTPUT);

    expect(fn () => $this->server->checkForUpdates())->toThrow(AptSourcesUnreadable::class, 'apt could not read the repository configuration. Fix it on the Repositories page.');

    $this->server->refresh();
    $stored = $this->server->feature_data['apt_repositories'];
    expect($stored['health_checked'])->toBeFalse()
        ->and($stored['error'])->toBe(AptRepositories::UNREADABLE_MESSAGE)
        ->and($stored['repositories'])->toHaveCount(5)
        ->and($this->server->feature_data['package_updates']['packages'])->toBe($packages['packages'])
        ->and($this->server->feature_data['package_updates']['approved'])->toBe(['libfoo']);
});

test('the update check job refreshes open pages when the sources are unreadable', function () {
    Event::fake([SocketEvent::class]);
    SSH::fake(VITO_APT_UNREADABLE_OUTPUT);

    $job = (new CheckForUpdatesJob($this->server))->withFakeQueueInteractions();
    $job->handle();

    $job->assertFailedWith(AptSourcesUnreadable::class);
    Event::assertDispatched(SocketEvent::class, fn (SocketEvent $event): bool => $event->data->type === 'server.updated');
    expect($this->server->refresh()->feature_data['apt_repositories']['health_checked'])->toBeFalse();
});

test('checking for updates reports unreadable sources instead of stale counts', function () {
    vitoPestFeatureSecurityTestSeedPackages($this->server);
    SSH::fake(VITO_APT_UNREADABLE_OUTPUT);
    $this->actingAs($this->user);

    $this->post(route('servers.check-for-updates', $this->server))
        ->assertStatus(500)
        ->assertJson(['error' => 'apt could not read the repository configuration. Fix it on the Repositories page.']);

    expect($this->server->refresh()->feature_data['apt_repositories']['error'])->toBe(AptRepositories::UNREADABLE_MESSAGE);
});

test('an update run with unreadable sources afterwards still restarts and forgets installed packages', function () {
    Queue::fake([CheckForUpdatesJob::class]);
    vitoPestFeatureSecurityTestSeedPackages($this->server, ['libfoo'], kernelApproved: true);
    SSH::fake(VITO_APT_UNREADABLE_OUTPUT);

    app(Update::class)->update($this->server);

    SSH::assertExecutedContains('sudo reboot');
    $this->server->refresh();
    expect($this->server->status)->toBe(ServerStatus::DISCONNECTED)
        ->and($this->server->packageUpdates())->toBe([])
        ->and($this->server->feature_data['apt_repositories']['health_checked'])->toBeFalse();
    $this->assertDatabaseHas('server_logs', ['server_id' => $this->server->id, 'type' => 'check-for-updates-failed']);
    Queue::assertPushed(CheckForUpdatesJob::class);
});

test('the update check dumps the sources before any step that can stop it, except a busy apt lock', function () {
    $script = view('ssh.os.available-updates')->render();

    expect(strpos($script, 'VITO_APT_FILE'))->toBeGreaterThan(strpos($script, 'VITO_SSH_ERROR: apt is busy'))
        ->and(strpos($script, 'VITO_APT_FILE'))->toBeLessThan(strpos($script, 'apt list --upgradable'))
        ->and(strpos($script, 'echo VITO_APT_UPDATE'))->toBeLessThan(strpos($script, 'apt list --upgradable'))
        ->and($script)->toContain('echo "VITO_PACKAGES_UNAVAILABLE"');
});

test('package counts ignore matching text inside dumped sources', function () {
    SSH::fake('VITO_APT_FILE|/etc/apt/sources.list|'.VITO_APT_SOURCES_LIST_HASH."\n|# Available updates:9\n|# Packages classified:0\n|deb http://archive.ubuntu.com/ubuntu noble main\n\nVITO_APT_UPDATE\n\n".VITO_UPDATES_OUTPUT);

    $result = $this->server->os()->availableUpdates();

    expect($result['updates'])->toBe(2)
        ->and($result['classified'])->toBeTrue()
        ->and($result['available'])->toBeTrue()
        ->and($result['packages'])->toHaveCount(3);
});

test('the updates banner shows repository failures but not informational warnings', function (string $line, bool $banner) {
    vitoPestFeatureSecurityTestSeedRepositories($this->server, str_replace(
        "|Err:2 https://apt.acme.test stable InRelease\n|  Could not resolve 'apt.acme.test'\n|W: Failed to fetch https://apt.acme.test/dists/stable/InRelease  Could not resolve 'apt.acme.test'\n|E: Something unrelated\n",
        "|{$line}\n",
        VITO_APT_REPOSITORIES_OUTPUT
    ));
    $this->actingAs($this->user);

    $this->get(route('security.updates', $this->server))
        ->assertInertia(fn (AssertableInertia $page) => $page->where('aptErrors', $banner ? [$line] : []));
    $this->get(route('security.repositories', $this->server))
        ->assertInertia(fn (AssertableInertia $page) => $page->where('repositories.2.errors', [])->where('general_errors', [$line]));
})->with([
    'expired key' => ['W: An error occurred during the signature verification. The repository is not updated and the previous index files will be used. GPG error: https://repo.mysql.com/apt/ubuntu noble InRelease: The following signatures were invalid: EXPKEYSIG B7B3B788A8D3785C MySQL Release Engineering', true],
    'apt 3 openpgp' => ['Warning: OpenPGP signature verification failed: https://repo.mysql.com/apt/debian trixie InRelease: Sub-process /usr/bin/sqv returned an error code (1)', true],
    'unsigned' => ["E: The repository 'https://unsigned.test/apt stable InRelease' is not signed.", true],
    'failed to fetch' => ["W: Failed to fetch https://other.test/apt/dists/stable/InRelease  Could not resolve 'other.test'", true],
    'weak algorithm' => ['W: https://repo.example/dists/stable/InRelease: Signature by key 0123456789ABCDEF uses weak algorithm (rsa1024)', false],
    'policy will reject' => ['Warning: https://repo.example/dists/stable/InRelease: Policy will reject signature within a year, see --audit for details', false],
    'legacy keyring' => ['W: https://packages.sury.org/php/dists/noble/InRelease: Key is stored in legacy trusted.gpg keyring (/etc/apt/trusted.gpg), see the DEPRECATION section in apt-key(8) for details.', false],
    'configured multiple times' => ['W: Target Packages (main/binary-amd64/Packages) is configured multiple times in /etc/apt/sources.list:1 and /etc/apt/sources.list.d/dup.list:1', false],
]);

/**
 * @param  array<string, string>  $files
 */
function vitoPestFeatureSecurityTestManagedOutput(array $files = [], string $keys = '', string $update = ''): string
{
    $files = [
        '/etc/apt/sources.list' => 'deb http://archive.ubuntu.com/ubuntu noble main',
        '/etc/apt/sources.list.d/ondrej-ubuntu-php-noble.list' => "deb https://ppa.launchpadcontent.net/ondrej/php/ubuntu/ noble main\n# deb-src https://ppa.launchpadcontent.net/ondrej/php/ubuntu/ noble main",
        '/etc/apt/sources.list.d/mysql.list' => 'deb [signed-by=/usr/share/keyrings/mysql-archive-keyring.gpg] http://repo.mysql.com/apt/ubuntu noble mysql-8.4-lts',
        '/etc/apt/sources.list.d/vito-acme.sources' => "Types: deb\nURIs: https://apt.acme.test/\nSuites: stable\nComponents: main\nSigned-By: /etc/apt/keyrings/vito-acme.gpg",
        ...$files,
    ];

    $output = '';
    foreach ($files as $path => $content) {
        $output .= "VITO_APT_FILE|{$path}|".hash('sha256', $content)."\n".implode("\n", array_map(fn (string $line): string => "|{$line}", explode("\n", $content)))."\n\n";
    }

    return $output.$keys."VITO_APT_UPDATE\n".($update !== '' ? "|{$update}\n" : '')."\n";
}

function vitoPestFeatureSecurityTestKey(string $path, ?int $expiresInHours, string $fingerprint = 'BCA43417C3B485DD128EC6D4B7B3B788A8D3785C'): string
{
    $expires = $expiresInHours !== null ? (string) now()->addHours($expiresInHours)->getTimestamp() : '';

    return "VITO_APT_KEY|{$path}|ok\n|pub:-:4096:1:B7B3B788A8D3785C:1698082010:{$expires}::-:::scESC::::::23::0:\n|fpr:::::::::{$fingerprint}:\n";
}

/**
 * @return array<string, mixed>
 */
function vitoPestFeatureSecurityTestManagedIdentity(string $file, int $line, string $uri, string $content): array
{
    return vitoPestFeatureSecurityTestRepositoryIdentity($file, $line, $uri, hash('sha256', $content));
}

const VITO_APT_ONDREJ_LIST = "deb https://ppa.launchpadcontent.net/ondrej/php/ubuntu/ noble main\n# deb-src https://ppa.launchpadcontent.net/ondrej/php/ubuntu/ noble main";

const VITO_APT_MYSQL_LIST = 'deb [signed-by=/usr/share/keyrings/mysql-archive-keyring.gpg] http://repo.mysql.com/apt/ubuntu noble mysql-8.4-lts';

const VITO_APT_SURY_LIST = 'deb [signed-by=/usr/share/keyrings/sury-php-archive-keyring.gpg] https://packages.sury.org/php/ noble main';

const VITO_APT_DRY_READY = "VITO_DRY_UPDATE\n|Hit:1 https://packages.sury.org/php noble InRelease\n\nVITO_DRY|php8.3-cli|8.3.1-1|8.3.2-1|newer\nVITO_DRY_SIM|ok\n";

/**
 * @param  array<string, mixed>  $overrides
 */
function vitoPestFeatureSecurityTestSeedMigration(Server $server, array $identity, array $overrides = []): void
{
    $stored = $server->refresh()->feature_data['apt_repositories'];
    $target = AptSources::render('php-sury', $server->os, null, $stored['codename'] ?? null);
    $server->jsonUpdate('feature_data', 'apt_repositories', [
        ...$stored,
        'migration' => [...$identity, 'line' => (int) $identity['line'], 'target' => $target, 'target_hash' => $stored['files'][$target['file']] ?? null, 'from' => $identity['uri'], 'to' => 'https://packages.sury.org/php/', 'label' => 'PHP', 'packages' => [], 'simulation' => ['ok' => true, 'errors' => []], 'target_errors' => [], 'nolist' => false, 'warnings' => [], 'result' => 'ready', 'checked_at' => now()->toIso8601String(), ...$overrides],
    ]);
}

test('repositories page exposes key status and outdated sources', function () {
    $this->server->update(['os' => OperatingSystem::UBUNTU24]);
    vitoPestFeatureSecurityTestSeedRepositories($this->server, vitoPestFeatureSecurityTestManagedOutput(keys: vitoPestFeatureSecurityTestKey('/usr/share/keyrings/mysql-archive-keyring.gpg', 10 * 24 + 1)));
    $this->actingAs($this->user);

    $this->get(route('security.repositories', $this->server))
        ->assertInertia(fn (AssertableInertia $page) => $page->component('security/repositories')
            ->where('repositories.1.managed', 'php-ondrej')
            ->where('repositories.1.outdated', ['Vito now installs PHP from packages.sury.org.'])
            ->where('repositories.1.refreshable', false)
            ->where('repositories.2.outdated', [])
            ->where('repositories.3.managed', 'mysql')
            ->where('repositories.3.refreshable', true)
            ->where('repositories.3.key.status', 'expiring')
            ->where('repositories.3.key.days', 10)
            ->where('repositories.4.managed', null)
            ->where('migration', null));
});

test('server warnings count repository problems from the repositories page', function () {
    $this->server->update(['os' => OperatingSystem::UBUNTU24]);
    expect(collect($this->server->getWarnings())->pluck('key'))->not->toContain('repository_problems');

    vitoPestFeatureSecurityTestSeedRepositories($this->server, vitoPestFeatureSecurityTestManagedOutput(keys: vitoPestFeatureSecurityTestKey('/usr/share/keyrings/mysql-archive-keyring.gpg', 10 * 24 + 1).vitoPestFeatureSecurityTestKey('/etc/apt/keyrings/vito-acme.gpg', -48)));

    expect(collect($this->server->refresh()->getWarnings())->firstWhere('key', 'repository_problems'))->toBe(['key' => 'repository_problems', 'count' => 3]);

    vitoPestFeatureSecurityTestSeedRepositories($this->server);

    expect(collect($this->server->refresh()->getWarnings())->firstWhere('key', 'repository_problems'))->toBe(['key' => 'repository_problems', 'count' => 1]);

    $this->server->jsonUpdate('feature_data', 'apt_repositories', [...$this->server->feature_data['apt_repositories'], 'health_checked' => false]);

    expect(collect($this->server->refresh()->getWarnings())->pluck('key'))->not->toContain('repository_problems');
});

test('a failed restore counts as a repository problem and failed changes refresh the server warnings', function () {
    $this->server->update(['os' => OperatingSystem::UBUNTU24]);
    vitoPestFeatureSecurityTestSeedRestoreNeeded($this->server);
    Event::fake([SocketEvent::class]);

    expect(collect($this->server->refresh()->getWarnings())->firstWhere('key', 'repository_problems'))->toBe(['key' => 'repository_problems', 'count' => 2]);

    (new ManageAptRepositoriesJob($this->server, 'toggle'))->failed(new RuntimeException('failed'));

    Event::assertDispatched(SocketEvent::class, fn (SocketEvent $event): bool => $event->data->type === 'server.updated');
});

test('updates page warns about expiring managed keys only', function () {
    $this->server->update(['os' => OperatingSystem::UBUNTU24]);
    vitoPestFeatureSecurityTestSeedRepositories($this->server, vitoPestFeatureSecurityTestManagedOutput(keys: vitoPestFeatureSecurityTestKey('/usr/share/keyrings/mysql-archive-keyring.gpg', 10 * 24 + 1).vitoPestFeatureSecurityTestKey('/etc/apt/keyrings/vito-acme.gpg', -48)));
    $this->actingAs($this->user);

    $this->get(route('security.updates', $this->server))
        ->assertInertia(fn (AssertableInertia $page) => $page->where('aptKeyWarnings', [
            ['label' => 'MySQL', 'uri' => 'http://repo.mysql.com/apt/ubuntu', 'status' => 'expiring', 'days' => 10],
        ]));
});

test('the update check stores keyring expiry in one call', function () {
    Notification::fake();
    SSH::fake(VITO_UPDATES_OUTPUT."\n".vitoPestFeatureSecurityTestManagedOutput(keys: vitoPestFeatureSecurityTestKey('/usr/share/keyrings/mysql-archive-keyring.gpg', null)));

    $this->server->checkForUpdates();

    expect(SSH::getExecutedCommands())->toHaveCount(1)
        ->and($this->server->refresh()->feature_data['apt_repositories']['keys'])->toBe([
            '/usr/share/keyrings/mysql-archive-keyring.gpg' => ['status' => 'ok', 'fingerprints' => ['BCA43417C3B485DD128EC6D4B7B3B788A8D3785C'], 'expires_at' => null],
        ]);
    SSH::assertExecutedContains('VITO_APT_KEY|$k|ok');
});

test('the update check stores the live os codename', function () {
    Notification::fake();
    $this->server->update(['os' => OperatingSystem::UBUNTU24]);
    SSH::fake(VITO_UPDATES_OUTPUT."\nVITO_OS_CODENAME|resolute\n".vitoPestFeatureSecurityTestManagedOutput(['/etc/apt/sources.list.d/php.list' => 'deb [signed-by=/usr/share/keyrings/sury-php-archive-keyring.gpg] https://packages.sury.org/php/ resolute main']));
    $this->actingAs($this->user);

    $this->server->checkForUpdates();

    expect(SSH::getExecutedCommands())->toHaveCount(1)
        ->and($this->server->refresh()->feature_data['apt_repositories']['codename'])->toBe('resolute');
    SSH::assertExecutedContains('echo "VITO_OS_CODENAME|');
    $this->get(route('security.repositories', $this->server))
        ->assertInertia(fn (AssertableInertia $page) => $page->where('repositories.5.uris.0', 'https://packages.sury.org/php/')->where('repositories.5.managed', 'php-sury')->where('repositories.5.outdated', []));
});

test('the keyring partial sets no trap', function () {
    expect(view('ssh.os.apt-sources')->render())->not->toContain('trap')
        ->and(view('ssh.os.apt-sources')->render())->toContain('--import-options show-only');
});

test('the updates banner shows signature errors of a known repository', function () {
    $line = 'W: An error occurred during the signature verification. The repository is not updated and the previous index files will be used. GPG error: http://repo.mysql.com/apt/ubuntu noble InRelease: The following signatures were invalid: EXPKEYSIG B7B3B788A8D3785C MySQL Release Engineering';
    vitoPestFeatureSecurityTestSeedRepositories($this->server, vitoPestFeatureSecurityTestManagedOutput(update: $line));
    $this->actingAs($this->user);

    $this->get(route('security.updates', $this->server))
        ->assertInertia(fn (AssertableInertia $page) => $page->where('aptErrors', ["http://repo.mysql.com/apt/ubuntu: {$line}"]));
    $this->get(route('security.repositories', $this->server))
        ->assertInertia(fn (AssertableInertia $page) => $page->where('general_errors', [])->where('repositories.3.key_error', 'expired')->where('repositories.3.key.status', 'expired'));
});

test('refresh a managed key', function () {
    Queue::fake([CheckForUpdatesJob::class]);
    $this->server->update(['os' => OperatingSystem::UBUNTU24]);
    SSH::fake(vitoPestFeatureSecurityTestManagedOutput());
    vitoPestFeatureSecurityTestSeedRepositories($this->server, vitoPestFeatureSecurityTestManagedOutput());
    $this->actingAs($this->user);

    $this->post(route('security.repositories.refresh-key', $this->server), vitoPestFeatureSecurityTestManagedIdentity('/etc/apt/sources.list.d/mysql.list', 1, 'http://repo.mysql.com/apt/ubuntu', VITO_APT_MYSQL_LIST))
        ->assertSessionDoesntHaveErrors();

    SSH::assertExecutedContains("-v accepted='BCA43417C3B485DD128EC6D4B7B3B788A8D3785C'");
    SSH::assertExecutedContains("'/usr/share/keyrings/mysql-archive-keyring.gpg'.vito-new");
    SSH::assertExecutedContains("--proto '=https'");
    $stored = $this->server->refresh()->feature_data['apt_repositories'];
    expect($stored['status'])->toBe(SecurityControlStatus::READY->value)
        ->and($stored['repositories'])->toHaveCount(5);
    Queue::assertPushed(CheckForUpdatesJob::class);
});

test('refresh the key of a mysql 8.0 source', function () {
    Queue::fake([CheckForUpdatesJob::class]);
    $this->server->update(['os' => OperatingSystem::UBUNTU24]);
    $content = 'deb [signed-by=/usr/share/keyrings/mysql-archive-keyring.gpg] http://repo.mysql.com/apt/ubuntu noble mysql-8.0';
    $output = vitoPestFeatureSecurityTestManagedOutput(['/etc/apt/sources.list.d/mysql.list' => $content]);
    SSH::fake($output);
    vitoPestFeatureSecurityTestSeedRepositories($this->server, $output);
    $this->actingAs($this->user);

    $this->post(route('security.repositories.refresh-key', $this->server), vitoPestFeatureSecurityTestManagedIdentity('/etc/apt/sources.list.d/mysql.list', 1, 'http://repo.mysql.com/apt/ubuntu', $content))
        ->assertSessionDoesntHaveErrors();

    SSH::assertExecutedContains("'/usr/share/keyrings/mysql-archive-keyring.gpg'.vito-new");
});

test('refresh key is refused for custom and other repositories', function (string $file, int $line, string $uri, string $content) {
    Queue::fake();
    vitoPestFeatureSecurityTestSeedRepositories($this->server, vitoPestFeatureSecurityTestManagedOutput());
    $this->actingAs($this->user);

    $this->post(route('security.repositories.refresh-key', $this->server), vitoPestFeatureSecurityTestManagedIdentity($file, $line, $uri, $content))
        ->assertSessionHasErrors(['repository' => 'Only keys of sources Vito manages can be refreshed.']);
    Queue::assertNothingPushed();
})->with([
    'custom' => ['/etc/apt/sources.list.d/vito-acme.sources', 1, 'https://apt.acme.test/', "Types: deb\nURIs: https://apt.acme.test/\nSuites: stable\nComponents: main\nSigned-By: /etc/apt/keyrings/vito-acme.gpg"],
    'system' => ['/etc/apt/sources.list', 1, 'http://archive.ubuntu.com/ubuntu', 'deb http://archive.ubuntu.com/ubuntu noble main'],
    'ppa' => ['/etc/apt/sources.list.d/ondrej-ubuntu-php-noble.list', 1, 'https://ppa.launchpadcontent.net/ondrej/php/ubuntu/', VITO_APT_ONDREJ_LIST],
]);

test('migration and refresh routes require manage permission', function (string $method, string $route) {
    Queue::fake();
    vitoPestFeatureSecurityTestSeedRepositories($this->server, vitoPestFeatureSecurityTestManagedOutput());
    $this->actingAs(vitoPestFeatureSecurityTestProjectMember($this->server, UserRole::USER));

    $this->{$method}(route($route, $this->server), vitoPestFeatureSecurityTestManagedIdentity('/etc/apt/sources.list.d/mysql.list', 1, 'http://repo.mysql.com/apt/ubuntu', VITO_APT_MYSQL_LIST))
        ->assertForbidden();
    Queue::assertNothingPushed();
})->with([
    'refresh key' => ['post', 'security.repositories.refresh-key'],
    'check' => ['post', 'security.repositories.migrate.check'],
    'migrate' => ['post', 'security.repositories.migrate'],
    'dismiss' => ['delete', 'security.repositories.migration.destroy'],
]);

test('a rejected key stores the script message', function () {
    Queue::fake([CheckForUpdatesJob::class]);
    $log = ServerLog::log($this->server, 'apt-key-refresh', "VITO_APT_MSG|No valid signing key matching the fingerprints Vito trusts was found for MySQL. Vito needs an update for this source.\nVITO_SSH_ERROR\n");

    (new ManageAptRepositoriesJob($this->server, 'refreshKey'))->failed(new SSHCommandError('SSH command failed with an error', log: $log));

    expect($this->server->refresh()->feature_data['apt_repositories']['error'])->toBe('No valid signing key matching the fingerprints Vito trusts was found for MySQL. Vito needs an update for this source.');
});

test('check an outdated source', function () {
    Queue::fake([CheckForUpdatesJob::class]);
    $this->server->update(['os' => OperatingSystem::UBUNTU24]);
    SSH::fake(VITO_APT_DRY_READY);
    vitoPestFeatureSecurityTestSeedRepositories($this->server, vitoPestFeatureSecurityTestManagedOutput());
    $this->actingAs($this->user);
    $identity = vitoPestFeatureSecurityTestManagedIdentity('/etc/apt/sources.list.d/ondrej-ubuntu-php-noble.list', 1, 'https://ppa.launchpadcontent.net/ondrej/php/ubuntu/', VITO_APT_ONDREJ_LIST);

    $this->post(route('security.repositories.migrate.check', $this->server), $identity)->assertSessionDoesntHaveErrors();

    SSH::assertExecutedContains('Dir::State::Lists="$T/lists"');
    SSH::assertExecutedContains('APT::Sandbox::User=root');
    SSH::assertExecutedContains('sudo cp -rL /etc/apt/sources.list.d/. "$T/etc/sources.list.d/"');
    SSH::assertNotExecutedContains('install -y gnupg');
    SSH::assertExecutedContains('#clear APT::Update::Post-Invoke-Success;');
    SSH::assertNotExecutedContains('APT::Update::Post-Invoke-Success::=');
    SSH::assertExecutedContains('15058500A0235D97F5D10063B188E2B695BD4743');
    $stored = $this->server->refresh()->feature_data['apt_repositories'];
    expect($stored['status'])->toBe(SecurityControlStatus::READY->value)
        ->and($stored['migration'])->toMatchArray([...$identity, 'from' => 'https://ppa.launchpadcontent.net/ondrej/php/ubuntu/', 'to' => 'https://packages.sury.org/php/', 'result' => 'ready'])
        ->and($stored['migration']['packages'])->toBe([['name' => 'php8.3-cli', 'installed' => '8.3.1-1', 'available' => '8.3.2-1', 'status' => 'newer']]);

    $this->get(route('security.repositories', $this->server))
        ->assertInertia(fn (AssertableInertia $page) => $page->where('migration.result', 'ready'));
});

const VITO_APT_MYSQL_CONFIG_LIST = <<<'TXT'
# Use command 'dpkg-reconfigure mysql-apt-config' as root for modifications.
deb [signed-by=/usr/share/keyrings/mysql-apt-config.gpg] http://repo.mysql.com/apt/ubuntu/ noble mysql-apt-config
deb [signed-by=/usr/share/keyrings/mysql-apt-config.gpg] http://repo.mysql.com/apt/ubuntu/ noble mysql-8.4-lts
deb [signed-by=/usr/share/keyrings/mysql-apt-config.gpg] http://repo.mysql.com/apt/ubuntu/ noble mysql-tools
deb-src [signed-by=/usr/share/keyrings/mysql-apt-config.gpg] http://repo.mysql.com/apt/ubuntu/ noble mysql-8.4-lts
TXT;

test('a source whose only problem is its key moves every entry of that address to the trusted key', function (int $line) {
    Queue::fake([CheckForUpdatesJob::class]);
    $this->server->update(['os' => OperatingSystem::UBUNTU24]);
    $extra = "Types: deb\nURIs: http://repo.mysql.com/apt/ubuntu\nSuites: noble\nComponents: mysql-innovation\nEnabled: no";
    $files = ['/etc/apt/sources.list.d/mysql.list' => VITO_APT_MYSQL_CONFIG_LIST, '/etc/apt/sources.list.d/extra.sources' => $extra];
    vitoPestFeatureSecurityTestSeedRepositories($this->server, vitoPestFeatureSecurityTestManagedOutput($files, vitoPestFeatureSecurityTestKey('/usr/share/keyrings/mysql-apt-config.gpg', -24)));
    $this->actingAs($this->user);
    $identity = vitoPestFeatureSecurityTestManagedIdentity('/etc/apt/sources.list.d/mysql.list', $line, 'http://repo.mysql.com/apt/ubuntu/', VITO_APT_MYSQL_CONFIG_LIST);

    SSH::fake("VITO_DRY_UPDATE\n|Hit:1 http://repo.mysql.com/apt/ubuntu noble InRelease\n\nVITO_DRY_SIM|ok\n");
    $this->post(route('security.repositories.migrate.check', $this->server), $identity)->assertSessionDoesntHaveErrors();

    SSH::assertExecutedContains("awk -v ranges='2:2 3:3 4:4 5:5' -v key=\"\$T/target.gpg\" -v deb822=0");
    SSH::assertExecutedContains("awk -v ranges='1:5' -v key=\"\$T/target.gpg\" -v deb822=1");
    SSH::assertExecutedContains('sudo tee "$T/etc/sources.list.d/extra.sources"');
    SSH::assertNotExecutedContains('sudo sed -i');
    SSH::assertNotExecutedContains('echo VITO_DRY_NOLIST');
    $migration = $this->server->refresh()->feature_data['apt_repositories']['migration'];
    expect($migration['result'])->toBe('ready')
        ->and($migration['target']['keyring'])->toBe('/usr/share/keyrings/mysql-archive-keyring.gpg')
        ->and($migration['target']['rekey'])->toBe([
            ['file' => '/etc/apt/sources.list.d/mysql.list', 'hash' => hash('sha256', VITO_APT_MYSQL_CONFIG_LIST), 'lines' => '2:2 3:3 4:4 5:5'],
            ['file' => '/etc/apt/sources.list.d/extra.sources', 'hash' => hash('sha256', $extra), 'lines' => '1:5'],
        ]);

    SSH::fake(vitoPestFeatureSecurityTestManagedOutput($files));
    $this->post(route('security.repositories.migrate', $this->server), $identity)->assertSessionDoesntHaveErrors();

    SSH::assertExecutedContains("awk -v ranges='2:2 3:3 4:4 5:5' -v key='/usr/share/keyrings/mysql-archive-keyring.gpg' -v deb822=0");
    SSH::assertExecutedContains("elif sudo test -L '/etc/apt/sources.list.d/extra.sources'; then");
    SSH::assertExecutedContains("!= '".hash('sha256', $extra)."' ]; then");
    SSH::assertExecutedContains("sudo cp -a \"\$B/rekey-1\" '/etc/apt/sources.list.d/extra.sources' || RESTORED=0");
    SSH::assertNotExecutedContains('sudo sed -i');
})->with(['mysql-apt-config' => 2, 'mysql-8.4-lts' => 3, 'mysql-tools' => 4]);

test('a source key is not replaced when another entry of that address cannot be edited', function (string $uris, bool $truncated, string $error) {
    Queue::fake();
    $this->server->update(['os' => OperatingSystem::UBUNTU24]);
    vitoPestFeatureSecurityTestSeedRepositories($this->server, vitoPestFeatureSecurityTestManagedOutput([
        '/etc/apt/sources.list.d/mysql.list' => VITO_APT_MYSQL_CONFIG_LIST,
        '/etc/apt/sources.list.d/extra.sources' => "Types: deb\nURIs: {$uris}\nSuites: noble\nComponents: mysql-innovation",
    ], vitoPestFeatureSecurityTestKey('/usr/share/keyrings/mysql-apt-config.gpg', -24)));
    $stored = $this->server->refresh()->feature_data['apt_repositories'];
    $this->server->jsonUpdate('feature_data', 'apt_repositories', [...$stored, 'truncated' => $truncated ? ['/etc/apt/sources.list.d/extra.sources'] : []]);
    $this->actingAs($this->user);

    $this->post(route('security.repositories.migrate.check', $this->server), vitoPestFeatureSecurityTestManagedIdentity('/etc/apt/sources.list.d/mysql.list', 3, 'http://repo.mysql.com/apt/ubuntu/', VITO_APT_MYSQL_CONFIG_LIST))
        ->assertSessionHasErrors(['repository' => $error]);
    Queue::assertNothingPushed();
})->with([
    'two addresses' => ['http://repo.mysql.com/apt/ubuntu https://mirror.example.com/mysql', false, 'Another entry for this address, in /etc/apt/sources.list.d/extra.sources, lists more than one address. Split it into one entry per address, then update the source.'],
    'truncated file' => ['http://repo.mysql.com/apt/ubuntu', true, '/etc/apt/sources.list.d/extra.sources also lists this address and is too large for Vito to read in full, so Vito does not change it. Edit it on the server instead.'],
]);

test('a current source cannot be checked', function () {
    Queue::fake();
    $this->server->update(['os' => OperatingSystem::UBUNTU24]);
    vitoPestFeatureSecurityTestSeedRepositories($this->server, vitoPestFeatureSecurityTestManagedOutput(['/etc/apt/sources.list.d/php.list' => VITO_APT_SURY_LIST]));
    $this->actingAs($this->user);

    $this->post(route('security.repositories.migrate.check', $this->server), vitoPestFeatureSecurityTestManagedIdentity('/etc/apt/sources.list.d/php.list', 1, 'https://packages.sury.org/php/', VITO_APT_SURY_LIST))
        ->assertSessionHasErrors(['repository' => 'This source is already up to date.']);
    Queue::assertNothingPushed();
});

test('a source entry with more than one address cannot be updated', function () {
    Queue::fake();
    $this->server->update(['os' => OperatingSystem::UBUNTU24]);
    $content = "Types: deb\nURIs: https://ppa.launchpadcontent.net/ondrej/php/ubuntu/ https://mirror.example.com/php/\nSuites: noble\nComponents: main";
    vitoPestFeatureSecurityTestSeedRepositories($this->server, vitoPestFeatureSecurityTestManagedOutput(['/etc/apt/sources.list.d/ondrej-ubuntu-php-noble.sources' => $content]));
    $this->actingAs($this->user);

    $this->post(route('security.repositories.migrate.check', $this->server), vitoPestFeatureSecurityTestManagedIdentity('/etc/apt/sources.list.d/ondrej-ubuntu-php-noble.sources', 1, 'https://ppa.launchpadcontent.net/ondrej/php/ubuntu/', $content))
        ->assertSessionHasErrors(['repository' => 'This entry lists more than one address. Split it into one entry per address, then update the source.']);
    Queue::assertNothingPushed();
});

test('a deb822 entry from a repository list saved before address counts were recorded must be refreshed first', function () {
    Queue::fake();
    $this->server->update(['os' => OperatingSystem::UBUNTU24]);
    $content = "Types: deb\nURIs: cdrom:[Ubuntu]/ https://ppa.launchpadcontent.net/ondrej/php/ubuntu/\nSuites: noble\nComponents: main";
    vitoPestFeatureSecurityTestSeedRepositories($this->server, vitoPestFeatureSecurityTestManagedOutput(['/etc/apt/sources.list.d/ondrej-ubuntu-php-noble.sources' => $content]));
    $stored = $this->server->refresh()->feature_data['apt_repositories'];
    $this->server->jsonUpdate('feature_data', 'apt_repositories', [...$stored, 'repositories' => array_map(fn (array $row): array => Arr::except($row, 'uri_count'), $stored['repositories'])]);
    $this->actingAs($this->user);

    $this->post(route('security.repositories.migrate.check', $this->server), vitoPestFeatureSecurityTestManagedIdentity('/etc/apt/sources.list.d/ondrej-ubuntu-php-noble.sources', 1, 'https://ppa.launchpadcontent.net/ondrej/php/ubuntu/', $content))
        ->assertSessionHasErrors(['repository' => 'The repository list is out of date. Run Check for updates, then try again.']);
    Queue::assertNothingPushed();
});

test('a source entry with a cdrom address or source packages cannot be updated', function (string $uris, string $types, string $error) {
    Queue::fake();
    $this->server->update(['os' => OperatingSystem::UBUNTU24]);
    $content = "Types: {$types}\nURIs: {$uris}\nSuites: noble\nComponents: main";
    vitoPestFeatureSecurityTestSeedRepositories($this->server, vitoPestFeatureSecurityTestManagedOutput(['/etc/apt/sources.list.d/ondrej-ubuntu-php-noble.sources' => $content]));
    $this->actingAs($this->user);

    $this->post(route('security.repositories.migrate.check', $this->server), vitoPestFeatureSecurityTestManagedIdentity('/etc/apt/sources.list.d/ondrej-ubuntu-php-noble.sources', 1, 'https://ppa.launchpadcontent.net/ondrej/php/ubuntu/', $content))
        ->assertSessionHasErrors(['repository' => $error]);
    Queue::assertNothingPushed();
})->with([
    'cdrom' => ['cdrom:[Ubuntu]/ https://ppa.launchpadcontent.net/ondrej/php/ubuntu/', 'deb', 'This entry lists more than one address. Split it into one entry per address, then update the source.'],
    'deb-src' => ['https://ppa.launchpadcontent.net/ondrej/php/ubuntu/', 'deb deb-src', 'This entry also provides source packages (deb-src), which Vito would remove. Move deb-src to its own entry, then update the source.'],
]);

test('applying a source update needs the target and packages the check recorded', function () {
    Queue::fake();
    $this->server->update(['os' => OperatingSystem::UBUNTU24]);
    vitoPestFeatureSecurityTestSeedRepositories($this->server, vitoPestFeatureSecurityTestManagedOutput());
    $identity = vitoPestFeatureSecurityTestManagedIdentity('/etc/apt/sources.list.d/ondrej-ubuntu-php-noble.list', 1, 'https://ppa.launchpadcontent.net/ondrej/php/ubuntu/', VITO_APT_ONDREJ_LIST);
    vitoPestFeatureSecurityTestSeedMigration($this->server, $identity, ['packages' => [['name' => 'php8.3-cli', 'installed' => '8.3.1-1', 'available' => '8.3.2-1', 'status' => 'newer']]]);
    $migration = $this->server->refresh()->feature_data['apt_repositories']['migration'];
    $this->server->jsonUpdate('feature_data', 'apt_repositories', [...$this->server->feature_data['apt_repositories'], 'migration' => Arr::except($migration, ['target', 'target_hash'])]);
    $this->actingAs($this->user);

    $this->post(route('security.repositories.migrate', $this->server), $identity)->assertSessionHasErrors(['repository' => 'Run the check again.']);
    Queue::assertNothingPushed();

    vitoPestFeatureSecurityTestSeedMigration($this->server, $identity, ['packages' => [['name' => 'php8.3-cli', 'installed' => '8.3.1-1', 'available' => '8.3.2-1', 'status' => 'newer']]]);
    $migration = $this->server->refresh()->feature_data['apt_repositories']['migration'];
    $this->server->jsonUpdate('feature_data', 'apt_repositories', [...$this->server->feature_data['apt_repositories'], 'migration' => [...$migration, 'target' => array_reverse($migration['target'], true)]]);
    $this->post(route('security.repositories.migrate', $this->server), $identity)->assertSessionDoesntHaveErrors();

    Queue::assertPushed(ManageAptRepositoriesJob::class, fn (ManageAptRepositoriesJob $job): bool => (fn (): array => $this->payload)->call($job)['packages'] === [['name' => 'php8.3-cli', 'installed' => '8.3.1-1', 'available' => '8.3.2-1', 'status' => 'newer']]);
});

test('a repository change waits while an update run holds the server', function () {
    SSH::fake();
    $repository = AptRepositories::parse(VITO_APT_REPOSITORIES_OUTPUT)['repositories'][0];
    $runLock = $this->server->updateRunLock();
    $runLock->get();

    $job = (new ManageAptRepositoriesJob($this->server, 'toggle', ['repository' => $repository, 'hash' => VITO_APT_SOURCES_LIST_HASH, 'enabled' => false]))->withFakeQueueInteractions();
    $job->handle();

    $job->assertReleased(30);
    expect(SSH::getExecutedCommands())->toBe([]);
    $runLock->release();
});

test('service installers and uninstallers leave apt sources alone while a failed restore is unresolved', function () {
    $this->server->update(['os' => OperatingSystem::UBUNTU24]);
    vitoPestFeatureSecurityTestSeedRestoreNeeded($this->server);
    $this->server->refresh();

    expect(fn () => AptSources::view($this->server, 'mysql', '8.4'))->toThrow(SSHCommandError::class, AptSources::RESTORE_HELD);

    SSH::fake();
    (new Mise($this->server))->ensureInstalled('2026.4.27');
    $mise = (string) SSH::getExecutedCommands()[0];
    expect(strpos($mise, 'exit 0'))->toBeLessThan(strpos($mise, AptSources::RESTORE_HELD))
        ->and($mise)->not->toContain('sudo apt update')
        ->and($mise)->not->toContain('dpkg --compare-versions');

    $nodejs = $this->server->services()->where('type', 'nodejs')->first() ?? Service::factory()->create(['server_id' => $this->server->id, 'type' => 'nodejs', 'name' => 'nodejs', 'version' => '22']);
    SSH::fake();

    expect(fn () => $nodejs->handler()->uninstall())->toThrow(ValidationException::class, AptSources::RESTORE_HELD);
    expect(SSH::getExecutedCommands())->toBe([]);
});

test('a failed restore reported by the script is recorded even when the lock stays busy', function () {
    Event::fake([SocketEvent::class]);
    $this->server->update(['os' => OperatingSystem::UBUNTU24]);
    vitoPestFeatureSecurityTestSeedRepositories($this->server, vitoPestFeatureSecurityTestManagedOutput());
    $identity = vitoPestFeatureSecurityTestManagedIdentity('/etc/apt/sources.list.d/ondrej-ubuntu-php-noble.list', 1, 'https://ppa.launchpadcontent.net/ondrej/php/ubuntu/', VITO_APT_ONDREJ_LIST);
    vitoPestFeatureSecurityTestSeedMigration($this->server, $identity);
    $log = ServerLog::log($this->server, 'apt-source-migrate', "VITO_APT_RESTORE_FAILED\nVITO_APT_MSG|Backups are kept in /var/backups/vito-apt-abc123.\n");
    $lock = Mockery::mock(Lock::class);
    $lock->shouldReceive('block')->andThrow(new LockTimeoutException);
    Cache::shouldReceive('lock')->andReturn($lock);

    (new ManageAptRepositoriesJob($this->server, 'migrate'))->failed(new SSHCommandError('SSH command failed with an error', log: $log));

    $stored = $this->server->refresh()->feature_data['apt_repositories'];
    expect($stored['migration']['outcome'])->toBe('restore_failed')
        ->and($stored['status'])->toBe(SecurityControlStatus::FAILED->value);
});

test('a ppa row next to a current sury row is refused', function () {
    Bus::fake();
    $this->server->update(['os' => OperatingSystem::UBUNTU24]);
    vitoPestFeatureSecurityTestSeedRepositories($this->server, vitoPestFeatureSecurityTestManagedOutput());
    $identity = vitoPestFeatureSecurityTestManagedIdentity('/etc/apt/sources.list.d/ondrej-ubuntu-php-noble.list', 1, 'https://ppa.launchpadcontent.net/ondrej/php/ubuntu/', VITO_APT_ONDREJ_LIST);
    vitoPestFeatureSecurityTestSeedMigration($this->server, $identity);
    $this->server->refresh();
    $migration = $this->server->feature_data['apt_repositories']['migration'];
    vitoPestFeatureSecurityTestSeedRepositories($this->server, vitoPestFeatureSecurityTestManagedOutput(['/etc/apt/sources.list.d/php.list' => VITO_APT_SURY_LIST]));
    $this->server->refresh()->jsonUpdate('feature_data', 'apt_repositories', [...$this->server->feature_data['apt_repositories'], 'migration' => $migration]);
    $this->actingAs($this->user);
    $message = 'This server already uses https://packages.sury.org/php/; remove the https://ppa.launchpadcontent.net/ondrej/php/ubuntu/ entry instead.';

    $this->post(route('security.repositories.migrate.check', $this->server), $identity)->assertSessionHasErrors(['repository' => $message]);
    $this->post(route('security.repositories.migrate', $this->server), $identity)->assertSessionHasErrors(['repository' => $message]);

    Bus::assertNotDispatched(ManageAptRepositoriesJob::class);
});

test('a version-bearing source with an unrecognised version cannot be checked', function () {
    Queue::fake();
    $content = 'deb [signed-by=/usr/share/keyrings/nodesource.gpg] https://deb.nodesource.com/node_lts.x nodistro main';
    vitoPestFeatureSecurityTestSeedRepositories($this->server, vitoPestFeatureSecurityTestManagedOutput(['/etc/apt/sources.list.d/nodesource.list' => $content]));
    $this->actingAs($this->user);

    $this->post(route('security.repositories.migrate.check', $this->server), vitoPestFeatureSecurityTestManagedIdentity('/etc/apt/sources.list.d/nodesource.list', 1, 'https://deb.nodesource.com/node_lts.x', $content))
        ->assertSessionHasErrors(['repository' => "Vito can't tell which version this source is for."]);
    Queue::assertNothingPushed();
});

test('a stale check relists and stops', function () {
    Queue::fake([CheckForUpdatesJob::class]);
    $this->server->update(['os' => OperatingSystem::UBUNTU24]);
    SSH::fake("VITO_STALE\n".vitoPestFeatureSecurityTestManagedOutput());
    vitoPestFeatureSecurityTestSeedRepositories($this->server, vitoPestFeatureSecurityTestManagedOutput());
    $this->actingAs($this->user);

    $this->post(route('security.repositories.migrate.check', $this->server), vitoPestFeatureSecurityTestManagedIdentity('/etc/apt/sources.list.d/ondrej-ubuntu-php-noble.list', 1, 'https://ppa.launchpadcontent.net/ondrej/php/ubuntu/', VITO_APT_ONDREJ_LIST))
        ->assertSessionDoesntHaveErrors();

    $stored = $this->server->refresh()->feature_data['apt_repositories'];
    expect($stored['error'])->toBe(AptRepositories::STALE_MESSAGE)
        ->and($stored['keep_error'])->toBeTrue()
        ->and($stored)->not->toHaveKey('migration');
    Queue::assertPushed(CheckForUpdatesJob::class);
});

test('apply requires a ready check for the same listing', function (?array $overrides) {
    Queue::fake();
    $this->server->update(['os' => OperatingSystem::UBUNTU24]);
    vitoPestFeatureSecurityTestSeedRepositories($this->server, vitoPestFeatureSecurityTestManagedOutput());
    $identity = vitoPestFeatureSecurityTestManagedIdentity('/etc/apt/sources.list.d/ondrej-ubuntu-php-noble.list', 1, 'https://ppa.launchpadcontent.net/ondrej/php/ubuntu/', VITO_APT_ONDREJ_LIST);
    if ($overrides !== null) {
        vitoPestFeatureSecurityTestSeedMigration($this->server, $identity, $overrides);
    }
    $this->actingAs($this->user);

    $this->post(route('security.repositories.migrate', $this->server), $identity)->assertSessionHasErrors(['repository' => 'Run the check again.']);
    Queue::assertNothingPushed();
})->with([
    'no check' => [null],
    'blocked' => [['result' => 'blocked']],
    'listing changed' => [['hash' => str_repeat('f', 64)]],
]);

test('apply a source update', function () {
    Queue::fake([CheckForUpdatesJob::class]);
    $this->server->update(['os' => OperatingSystem::UBUNTU24]);
    SSH::fake(vitoPestFeatureSecurityTestManagedOutput(['/etc/apt/sources.list.d/php.list' => VITO_APT_SURY_LIST]));
    vitoPestFeatureSecurityTestSeedRepositories($this->server, vitoPestFeatureSecurityTestManagedOutput());
    $identity = vitoPestFeatureSecurityTestManagedIdentity('/etc/apt/sources.list.d/ondrej-ubuntu-php-noble.list', 1, 'https://ppa.launchpadcontent.net/ondrej/php/ubuntu/', VITO_APT_ONDREJ_LIST);
    vitoPestFeatureSecurityTestSeedMigration($this->server, $identity);
    $this->actingAs($this->user);

    $this->post(route('security.repositories.migrate', $this->server), $identity)->assertSessionDoesntHaveErrors();
    SSH::assertExecutedContains("elif sudo test -L '/etc/apt/sources.list.d/php.list'; then");

    SSH::assertExecutedContains("sudo sed -i '1,1d' '/etc/apt/sources.list.d/ondrej-ubuntu-php-noble.list'");
    SSH::assertExecutedContains("sudo tee -a '/etc/apt/sources.list.d/php.list'");
    SSH::assertExecutedContains("|| sudo test -e '/etc/apt/sources.list.d/php.list'; then");
    $stored = $this->server->refresh()->feature_data['apt_repositories'];
    expect($stored)->not->toHaveKey('migration')
        ->and($stored['status'])->toBe(SecurityControlStatus::READY->value)
        ->and($stored['error'])->toBeNull()
        ->and($stored['repositories'])->toHaveCount(6);
    Queue::assertPushed(CheckForUpdatesJob::class);
});

test('migration deletes only the selected entry', function () {
    Queue::fake([CheckForUpdatesJob::class]);
    $this->server->update(['os' => OperatingSystem::UBUNTU24]);
    SSH::fake(vitoPestFeatureSecurityTestManagedOutput());
    vitoPestFeatureSecurityTestSeedRepositories($this->server, vitoPestFeatureSecurityTestManagedOutput());
    $identity = vitoPestFeatureSecurityTestManagedIdentity('/etc/apt/sources.list.d/ondrej-ubuntu-php-noble.list', 1, 'https://ppa.launchpadcontent.net/ondrej/php/ubuntu/', VITO_APT_ONDREJ_LIST);
    vitoPestFeatureSecurityTestSeedMigration($this->server, $identity);
    $this->actingAs($this->user);

    $this->post(route('security.repositories.migrate', $this->server), $identity)->assertSessionDoesntHaveErrors();

    $script = (string) SSH::getExecutedCommands()[0];
    expect(substr_count($script, "sudo sed -i '"))->toBe(1)
        ->and($script)->toContain("sudo sed -i '1,1d' '/etc/apt/sources.list.d/ondrej-ubuntu-php-noble.list'")
        ->and($script)->toContain("if ! sudo grep -qE '^[[:space:]]*#?[[:space:]]*deb(-src)?[[:space:]]' '/etc/apt/sources.list.d/ondrej-ubuntu-php-noble.list'; then sudo rm -f");
});

test('a same-file source update appends instead of overwriting', function () {
    Queue::fake([CheckForUpdatesJob::class]);
    $this->server->update(['os' => OperatingSystem::UBUNTU24]);
    $content = "# Managed by hand\ndeb [signed-by=/usr/share/keyrings/sury-php-archive-keyring.gpg] https://packages.sury.org/php/ jammy main";
    SSH::fake(VITO_APT_DRY_READY);
    vitoPestFeatureSecurityTestSeedRepositories($this->server, vitoPestFeatureSecurityTestManagedOutput(['/etc/apt/sources.list.d/php.list' => $content]));
    $identity = vitoPestFeatureSecurityTestManagedIdentity('/etc/apt/sources.list.d/php.list', 2, 'https://packages.sury.org/php/', $content);
    $this->actingAs($this->user);

    $this->post(route('security.repositories.migrate.check', $this->server), $identity)->assertSessionDoesntHaveErrors();
    $this->post(route('security.repositories.migrate', $this->server), $identity)->assertSessionDoesntHaveErrors();

    $script = (string) SSH::getExecutedCommands()[1];
    expect($script)->toContain("sudo sed -i '2,2d' '/etc/apt/sources.list.d/php.list'")
        ->and($script)->toContain("'https://packages.sury.org/php/' 'noble' 'main' | sudo tee -a '/etc/apt/sources.list.d/php.list'")
        ->and($script)->toContain('[ "$(sudo sha256sum \'/etc/apt/sources.list.d/php.list\' 2>/dev/null | cut -d\' \' -f1)" != \''.hash('sha256', $content).'\' ]')
        ->and($script)->not->toContain("| sudo tee '/etc/apt/sources.list.d/php.list'");
});

test('a failed source update is rolled back and reported', function () {
    Notification::fake();
    $this->server->update(['os' => OperatingSystem::UBUNTU24]);
    SSH::fake(VITO_UPDATES_OUTPUT."\nVITO_APT_MSG|Err:5 https://packages.sury.org/php noble InRelease\nVITO_APT_ROLLED_BACK\n".vitoPestFeatureSecurityTestManagedOutput());
    vitoPestFeatureSecurityTestSeedRepositories($this->server, vitoPestFeatureSecurityTestManagedOutput());
    $identity = vitoPestFeatureSecurityTestManagedIdentity('/etc/apt/sources.list.d/ondrej-ubuntu-php-noble.list', 1, 'https://ppa.launchpadcontent.net/ondrej/php/ubuntu/', VITO_APT_ONDREJ_LIST);
    vitoPestFeatureSecurityTestSeedMigration($this->server, $identity);
    $this->actingAs($this->user);

    $this->post(route('security.repositories.migrate', $this->server), $identity)->assertSessionDoesntHaveErrors();

    $message = 'The source update failed, so the previous source was restored: Err:5 https://packages.sury.org/php noble InRelease';
    expect(SSH::getExecutedCommands())->toHaveCount(2);
    $this->get(route('security.repositories', $this->server))
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('migration.outcome', 'rolled_back')
            ->where('migration.message', $message)
            ->where('migration.result', 'blocked'));
    $this->post(route('security.repositories.migrate', $this->server), $identity)->assertSessionHasErrors(['repository' => 'Run the check again.']);
});

test('a source update keeps the backups when the restore fails', function () {
    Queue::fake([CheckForUpdatesJob::class]);
    $this->server->update(['os' => OperatingSystem::UBUNTU24]);
    SSH::fake("VITO_APT_MSG|Err:5 https://packages.sury.org/php noble InRelease\nVITO_APT_RESTORE_FAILED\nVITO_APT_MSG|Vito could not restore the original apt files. Backups are kept in /var/backups/vito-apt-abc123.\n".vitoPestFeatureSecurityTestManagedOutput());
    vitoPestFeatureSecurityTestSeedRepositories($this->server, vitoPestFeatureSecurityTestManagedOutput());
    $identity = vitoPestFeatureSecurityTestManagedIdentity('/etc/apt/sources.list.d/ondrej-ubuntu-php-noble.list', 1, 'https://ppa.launchpadcontent.net/ondrej/php/ubuntu/', VITO_APT_ONDREJ_LIST);
    vitoPestFeatureSecurityTestSeedMigration($this->server, $identity);
    $this->actingAs($this->user);

    $this->post(route('security.repositories.migrate', $this->server), $identity)->assertSessionDoesntHaveErrors();

    $script = (string) SSH::getExecutedCommands()[0];
    expect($script)->toContain('sudo cp -a "$B/source" \'/etc/apt/sources.list.d/ondrej-ubuntu-php-noble.list\' || RESTORED=0')
        ->and($script)->toContain('[ "$RESTORED" != 1 ] || sudo rm -rf "$B"')
        ->and($script)->toContain('! sudo test -s \'/etc/apt/sources.list.d/php.list\' || [ -z "$(sudo tail -c1 \'/etc/apt/sources.list.d/php.list\')" ] || echo | sudo tee -a \'/etc/apt/sources.list.d/php.list\' > /dev/null')
        ->and($script)->toContain("grep -E '^(E:|Error:)' | grep -F '/etc/apt/sources.list.d/php.list'")
        ->and($script)->toContain('Malformed entry|The list of sources could not be read|Conflicting values set for option|Type .* is not known')
        ->and($script)->not->toContain("grep -vF 'packages.sury.org/php'")
        ->and($script)->toContain("grep -E '^(Hit|Get):' | grep -qF 'packages.sury.org/php'");
    $stored = $this->server->refresh()->feature_data['apt_repositories'];
    expect($stored['status'])->toBe(SecurityControlStatus::FAILED->value)
        ->and($stored['error'])->toBe('The source update failed and the previous source could not be restored: Vito could not restore the original apt files. Backups are kept in /var/backups/vito-apt-abc123.')
        ->and($stored['migration'])->toMatchArray(['outcome' => 'restore_failed', 'result' => 'blocked', 'message' => $stored['error']]);
});

test('a failed restore stays visible through later update checks until dismissed', function () {
    Notification::fake();
    $this->server->update(['os' => OperatingSystem::UBUNTU24]);
    SSH::fake(VITO_UPDATES_OUTPUT."\nVITO_APT_RESTORE_FAILED\nVITO_APT_MSG|Vito could not restore the original apt files. Backups are kept in /var/backups/vito-apt-abc123.\n".vitoPestFeatureSecurityTestManagedOutput());
    vitoPestFeatureSecurityTestSeedRepositories($this->server, vitoPestFeatureSecurityTestManagedOutput());
    $identity = vitoPestFeatureSecurityTestManagedIdentity('/etc/apt/sources.list.d/ondrej-ubuntu-php-noble.list', 1, 'https://ppa.launchpadcontent.net/ondrej/php/ubuntu/', VITO_APT_ONDREJ_LIST);
    vitoPestFeatureSecurityTestSeedMigration($this->server, $identity);
    $this->actingAs($this->user);

    $this->post(route('security.repositories.migrate', $this->server), $identity)->assertSessionDoesntHaveErrors();

    $this->server->refresh()->checkForUpdates();

    expect(SSH::getExecutedCommands())->toHaveCount(3);
    $this->get(route('security.repositories', $this->server))
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('migration.outcome', 'restore_failed')
            ->where('migration.message', 'The source update failed and the previous source could not be restored: Vito could not restore the original apt files. Backups are kept in /var/backups/vito-apt-abc123.'));

    $this->delete(route('security.repositories.migration.destroy', $this->server))->assertSessionDoesntHaveErrors();

    $this->get(route('security.repositories', $this->server))
        ->assertInertia(fn (AssertableInertia $page) => $page->where('migration', null));
});

test('a migration that fails over ssh keeps its message on the check', function () {
    Notification::fake();
    $this->server->update(['os' => OperatingSystem::UBUNTU24]);
    SSH::fake(VITO_UPDATES_OUTPUT."\n".vitoPestFeatureSecurityTestManagedOutput());
    vitoPestFeatureSecurityTestSeedRepositories($this->server, vitoPestFeatureSecurityTestManagedOutput());
    $identity = vitoPestFeatureSecurityTestManagedIdentity('/etc/apt/sources.list.d/ondrej-ubuntu-php-noble.list', 1, 'https://ppa.launchpadcontent.net/ondrej/php/ubuntu/', VITO_APT_ONDREJ_LIST);
    vitoPestFeatureSecurityTestSeedMigration($this->server, $identity);
    $this->actingAs($this->user);

    (new ManageAptRepositoriesJob($this->server, 'migrate'))->failed(new SSHCommandError('apt is busy'));
    $this->server->refresh()->checkForUpdates();

    $this->get(route('security.repositories', $this->server))
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('migration.outcome', 'failed')
            ->where('migration.result', 'blocked')
            ->has('migration.message'));
});

test('a migration that exits early records what the trap did', function (string $marker, string $outcome, string $error) {
    Queue::fake([CheckForUpdatesJob::class]);
    $this->server->update(['os' => OperatingSystem::UBUNTU24]);
    vitoPestFeatureSecurityTestSeedRepositories($this->server, vitoPestFeatureSecurityTestManagedOutput());
    $identity = vitoPestFeatureSecurityTestManagedIdentity('/etc/apt/sources.list.d/ondrej-ubuntu-php-noble.list', 1, 'https://ppa.launchpadcontent.net/ondrej/php/ubuntu/', VITO_APT_ONDREJ_LIST);
    vitoPestFeatureSecurityTestSeedMigration($this->server, $identity);
    $log = ServerLog::log($this->server, "apt-source-migrate-{$outcome}", "VITO_SSH_ERROR: apt is busy\n{$marker}");

    (new ManageAptRepositoriesJob($this->server, 'migrate'))->failed(new SSHCommandError('SSH command failed with an error', log: $log));

    expect($this->server->refresh()->feature_data['apt_repositories']['migration'])->toMatchArray(['outcome' => $outcome, 'message' => $error, 'result' => 'blocked']);
})->with([
    'rolled back' => ["VITO_APT_ROLLED_BACK\n", 'rolled_back', 'The source update failed, so the previous source was restored: Repository operation failed. See the server logs for details.'],
    'restore failed' => ["VITO_APT_RESTORE_FAILED\nVITO_APT_MSG|Vito could not restore the original apt files. Backups are kept in /var/backups/vito-apt-abc123.\n", 'restore_failed', 'The source update failed and the previous source could not be restored: Vito could not restore the original apt files. Backups are kept in /var/backups/vito-apt-abc123.'],
    'no trap output' => ['', 'failed', 'Repository operation failed. See the server logs for details.'],
]);

test('a migration whose result could not be saved records no outcome', function () {
    Queue::fake([CheckForUpdatesJob::class]);
    $this->server->update(['os' => OperatingSystem::UBUNTU24]);
    vitoPestFeatureSecurityTestSeedRepositories($this->server, vitoPestFeatureSecurityTestManagedOutput());
    $identity = vitoPestFeatureSecurityTestManagedIdentity('/etc/apt/sources.list.d/ondrej-ubuntu-php-noble.list', 1, 'https://ppa.launchpadcontent.net/ondrej/php/ubuntu/', VITO_APT_ONDREJ_LIST);
    vitoPestFeatureSecurityTestSeedMigration($this->server, $identity);

    (new ManageAptRepositoriesJob($this->server, 'migrate'))->failed(new RuntimeException('Could not save the repository list. Run a check to refresh it.', previous: new LockTimeoutException));

    expect($this->server->refresh()->feature_data['apt_repositories']['migration'])->not->toHaveKey('outcome')
        ->and($this->server->feature_data['apt_repositories']['migration']['result'])->toBe('ready');
});

test('an update check drops a migration whose source is gone but keeps a failed restore', function (?string $outcome, bool $kept) {
    Notification::fake();
    $this->server->update(['os' => OperatingSystem::UBUNTU24]);
    vitoPestFeatureSecurityTestSeedRepositories($this->server, vitoPestFeatureSecurityTestManagedOutput());
    $identity = vitoPestFeatureSecurityTestManagedIdentity('/etc/apt/sources.list.d/ondrej-ubuntu-php-noble.list', 1, 'https://ppa.launchpadcontent.net/ondrej/php/ubuntu/', VITO_APT_ONDREJ_LIST);
    vitoPestFeatureSecurityTestSeedMigration($this->server, $identity, $outcome !== null ? ['outcome' => $outcome, 'message' => 'm', 'result' => 'blocked'] : []);
    SSH::fake(VITO_UPDATES_OUTPUT."\n".vitoPestFeatureSecurityTestManagedOutput(['/etc/apt/sources.list.d/ondrej-ubuntu-php-noble.list' => '# removed']));

    $this->server->refresh()->checkForUpdates();

    expect(array_key_exists('migration', $this->server->refresh()->feature_data['apt_repositories']))->toBe($kept);
})->with([
    'check' => [null, false],
    'rolled back' => ['rolled_back', false],
    'restore failed' => ['restore_failed', true],
]);

test('a failed restore without a stored check keeps its failure through later update checks', function () {
    Notification::fake();
    $this->server->update(['os' => OperatingSystem::UBUNTU24]);
    vitoPestFeatureSecurityTestSeedRepositories($this->server, vitoPestFeatureSecurityTestManagedOutput());
    $stored = $this->server->refresh()->feature_data['apt_repositories'];
    $repository = collect($stored['repositories'])->firstWhere('file', '/etc/apt/sources.list.d/ondrej-ubuntu-php-noble.list');
    SSH::fake(VITO_UPDATES_OUTPUT."\nVITO_APT_RESTORE_FAILED\nVITO_APT_MSG|Vito could not restore the original apt files. Backups are kept in /var/backups/vito-apt-abc123.\n".vitoPestFeatureSecurityTestManagedOutput());
    $this->actingAs($this->user);

    (new ManageAptRepositoriesJob($this->server, 'migrate', [
        'repository' => $repository,
        'hash' => $stored['files'][$repository['file']],
        'target' => AptSources::render('php-sury', OperatingSystem::UBUNTU24),
        'target_hash' => null,
    ]))->handle();
    $this->server->refresh()->checkForUpdates();

    $error = 'The source update failed and the previous source could not be restored: Vito could not restore the original apt files. Backups are kept in /var/backups/vito-apt-abc123.';
    expect(SSH::getExecutedCommands())->toHaveCount(3);
    $this->get(route('security.repositories', $this->server))
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('status', SecurityControlStatus::FAILED->getText())
            ->where('error', $error)
            ->where('migration.outcome', 'restore_failed')
            ->where('migration.message', $error)
            ->where('migration.to', 'https://packages.sury.org/php/'));
});

function vitoPestFeatureSecurityTestSeedRestoreNeeded(Server $server): string
{
    $message = 'The source update failed and the previous source could not be restored: Vito could not restore the original apt files. Backups are kept in /var/backups/vito-apt-abc123.';
    vitoPestFeatureSecurityTestSeedRepositories($server, vitoPestFeatureSecurityTestManagedOutput());
    $identity = vitoPestFeatureSecurityTestManagedIdentity('/etc/apt/sources.list.d/ondrej-ubuntu-php-noble.list', 1, 'https://ppa.launchpadcontent.net/ondrej/php/ubuntu/', VITO_APT_ONDREJ_LIST);
    vitoPestFeatureSecurityTestSeedMigration($server, $identity, ['outcome' => 'restore_failed', 'message' => $message, 'result' => 'blocked']);

    return $message;
}

test('an update check keeps the restore-needed failure', function () {
    Notification::fake();
    $this->server->update(['os' => OperatingSystem::UBUNTU24]);
    $message = vitoPestFeatureSecurityTestSeedRestoreNeeded($this->server);
    SSH::fake(VITO_UPDATES_OUTPUT."\n".vitoPestFeatureSecurityTestManagedOutput());

    $this->server->refresh()->checkForUpdates();

    $stored = $this->server->refresh()->feature_data['apt_repositories'];
    expect($stored['status'])->toBe(SecurityControlStatus::FAILED->value)
        ->and($stored['error'])->toBe($message)
        ->and($stored['migration']['outcome'])->toBe('restore_failed');
});

test('operations are refused while a restore is needed', function (string $route, array $input) {
    Queue::fake();
    SSH::fake();
    $this->server->update(['os' => OperatingSystem::UBUNTU24]);
    vitoPestFeatureSecurityTestSeedRestoreNeeded($this->server);
    $this->actingAs($this->user);
    $identity = vitoPestFeatureSecurityTestManagedIdentity('/etc/apt/sources.list.d/ondrej-ubuntu-php-noble.list', 1, 'https://ppa.launchpadcontent.net/ondrej/php/ubuntu/', VITO_APT_ONDREJ_LIST);

    $this->post(route($route, $this->server), [...$identity, ...$input])
        ->assertSessionHasErrors(['repository' => 'Restore the files from the backup, then dismiss the failed update before changing repositories.']);

    Queue::assertNothingPushed();
    expect(SSH::getExecutedCommands())->toBe([])
        ->and($this->server->refresh()->feature_data['apt_repositories']['migration']['outcome'])->toBe('restore_failed');
})->with([
    'toggle' => ['security.repositories.toggle', ['enabled' => false]],
    'add' => ['security.repositories.store', ['type' => 'repository', 'name' => 'other', 'uri' => 'https://apt.other.test/debian', 'suites' => ['stable'], 'components' => ['main']]],
    'add ppa' => ['security.repositories.store', ['type' => 'ppa', 'ppa' => 'ppa:ondrej/nginx']],
    'remove' => ['security.repositories.remove', []],
    'refresh key' => ['security.repositories.refresh-key', []],
    'check' => ['security.repositories.migrate.check', []],
    'apply' => ['security.repositories.migrate', []],
]);

test('dismissing a failed restore clears the failure and checks again', function () {
    Notification::fake();
    $this->server->update(['os' => OperatingSystem::UBUNTU24]);
    vitoPestFeatureSecurityTestSeedRestoreNeeded($this->server);
    SSH::fake(VITO_UPDATES_OUTPUT."\n".vitoPestFeatureSecurityTestManagedOutput());
    $this->actingAs($this->user);

    $this->delete(route('security.repositories.migration.destroy', $this->server))->assertSessionDoesntHaveErrors();

    expect(SSH::getExecutedCommands())->toHaveCount(1);
    $stored = $this->server->refresh()->feature_data['apt_repositories'];
    expect($stored)->not->toHaveKey('migration')
        ->and($stored['status'])->toBe(SecurityControlStatus::READY->value)
        ->and($stored['error'])->toBeNull();
});

test('a failed restore is recorded even when saving the result times out', function () {
    Queue::fake([CheckForUpdatesJob::class]);
    Event::fake([SocketEvent::class]);
    $this->server->update(['os' => OperatingSystem::UBUNTU24]);
    vitoPestFeatureSecurityTestSeedRepositories($this->server, vitoPestFeatureSecurityTestManagedOutput());
    $stored = $this->server->refresh()->feature_data['apt_repositories'];
    $repository = collect($stored['repositories'])->firstWhere('file', '/etc/apt/sources.list.d/ondrej-ubuntu-php-noble.list');
    SSH::fake("VITO_APT_RESTORE_FAILED\nVITO_APT_MSG|Vito could not restore the original apt files. Backups are kept in /var/backups/vito-apt-abc123.\n".vitoPestFeatureSecurityTestManagedOutput());
    $uniqueLock = Mockery::mock(Lock::class);
    $uniqueLock->shouldReceive('get')->andReturn(true);
    $uniqueLock->shouldReceive('release')->andReturn(true);
    $attempts = 0;
    $stateLock = Mockery::mock(Lock::class);
    $stateLock->shouldReceive('block')->andReturnUsing(function () use (&$attempts): never {
        $attempts++;

        throw new LockTimeoutException;
    });
    Cache::shouldReceive('lock')->andReturnUsing(fn (string $key) => str_starts_with($key, 'unique-queue:') || str_ends_with($key, ':update-run') ? $uniqueLock : $stateLock);

    $job = (new ManageAptRepositoriesJob($this->server, 'migrate', [
        'repository' => $repository,
        'hash' => $stored['files'][$repository['file']],
        'target' => AptSources::render('php-sury', OperatingSystem::UBUNTU24),
        'target_hash' => null,
    ]))->withFakeQueueInteractions();
    $job->handle();
    $job->assertFailedWith(RuntimeException::class);
    unserialize(serialize(new ManageAptRepositoriesJob($this->server, 'migrate')))->failed(new RuntimeException('Could not save the repository list. Run a check to refresh it.', previous: new LockTimeoutException));
    expect($attempts)->toBe(13);

    $error = 'The source update failed and the previous source could not be restored: Vito could not restore the original apt files. Backups are kept in /var/backups/vito-apt-abc123.';
    $stored = $this->server->refresh()->feature_data['apt_repositories'];
    expect($stored['migration'])->toMatchArray(['outcome' => 'restore_failed', 'message' => $error, 'to' => 'https://packages.sury.org/php/'])
        ->and($stored['status'])->toBe(SecurityControlStatus::FAILED->value)
        ->and($stored['error'])->toBe($error);
});

test('the live codename picks the migration suite', function () {
    Queue::fake([CheckForUpdatesJob::class]);
    $this->server->update(['os' => OperatingSystem::UBUNTU24]);
    $content = 'deb https://ppa.launchpadcontent.net/ondrej/php/ubuntu/ resolute main';
    SSH::fake(VITO_APT_DRY_READY);
    vitoPestFeatureSecurityTestSeedRepositories($this->server, "VITO_OS_CODENAME|resolute\n".vitoPestFeatureSecurityTestManagedOutput(['/etc/apt/sources.list.d/ondrej-ubuntu-php-noble.list' => $content]));
    $this->actingAs($this->user);

    $this->post(route('security.repositories.migrate.check', $this->server), vitoPestFeatureSecurityTestManagedIdentity('/etc/apt/sources.list.d/ondrej-ubuntu-php-noble.list', 1, 'https://ppa.launchpadcontent.net/ondrej/php/ubuntu/', $content))
        ->assertSessionDoesntHaveErrors();

    SSH::assertExecutedContains("'https://packages.sury.org/php/' 'resolute' 'main'");
    SSH::assertNotExecutedContains("'https://packages.sury.org/php/' 'noble' 'main'");
});

test('a legacy http nodesource source can be checked', function () {
    Queue::fake([CheckForUpdatesJob::class]);
    $this->server->update(['os' => OperatingSystem::UBUNTU24]);
    $content = 'deb [signed-by=/usr/share/keyrings/nodesource.gpg] http://deb.nodesource.com/node_22.x nodistro main';
    SSH::fake(VITO_APT_DRY_READY);
    vitoPestFeatureSecurityTestSeedRepositories($this->server, vitoPestFeatureSecurityTestManagedOutput(['/etc/apt/sources.list.d/nodesource.list' => $content]));
    $this->actingAs($this->user);

    $this->post(route('security.repositories.migrate.check', $this->server), vitoPestFeatureSecurityTestManagedIdentity('/etc/apt/sources.list.d/nodesource.list', 1, 'http://deb.nodesource.com/node_22.x', $content))
        ->assertSessionDoesntHaveErrors();

    SSH::assertExecutedContains("'https://deb.nodesource.com/node_22.x' 'nodistro' 'main'");
    expect($this->server->refresh()->feature_data['apt_repositories']['migration'])->toMatchArray(['to' => 'https://deb.nodesource.com/node_22.x']);
});

test('a stale source update reports the stale message', function () {
    Queue::fake([CheckForUpdatesJob::class]);
    $this->server->update(['os' => OperatingSystem::UBUNTU24]);
    SSH::fake("VITO_STALE\n".vitoPestFeatureSecurityTestManagedOutput());
    vitoPestFeatureSecurityTestSeedRepositories($this->server, vitoPestFeatureSecurityTestManagedOutput());
    $identity = vitoPestFeatureSecurityTestManagedIdentity('/etc/apt/sources.list.d/ondrej-ubuntu-php-noble.list', 1, 'https://ppa.launchpadcontent.net/ondrej/php/ubuntu/', VITO_APT_ONDREJ_LIST);
    vitoPestFeatureSecurityTestSeedMigration($this->server, $identity);
    $this->actingAs($this->user);

    $this->post(route('security.repositories.migrate', $this->server), $identity)->assertSessionDoesntHaveErrors();

    expect($this->server->refresh()->feature_data['apt_repositories']['error'])->toBe(AptRepositories::STALE_MESSAGE);
});

test('the source scripts render safely', function () {
    SSH::fake();
    $server = $this->server;
    $server->update(['os' => OperatingSystem::UBUNTU24]);
    $target = AptSources::render('php-sury', OperatingSystem::UBUNTU24);
    $list = AptRepositories::parse(vitoPestFeatureSecurityTestManagedOutput())['repositories'][1];
    $main = AptRepositories::parse(vitoPestFeatureSecurityTestManagedOutput(['/etc/apt/sources.list' => 'deb https://ppa.launchpadcontent.net/ondrej/php/ubuntu noble main']))['repositories'][0];

    $server->aptRepositories()->checkMigration($list, str_repeat('a', 64), $target);
    $server->aptRepositories()->checkMigration($main, str_repeat('a', 64), $target);
    $server->aptRepositories()->migrate($list, str_repeat('a', 64), $target, null, [['name' => 'php8.3-fpm', 'installed' => '8.3.2-1'], ['name' => 'php8.3-cli', 'installed' => '8.3.1-1']]);
    [$checkList, $checkMain, $migrate] = array_map(fn ($command): string => (string) $command, SSH::getExecutedCommands());

    expect($checkList)->toContain('trap \'sudo rm -rf "$T"\' EXIT')
        ->and($checkList)->toContain('sudo cp -rL /etc/apt/sources.list.d/. "$T/etc/sources.list.d/"')
        ->and($checkList)->toContain('[ ! -f /etc/apt/sources.list ] || sudo cp /etc/apt/sources.list "$T/etc/"')
        ->and($checkList)->toContain('sudo sed -i \'1,1d\' "$T/etc/sources.list.d/ondrej-ubuntu-php-noble.list"')
        ->and($checkList)->toContain('sudo tee -a "$T/etc/sources.list.d/php.list"')
        ->and($checkMain)->toContain('sudo sed -i \'1,1d\' "$T/etc/sources.list"')
        ->and($checkMain)->not->toContain('sudo rm -f "$T/etc/sources.list"')
        ->and($checkList)->toContain('[ -z "$PKG_FAIL" ] || echo "VITO_APT_MSG|$PKG_FAIL"')
        ->and($checkList)->toContain('|| PKG_FAIL="Vito could not read the package list $f."')
        ->and($checkList)->toContain('|| PKG_FAIL="Vito could not list the installed packages (dpkg-query failed)."')
        ->and($checkList)->toContain('substr($1, 2, 1) == "i" && ($2 in names) {print $2 " " $3}')
        ->and($migrate)->toContain("if [ \"\$PKG_NOW\" != 'php8.3-cli 8.3.1-1\nphp8.3-fpm 8.3.2-1' ]; then")
        ->and($migrate)->toContain('[ -z "$PKG_NOLIST" ] || PKG_FAIL="The package lists for this source are missing. Run the check again."')
        ->and(strpos($migrate, '[ -z "$PKG_NOLIST" ]'))->toBeLessThan(strpos($migrate, 'if [ "$PKG_NOW" != '))
        ->and(strpos($migrate, 'PKG_NOW=$(sort -u "$PKG_LIST")'))->toBeLessThan(strpos($migrate, 'B=$(sudo mktemp -d /var/backups/vito-apt-XXXXXX)'))
        ->and($migrate)->toContain('B=$(sudo mktemp -d /var/backups/vito-apt-XXXXXX)')
        ->and($migrate)->toContain('sudo rm -rf "$B"')
        ->and($migrate)->toContain('sudo tee -a \'/etc/apt/sources.list.d/php.list\'')
        ->and($migrate)->toContain('trap vito_finish EXIT')
        ->and($migrate)->toContain("  set +e\n")
        ->and($migrate)->toMatch('/sudo rm -rf "\$B"\n  set -e\n}/');
});

test('dismiss a source check', function () {
    vitoPestFeatureSecurityTestSeedRepositories($this->server, vitoPestFeatureSecurityTestManagedOutput());
    vitoPestFeatureSecurityTestSeedMigration($this->server, vitoPestFeatureSecurityTestManagedIdentity('/etc/apt/sources.list.d/ondrej-ubuntu-php-noble.list', 1, 'https://ppa.launchpadcontent.net/ondrej/php/ubuntu/', VITO_APT_ONDREJ_LIST));
    $this->actingAs($this->user);

    $this->delete(route('security.repositories.migration.destroy', $this->server))->assertSessionDoesntHaveErrors();

    expect($this->server->refresh()->feature_data['apt_repositories'])->not->toHaveKey('migration');
});
