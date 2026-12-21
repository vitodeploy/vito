<?php

use App\Actions\Server\Security\ManagePasswordAuth;
use App\Actions\Server\Security\ManageUpdateApproval;
use App\Actions\Server\Update;
use App\Enums\OperatingSystem;
use App\Enums\SecurityControlStatus;
use App\Enums\ServerStatus;
use App\Enums\ServiceStatus;
use App\Enums\UserRole;
use App\Events\SocketEvent;
use App\Exceptions\SSHCommandError;
use App\Facades\SSH;
use App\Http\Resources\ServerResource;
use App\Jobs\Server\CheckForUpdatesJob;
use App\Jobs\Server\Security\ApplyPasswordAuthJob;
use App\Jobs\Server\UpdateJob;
use App\Models\Project;
use App\Models\Server;
use App\Models\User;
use App\Notifications\PackageUpdatesAwaitingAction;
use App\Notifications\ServerUpdateFailed;
use App\Services\Fail2ban\Fail2ban;
use App\SSH\OS\OS;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia;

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

    SSH::assertExecutedContains('apt-get install -y fail2ban');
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

test('detection script skips pinned packages and survives a failed simulation', function () {
    $script = view('ssh.os.available-updates')->render();

    expect($script)
        ->toContain('apt-mark showhold')
        ->toContain('|| SIMULATED=0')
        ->toContain('Packages classified:$SIMULATED')
        ->toContain('apt list --upgradable < /dev/null > "$UPGRADABLE" 2>/dev/null; then')
        ->toContain('exit 1')
        ->toContain('(name in pinned)')
        ->toContain('kind = (name in inst) ? "regular"');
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
    $autoremove = $lines->search(fn (string $line) => str_contains($line, 'apt-get autoremove -y'));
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
