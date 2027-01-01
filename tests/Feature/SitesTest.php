<?php

use App\Actions\Site\DeleteSite;
use App\Actions\Site\Deploy;
use App\Actions\Site\SyncSiteDeployKey;
use App\Actions\Site\UpdateSourceControl;
use App\Enums\HostedDomainStatus;
use App\Enums\HostedDomainType;
use App\Enums\ServiceStatus;
use App\Enums\SiteStatus;
use App\Enums\UserRole;
use App\Exceptions\SSHCommandError;
use App\Facades\SSH;
use App\Jobs\Site\CreateJob;
use App\Models\Database;
use App\Models\DatabaseUser;
use App\Models\GitHook;
use App\Models\IsolatedUser;
use App\Models\Project;
use App\Models\Server;
use App\Models\Service;
use App\Models\Site;
use App\Models\SourceControl;
use App\Models\User;
use App\SiteTypes\Blank;
use App\SiteTypes\Laravel;
use App\SiteTypes\LaravelGo;
use App\SiteTypes\LaravelRust;
use App\SiteTypes\PHPBlank;
use App\SiteTypes\Wordpress;
use App\SourceControlProviders\Gitea;
use App\SourceControlProviders\Github;
use App\SSH\OS\Git;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia;

uses(RefreshDatabase::class);

test('site attachment shares the isolated user teardown lock and releases it before dispatch', function () {
    SSH::fake();
    Http::fake();
    Queue::fake();
    Event::listen('eloquent.creating: '.Site::class, function (): void {
        expect($this->server->isolatedUserLock('sharedruntime')->get())->toBeFalse();
    });

    $this->actingAs($this->user)->post(route('sites.store', $this->server), [
        'type' => Blank::id(), 'domain' => 'shared-runtime.example.com', 'port' => 3000, 'user' => 'sharedruntime',
    ])->assertRedirect()->assertSessionDoesntHaveErrors();

    $this->assertDatabaseHas('sites', ['domain' => 'shared-runtime.example.com', 'user' => 'sharedruntime']);
    expect($this->server->isolatedUserLock('sharedruntime')->get(fn () => true))->toBeTrue();
    Queue::assertPushed(CreateJob::class);
});

test('only clickhouse is accepted as a reserved user name for a site when the server already has that isolated user', function (string $user, ?string $row, ?string $service, bool $accepted) {
    SSH::fake();
    Http::fake();
    Queue::fake();
    $serverId = $row === 'other server' ? Server::factory()->create(['project_id' => $this->server->project_id])->id : $this->server->id;
    if ($row) {
        IsolatedUser::factory()->create(['server_id' => $serverId, 'username' => $user]);
    }
    $this->server->services()->where('type', 'database')->delete();
    if ($service) {
        Service::factory()->create(['server_id' => $this->server->id, 'type' => 'database', 'name' => $service, 'status' => ServiceStatus::INSTALLATION_FAILED]);
    }

    $response = $this->actingAs($this->user)->post(route('sites.store', $this->server), [
        'type' => Blank::id(), 'domain' => 'reserved-name.example.com', 'port' => 3000, 'user' => $user,
    ])->assertRedirect();

    $accepted ? $response->assertSessionDoesntHaveErrors() : $response->assertSessionHasErrors('user');
    expect($this->server->sites()->where('user', $user)->where('domain', 'reserved-name.example.com')->exists())->toBe($accepted);
})->with([
    'existing user' => ['clickhouse', 'same server', null, true],
    'new user' => ['clickhouse', null, null, false],
    'new user with another reserved name' => ['mysql', null, null, false],
    'user of another server' => ['clickhouse', 'other server', null, false],
    'existing user with a clickhouse service' => ['clickhouse', 'same server', 'clickhouse', false],
    'existing postgres user' => ['postgres', 'same server', null, false],
    'existing postgres user with postgresql' => ['postgres', 'same server', 'postgresql', false],
    'existing mysql user with mariadb' => ['mysql', 'same server', 'mariadb', false],
    'root' => ['root', 'same server', null, false],
    'server login user' => ['vito', 'same server', null, false],
]);

test('site creation rejects domains and aliases already served on the server', function (string $field, bool $hostedAlias) {
    SSH::fake();
    Http::fake();
    Queue::fake();
    $host = $this->site->domain;
    if ($hostedAlias) {
        $host = $this->site->hostedDomains()->create([
            'domain' => 'occupied.example.com',
            'type' => HostedDomainType::ALIAS,
            'status' => HostedDomainStatus::ACTIVE,
        ])->domain;
    }
    $input = [
        'type' => Blank::id(),
        'domain' => $field === 'domain' ? $host : 'new.example.com',
        'aliases' => $field === 'domain' ? [] : [$host],
        'user' => 'newruntime',
        'port' => 3000,
    ];

    $this->actingAs($this->user)->post(route('sites.store', ['server' => $this->server]), $input)
        ->assertRedirect()->assertSessionHasErrors($field);

    $this->assertDatabaseMissing('sites', ['user' => 'newruntime']);
    Queue::assertNothingPushed();
    Http::assertNothingSent();
    expect(SSH::getExecutedCommands())->toBe([]);
})->with(['domain', 'aliases.0'])->with([false, true]);

test('site creation ignores the legacy aliases column left behind by the hosted domains migration', function () {
    SSH::fake();
    Http::fake();
    Queue::fake();
    $this->site->update(['aliases' => ['stale.example.com']]);

    $this->actingAs($this->user)->post(route('sites.store', ['server' => $this->server]), [
        'type' => Blank::id(),
        'domain' => 'stale.example.com',
        'user' => 'newruntime',
        'port' => 3000,
    ])->assertRedirect()->assertSessionDoesntHaveErrors();

    $this->assertDatabaseHas('sites', ['domain' => 'stale.example.com', 'user' => 'newruntime']);
});

test('site creation rejects null aliases before checking hosts', function () {
    SSH::fake();
    Http::fake();
    Queue::fake();

    $this->actingAs($this->user)->post(route('sites.store', ['server' => $this->server]), [
        'type' => Blank::id(),
        'domain' => 'invalid-alias.example.com',
        'aliases' => [null],
        'user' => 'newruntime',
        'port' => 3000,
    ])->assertRedirect()->assertSessionHasErrors('aliases.0');

    $this->assertDatabaseMissing('sites', ['domain' => 'invalid-alias.example.com']);
    Queue::assertNothingPushed();
    expect(SSH::getExecutedCommands())->toBe([]);
});

test('site settings rejects outsiders and mismatched servers', function (bool $outsider) {
    if ($outsider) {
        $this->server->project->users()->where('user_id', $this->user->id)->delete();
    }

    $this->actingAs($this->user)->get(route('site-settings', [
        'server' => $outsider ? $this->server : Server::factory()->create(),
        'site' => $this->site,
    ]))->assertForbidden();
})->with([true, false]);

test('blank sites discard disabled source control input', function (?bool $enabled) {
    SSH::fake();
    Http::fake();
    Queue::fake();

    $sourceControl = SourceControl::factory()->create(['user_id' => User::factory()->create()->id]);
    $input = [
        'type' => Blank::id(),
        'domain' => 'blank-disabled.example.com',
        'port' => 3000,
        'user' => 'blankdisabled',
        'source_control' => $sourceControl->id,
        'repository' => 'private/repository',
        'branch' => 'private',
    ];
    if ($enabled !== null) {
        $input['use_source_control'] = $enabled;
    }

    $this->actingAs($this->user)->post(route('sites.store', ['server' => $this->server]), $input)
        ->assertRedirect()->assertSessionDoesntHaveErrors();

    $this->assertDatabaseHas('sites', [
        'domain' => $input['domain'],
        'source_control_id' => null,
        'repository' => '',
        'branch' => '',
    ]);
    Queue::assertPushed(CreateJob::class, 1);
    Http::assertNothingSent();
})->with([false, null]);

test('creating a site without a source control asks for one', function () {
    $this->actingAs($this->user)->post(route('sites.store', ['server' => $this->server]), [
        'type' => Blank::id(),
        'domain' => 'no-source.example.com',
        'port' => 3000,
        'user' => 'nosource',
        'use_source_control' => true,
        'source_control' => '',
    ])->assertSessionHasErrors(['source_control' => 'The source control field is required.', 'repository']);
});

test('site source selection uses the actor rather than the server creator', function (string $operation, string $scope) {
    SSH::fake();
    Http::fake(['*/keys' => Http::response(['id' => 1], 201), '*' => Http::response()]);
    Queue::fake();

    $creator = User::factory()->create();
    $this->server->update(['user_id' => $creator->id]);
    $this->server->project->users()->where('user_id', $this->user->id)->update(['role' => UserRole::ADMIN]);
    $sourceControl = SourceControl::factory()->create([
        'user_id' => $scope === 'creator' ? $creator->id : $this->user->id,
        'project_id' => match ($scope) {
            'project' => $this->server->project_id,
            'foreign-project' => Project::factory()->create()->id,
            default => null,
        },
    ]);
    $originalSource = $this->site->source_control_id;
    $this->actingAs($this->user);

    $response = $operation === 'create'
        ? $this->post(route('sites.store', ['server' => $this->server]), [
            'type' => Blank::id(),
            'domain' => 'actor-source.example.com',
            'port' => 3000,
            'user' => 'actorsource',
            'use_source_control' => true,
            'source_control' => $sourceControl->id,
            'repository' => 'private/repository',
            'branch' => 'main',
        ])
        : $this->patch(route('site-settings.update-source-control', [
            'server' => $this->server,
            'site' => $this->site,
        ]), ['source_control' => $sourceControl->id]);

    if (in_array($scope, ['creator', 'foreign-project'])) {
        $response->assertSessionHasErrors(['source_control' => 'The selected source control is invalid.']);
        $this->assertDatabaseHas('sites', ['id' => $this->site->id, 'source_control_id' => $originalSource]);
        $this->assertDatabaseMissing('sites', ['domain' => 'actor-source.example.com']);
        Http::assertNothingSent();
        Queue::assertNothingPushed();
    } else {
        $response->assertRedirect()->assertSessionDoesntHaveErrors();
        $this->assertDatabaseHas('sites', ['source_control_id' => $sourceControl->id]);
        Http::assertSent(fn ($request) => $request->hasHeader('Authorization', 'Bearer '.$sourceControl->access_token));
    }
})->with(['create', 'update'])->with(['creator', 'global', 'project', 'foreign-project']);

test('site repository http failures bubble up without mutations or provider details in form errors', function (int $status, bool $update) {
    SSH::fake();
    Queue::fake();
    Http::preventStrayRequests();
    Http::fake(['api.github.com/repos/*' => Http::response(['message' => 'provider response details'], $status)]);
    $this->withoutExceptionHandling()->actingAs($this->user);
    $sourceControl = SourceControl::factory()->github()->create(['user_id' => $this->user->id]);
    $originalSource = $this->site->source_control_id;

    expect(fn () => $update
        ? $this->patch(route('site-settings.update-source-control', [$this->server, $this->site]), ['source_control' => $sourceControl->id])
        : $this->post(route('sites.store', $this->server), [
            'type' => Blank::id(), 'domain' => 'provider-failure.example.com', 'port' => 3000,
            'user' => 'providerfailure', 'use_source_control' => true, 'source_control' => $sourceControl->id,
            'repository' => 'organization/repository', 'branch' => 'main',
        ]))->toThrow(RequestException::class);

    $this->assertDatabaseMissing('sites', ['domain' => 'provider-failure.example.com']);
    $this->assertDatabaseMissing('isolated_users', ['server_id' => $this->server->id, 'username' => 'providerfailure']);
    $this->assertDatabaseHas('sites', ['id' => $this->site->id, 'source_control_id' => $originalSource]);
    Queue::assertNothingPushed();
    expect(SSH::getExecutedCommands())->toBeEmpty();
})->with([429, 500])->with([false, true]);

test('web site resources hide installation passwords from read-only users', function () {
    $this->server->project->users()->where('user_id', $this->user->id)->update(['role' => UserRole::USER]);
    $typeData = [
        'title' => 'Private WordPress',
        'password' => 'wordpress-install-secret',
        'database_password' => 'database-install-secret',
    ];
    $this->site->update(['type' => Wordpress::id(), 'type_data' => $typeData]);

    $this->actingAs($this->user)->get(route('site-settings', [
        'server' => $this->server,
        'site' => $this->site,
    ]))->assertSuccessful()->assertInertia(fn (AssertableInertia $page) => $page
        ->where('site.type_data.title', $typeData['title'])
        ->missing('site.type_data.password')
        ->missing('site.type_data.database_password')
    );

    expect($this->site->fresh()->type_data)->toBe($typeData);
});

test('create site', function (array $inputs) {
    SSH::fake();

    Http::fake([
        'https://api.github.com/repos/*/keys' => Http::response(['id' => 123], 201),
        'https://api.github.com/repos/*' => Http::response([], 201),
    ]);

    if (isset($inputs['database']) && isset($inputs['database_user'])) {
        /** @var Database $database */
        $database = Database::factory()->create([
            'server_id' => $this->server->id,
        ]);
        /** @var DatabaseUser $databaseUser */
        $databaseUser = DatabaseUser::factory()->create([
            'server_id' => $this->server->id,
        ]);
        $inputs['database'] = $database->id;
        $inputs['database_user'] = $databaseUser->id;
    }

    $this->actingAs($this->user);

    /** @var SourceControl $sourceControl */
    $sourceControl = SourceControl::factory()->create([
        'provider' => Github::id(),
        'user_id' => $this->user->id,
    ]);

    $inputs['source_control'] = $sourceControl->id;

    $this->post(route('sites.store', ['server' => $this->server]), $inputs)
        ->assertSessionDoesntHaveErrors();

    $this->assertDatabaseHas('sites', [
        'domain' => $inputs['domain'],
        'status' => SiteStatus::READY->value,
        'user' => $inputs['user'],
        'path' => '/home/'.$inputs['user'].'/'.$inputs['domain'],
    ]);
})->with('create_data');

test('wordpress install passes special characters to wp-cli unchanged', function () {
    SSH::fake();
    Http::fake();

    $probe = <<<'TXT'
    p&b"c'd$e`f\g!h@i#j%k l
    TXT;

    /** @var Database $database */
    $database = Database::factory()->create(['server_id' => $this->server->id]);
    /** @var DatabaseUser $databaseUser */
    $databaseUser = DatabaseUser::factory()->create([
        'server_id' => $this->server->id,
        'password' => $probe,
    ]);

    $this->actingAs($this->user);

    $this->post(route('sites.store', ['server' => $this->server]), [
        'type' => Wordpress::id(),
        'domain' => 'example.com',
        'php_version' => '8.2',
        'title' => $probe,
        'username' => 'admin.o-neil@x_1 y',
        'email' => "a'b\$c@example.com",
        'password' => $probe,
        'database' => $database->id,
        'database_user' => $databaseUser->id,
        'user' => 'example',
    ])->assertSessionDoesntHaveErrors();

    SSH::assertExecutedContains('--dbname='.escapeshellarg($database->name));
    SSH::assertExecutedContains('--dbuser='.escapeshellarg($databaseUser->username));
    SSH::assertExecutedContains('--dbpass='.escapeshellarg($probe));
    SSH::assertExecutedContains('--title='.escapeshellarg($probe));
    SSH::assertExecutedContains('--admin_user='.escapeshellarg('admin.o-neil@x_1 y'));
    SSH::assertExecutedContains('--admin_password='.escapeshellarg($probe));
    SSH::assertExecutedContains('--admin_email='.escapeshellarg("a'b\$c@example.com"));
    SSH::assertNotExecutedContains('&amp;');
});

test('wordpress admin usernames are limited to characters wordpress keeps', function (string $username) {
    SSH::fake();
    Http::fake();

    $this->actingAs($this->user);

    $this->post(route('sites.store', ['server' => $this->server]), [
        'type' => Wordpress::id(),
        'domain' => 'example.com',
        'php_version' => '8.2',
        'title' => 'Example',
        'username' => $username,
        'email' => 'email@example.com',
        'password' => 'password',
        'database' => Database::factory()->create(['server_id' => $this->server->id])->id,
        'database_user' => DatabaseUser::factory()->create(['server_id' => $this->server->id])->id,
        'user' => 'example',
    ])->assertSessionHasErrors('username');

    SSH::assertNotExecutedContains('wp --path');
})->with([
    'quote' => ["admin'x"],
    'dollar' => ['admin$x'],
    'null byte' => ["admin\0x"],
    'double space' => ['admin  user'],
]);

test('isolated user failure', function (array $inputs) {
    SSH::fake();
    $this->actingAs($this->user);

    $this->post(route('sites.store', ['server' => $this->server]), $inputs)
        ->assertSessionHasErrors();
})->with('failure_create_data');

test('create site reusing existing isolated user', function () {
    SSH::fake();

    $this->actingAs($this->user);

    Site::factory()->create([
        'server_id' => $this->server->id,
        'user' => 'shared',
        'domain' => 'first.example.com',
        'path' => '/home/shared/first.example.com',
        'php_version' => '8.2',
    ]);

    $this->post(route('sites.store', ['server' => $this->server]), [
        'type' => PHPBlank::id(),
        'domain' => 'second.example.com',
        'aliases' => [],
        'php_version' => '8.2',
        'web_directory' => 'public',
        'user' => 'shared',
    ])
        ->assertSessionDoesntHaveErrors();

    $this->assertDatabaseHas('sites', [
        'domain' => 'first.example.com',
        'user' => 'shared',
    ]);
    $this->assertDatabaseHas('sites', [
        'domain' => 'second.example.com',
        'user' => 'shared',
        'path' => '/home/shared/second.example.com',
    ]);

    SSH::assertExecutedContains('User shared already exists');
});

test('isolated users endpoint lists users with counts', function () {
    $this->actingAs($this->user);

    Site::factory()->create([
        'server_id' => $this->server->id,
        'user' => 'shop',
        'domain' => 'shop1.test',
        'path' => '/home/shop/shop1.test',
    ]);
    Site::factory()->create([
        'server_id' => $this->server->id,
        'user' => 'shop',
        'domain' => 'shop2.test',
        'path' => '/home/shop/shop2.test',
    ]);
    Site::factory()->create([
        'server_id' => $this->server->id,
        'user' => 'blog',
        'domain' => 'blog.test',
        'path' => '/home/blog/blog.test',
    ]);

    $response = $this->getJson(route('sites.isolated-users', ['server' => $this->server]));

    $response->assertSuccessful();
    $data = collect($response->json())->keyBy('user');

    expect($data['shop']['sites_count'])->toBe(2);
    expect($data['blog']['sites_count'])->toBe(1);
    $this->assertArrayNotHasKey('vito', $data->all());
});

test('delete site keeps isolated user when others share it', function () {
    SSH::fake();

    $this->actingAs($this->user);

    $siteA = Site::factory()->create([
        'server_id' => $this->server->id,
        'user' => 'shared',
        'domain' => 'a.test',
        'path' => '/home/shared/a.test',
        'php_version' => '8.2',
    ]);
    Site::factory()->create([
        'server_id' => $this->server->id,
        'user' => 'shared',
        'domain' => 'b.test',
        'path' => '/home/shared/b.test',
        'php_version' => '8.2',
    ]);

    $this->delete(route('site-settings.destroy', [
        'server' => $this->server->id,
        'site' => $siteA->id,
    ]), [
        'domain' => $siteA->domain,
    ])->assertSessionDoesntHaveErrors();

    $this->assertDatabaseMissing('sites', ['id' => $siteA->id]);
    $this->assertDatabaseHas('sites', ['domain' => 'b.test', 'user' => 'shared']);

    SSH::assertNotExecutedContains('userdel');
});

test('delete last isolated site removes user', function () {
    SSH::fake();

    $this->actingAs($this->user);

    $site = Site::factory()->create([
        'server_id' => $this->server->id,
        'user' => 'lonely',
        'domain' => 'lonely.test',
        'path' => '/home/lonely/lonely.test',
        'php_version' => '8.2',
    ]);

    $this->delete(route('site-settings.destroy', [
        'server' => $this->server->id,
        'site' => $site->id,
    ]), [
        'domain' => $site->domain,
    ])->assertSessionDoesntHaveErrors();

    $this->assertDatabaseMissing('sites', ['id' => $site->id]);

    SSH::assertExecutedContains('userdel');
});

test('a site whose user name became reserved can still be updated and deleted', function () {
    SSH::fake();

    $this->actingAs($this->user);

    Service::query()->create([
        'server_id' => $this->server->id,
        'type' => 'php',
        'name' => 'php',
        'version' => '8.4',
        'status' => ServiceStatus::READY,
    ]);

    $site = Site::factory()->create([
        'server_id' => $this->server->id,
        'user' => 'clickhouse',
        'domain' => 'legacy.test',
        'path' => '/home/clickhouse/legacy.test',
        'php_version' => '8.4',
    ]);

    expect(config('core.reserved_user_names'))->toContain('clickhouse');

    $this->patch(route('site-settings.update-php-version', [
        'server' => $this->server->id,
        'site' => $site->id,
    ]), [
        'version' => '8.2',
    ])->assertSessionDoesntHaveErrors();

    expect($site->refresh()->php_version)->toBe('8.2');

    $this->delete(route('site-settings.destroy', [
        'server' => $this->server->id,
        'site' => $site->id,
    ]), [
        'domain' => $site->domain,
    ])->assertSessionDoesntHaveErrors();

    $this->assertDatabaseMissing('sites', ['id' => $site->id]);
    SSH::assertExecutedContains('userdel');
});

test('php version switch removes old pool when not shared', function () {
    SSH::fake();

    $this->actingAs($this->user);

    Service::query()->create([
        'server_id' => $this->server->id,
        'type' => 'php',
        'name' => 'php',
        'version' => '8.4',
        'status' => ServiceStatus::READY,
    ]);

    Site::factory()->create([
        'server_id' => $this->server->id,
        'user' => 'shared',
        'domain' => 'a.test',
        'path' => '/home/shared/a.test',
        'php_version' => '8.2',
    ]);
    $siteB = Site::factory()->create([
        'server_id' => $this->server->id,
        'user' => 'shared',
        'domain' => 'b.test',
        'path' => '/home/shared/b.test',
        'php_version' => '8.4',
    ]);

    $this->patch(route('site-settings.update-php-version', [
        'server' => $this->server->id,
        'site' => $siteB->id,
    ]), [
        'version' => '8.2',
    ])->assertSessionDoesntHaveErrors();

    $siteB->refresh();
    expect($siteB->php_version)->toBe('8.2');

    SSH::assertExecutedContains('rm -f /etc/php/8.4/fpm/pool.d/shared.conf');
});

test('php version switch preserves shared old pool', function () {
    SSH::fake();

    $this->actingAs($this->user);

    Service::query()->create([
        'server_id' => $this->server->id,
        'type' => 'php',
        'name' => 'php',
        'version' => '8.4',
        'status' => ServiceStatus::READY,
    ]);

    Site::factory()->create([
        'server_id' => $this->server->id,
        'user' => 'shared',
        'domain' => 'a.test',
        'path' => '/home/shared/a.test',
        'php_version' => '8.2',
    ]);
    $siteB = Site::factory()->create([
        'server_id' => $this->server->id,
        'user' => 'shared',
        'domain' => 'b.test',
        'path' => '/home/shared/b.test',
        'php_version' => '8.2',
    ]);

    $this->patch(route('site-settings.update-php-version', [
        'server' => $this->server->id,
        'site' => $siteB->id,
    ]), [
        'version' => '8.4',
    ])->assertSessionDoesntHaveErrors();

    $siteB->refresh();
    expect($siteB->php_version)->toBe('8.4');

    SSH::assertNotExecutedContains('rm -f /etc/php/8.2/fpm/pool.d/shared.conf');
});

test('php version switch restarts the new version fpm service', function () {
    SSH::fake();

    $this->actingAs($this->user);

    Service::factory()->create([
        'server_id' => $this->server->id,
        'type' => 'php',
        'name' => 'php',
        'version' => '8.4',
        'is_default' => false,
    ]);

    $site = Site::factory()->create([
        'server_id' => $this->server->id,
        'user' => 'isolated',
        'domain' => 'a.test',
        'path' => '/home/isolated/a.test',
        'php_version' => '8.2',
    ]);

    $this->patch(route('site-settings.update-php-version', [
        'server' => $this->server->id,
        'site' => $site->id,
    ]), [
        'version' => '8.4',
    ])->assertSessionDoesntHaveErrors();

    expect($site->refresh()->php_version)->toBe('8.4');

    SSH::assertExecutedContains('systemctl restart php8.4-fpm');
});

test('create site failed due to source control', function (int $status) {
    $inputs = [
        'type' => Laravel::id(),
        'domain' => 'example.com',
        'php_version' => '8.2',
        'web_directory' => 'public',
        'repository' => 'test/test',
        'branch' => 'main',
        'composer' => true,
        'user' => 'example',
    ];

    SSH::fake();

    Http::fake([
        'https://api.github.com/repos/*' => Http::response([
        ], $status),
    ]);

    $this->actingAs($this->user);

    /** @var SourceControl $sourceControl */
    $sourceControl = SourceControl::factory()->create([
        'provider' => Github::id(),
        'user_id' => $this->user->id,
    ]);

    $inputs['source_control'] = $sourceControl->id;

    $this->post(route('sites.store', ['server' => $this->server]), $inputs)
        ->assertSessionHasErrors();

    $this->assertDatabaseMissing('sites', [
        'domain' => 'example.com',
        'status' => SiteStatus::READY,
    ]);
})->with('create_failure_data');

test('create blank site without source control', function () {
    SSH::fake();

    $this->actingAs($this->user);

    $this->post(route('sites.store', ['server' => $this->server]), [
        'type' => Blank::id(),
        'domain' => 'blank-example.com',
        'port' => '3000',
        'user' => 'blanktest',
    ])->assertSessionDoesntHaveErrors();

    $this->assertDatabaseHas('sites', [
        'domain' => 'blank-example.com',
        'status' => SiteStatus::READY->value,
        'user' => 'blanktest',
        'source_control_id' => null,
    ]);
});

test('create blank site with source control requires repository', function () {
    SSH::fake();

    $this->actingAs($this->user);

    /** @var SourceControl $sourceControl */
    $sourceControl = SourceControl::factory()->create([
        'provider' => Github::id(),
        'user_id' => $this->user->id,
    ]);

    $this->post(route('sites.store', ['server' => $this->server]), [
        'type' => Blank::id(),
        'domain' => 'blank-sc.com',
        'port' => '3000',
        'user' => 'blanksc',
        'use_source_control' => true,
        'source_control' => $sourceControl->id,
    ])->assertSessionHasErrors(['repository', 'branch']);
});

test('create laravel site dispatches ensure env script', function () {
    SSH::fake();
    Http::fake([
        'https://api.github.com/repos/*/keys' => Http::response(['id' => 123], 201),
        'https://api.github.com/repos/*' => Http::response([], 201),
    ]);

    $this->actingAs($this->user);

    /** @var SourceControl $sourceControl */
    $sourceControl = SourceControl::factory()->create([
        'provider' => Github::id(),
        'user_id' => $this->user->id,
    ]);

    $this->post(route('sites.store', ['server' => $this->server]), [
        'type' => Laravel::id(),
        'domain' => 'env-example.com',
        'php_version' => '8.2',
        'web_directory' => 'public',
        'repository' => 'test/test',
        'branch' => 'main',
        'composer' => false,
        'node_version' => 'none',
        'user' => 'envtest',
        'source_control' => $sourceControl->id,
    ])->assertSessionDoesntHaveErrors();

    $this->assertDatabaseHas('sites', [
        'domain' => 'env-example.com',
        'status' => SiteStatus::READY->value,
        'user' => 'envtest',
        'path' => '/home/envtest/env-example.com',
    ]);

    $envPath = '/home/envtest/env-example.com/.env';
    $examplePath = '/home/envtest/env-example.com/.env.example';

    SSH::assertExecutedContains("[ -f '{$envPath}' ]");
    SSH::assertExecutedContains("cp -- '{$examplePath}' '{$envPath}'");
    SSH::assertExecutedContains("touch -- '{$envPath}'");
    SSH::assertExecutedContains("chmod 640 -- '{$envPath}'");
});

test('create laravel rust site installs its toolchains and prepares the env file', function () {
    SSH::fake();
    Http::fake([
        'https://api.github.com/repos/*/keys' => Http::response(['id' => 123], 201),
        'https://api.github.com/repos/*' => Http::response([], 201),
    ]);
    $sourceControl = SourceControl::factory()->create(['provider' => Github::id(), 'user_id' => $this->user->id]);

    $this->actingAs($this->user)->post(route('sites.store', ['server' => $this->server]), [
        'type' => LaravelRust::id(),
        'domain' => 'rust-example.com',
        'rust_version' => '1.99',
        'node_version' => '24',
        'port' => 3000,
        'repository' => 'test/test',
        'branch' => 'main',
        'user' => 'rusttest',
        'source_control' => $sourceControl->id,
    ])->assertSessionDoesntHaveErrors();

    $site = Site::query()->where('domain', 'rust-example.com')->firstOrFail();
    expect($site->status)->toBe(SiteStatus::READY)
        ->and($site->port)->toBe(3000)
        ->and($site->type_data['start_command'])->toBe('env SERVER_HOST=127.0.0.1 SERVER_PORT=3000 ./target/release/app')
        ->and($site->isolatedUser->toolingVersion('rust'))->toBe('1.99')
        ->and($site->isolatedUser->toolingVersion('node'))->toBe('24')
        ->and($site->deploymentScript->content)->toContain('cargo build --release --locked', './target/release/app migrate --force');
    SSH::assertExecutedContains('rust@1.99');
    SSH::assertExecutedContains('node@24');
    SSH::assertExecutedContains("cp -- '/home/rusttest/rust-example.com/.env.example' '/home/rusttest/rust-example.com/.env'");
});

test('create laravel go site installs its toolchains and prepares the env file', function () {
    SSH::fake();
    Http::fake([
        'https://api.github.com/repos/*/keys' => Http::response(['id' => 123], 201),
        'https://api.github.com/repos/*' => Http::response([], 201),
    ]);
    $sourceControl = SourceControl::factory()->create(['provider' => Github::id(), 'user_id' => $this->user->id]);

    $this->actingAs($this->user)->post(route('sites.store', ['server' => $this->server]), [
        'type' => LaravelGo::id(),
        'domain' => 'go-example.com',
        'go_version' => '1.27',
        'node_version' => '24',
        'port' => 3000,
        'repository' => 'test/test',
        'branch' => 'main',
        'user' => 'gotest',
        'source_control' => $sourceControl->id,
    ])->assertSessionDoesntHaveErrors();

    $site = Site::query()->where('domain', 'go-example.com')->firstOrFail();
    expect($site->status)->toBe(SiteStatus::READY)
        ->and($site->port)->toBe(3000)
        ->and($site->type_data['start_command'])->toBe('env SERVER_HOST=127.0.0.1 SERVER_PORT=3000 ./app')
        ->and($site->isolatedUser->toolingVersion('go'))->toBe('1.27')
        ->and($site->isolatedUser->toolingVersion('node'))->toBe('24')
        ->and($site->deploymentScript->content)->toContain('go build -o app .', './app key:generate', './app migrate --force');
    SSH::assertExecutedContains('go@1.27');
    SSH::assertExecutedContains('node@24');
    SSH::assertExecutedContains("cp -- '/home/gotest/go-example.com/.env.example' '/home/gotest/go-example.com/.env'");
});

test('see sites list', function () {
    $this->actingAs($this->user);

    Site::factory()->create([
        'server_id' => $this->server->id,
    ]);

    $this->get(route('sites', [
        'server' => $this->server,
    ]))
        ->assertSuccessful()
        ->assertInertia(fn (AssertableInertia $page) => $page->component('sites/index'));
});

test('delete site', function () {
    SSH::fake();

    $this->actingAs($this->user);

    $site = Site::factory()->create([
        'server_id' => $this->server->id,
    ]);

    $this->delete(route('site-settings.destroy', [
        'server' => $this->server->id,
        'site' => $site->id,
    ]), [
        'domain' => $site->domain,
    ])
        ->assertSessionDoesntHaveErrors();

    $this->assertDatabaseMissing('sites', [
        'id' => $site->id,
    ]);
});

test('site deletion continues when deploy key cleanup fails without logging credentials', function (?int $status) {
    SSH::fake();
    Http::fake([
        'https://api.github.com/repos/*' => $status === null
            ? Http::failedConnection()
            : Http::response(['message' => 'provider-response-secret'], $status),
    ]);
    Log::spy();
    $this->site->jsonUpdate('type_data', 'deploy_key_id', '123');

    $this->actingAs($this->user)->delete(route('site-settings.destroy', [
        'server' => $this->server,
        'site' => $this->site,
    ]), ['domain' => $this->site->domain])
        ->assertRedirect()
        ->assertSessionDoesntHaveErrors()
        ->assertSessionHas('warning', 'Site deleted, but its deploy key could not be removed from the repository. Remove it manually.')
        ->assertSessionMissing('success');

    $this->assertDatabaseMissing('sites', ['id' => $this->site->id]);
    SSH::assertExecutedContains('rm -rf '.escapeshellarg($this->site->path));
    Log::shouldHaveReceived('warning')->once()->with('Site deploy key cleanup failed; continuing site deletion.', [
        'site_id' => $this->site->id,
        'source_control_id' => $this->site->source_control_id,
        'deploy_key_id' => '123',
        'exception' => RuntimeException::class,
    ]);
})->with([401, 403, 503, null]);

test('site deletion still removes deploy keys when the provider accepts cleanup', function (int $status) {
    SSH::fake();
    Http::fake(['https://api.github.com/repos/*' => Http::response([], $status)]);
    Log::spy();
    $this->site->jsonUpdate('type_data', 'deploy_key_id', '123');

    expect(app(DeleteSite::class)->delete($this->site, ['domain' => $this->site->domain]))->toBeTrue();

    $this->assertDatabaseMissing('sites', ['id' => $this->site->id]);
    Http::assertSent(fn ($request) => $request->method() === 'DELETE'
        && $request->url() === 'https://api.github.com/repos/organization/repository/keys/123');
    Log::shouldNotHaveReceived('warning');
})->with([204, 404]);

test('shared site deploy keys survive deleting or disconnecting either site across source credentials', function (bool $differentCredentials, string $operation, string $repositoryA, string $repositoryB) {
    SSH::fake();
    Queue::fake();
    Http::preventStrayRequests();
    $source = $this->site->sourceControl;
    $otherSource = $source;
    if ($differentCredentials) {
        $otherSource = $source->replicate();
        $otherSource->save();
    }
    $siteA = Site::factory()->create([
        'server_id' => $this->server->id, 'source_control_id' => $source->id, 'repository' => $repositoryA,
        'user' => 'sharedkeys', 'domain' => 'key-a.test', 'path' => '/home/sharedkeys/key-a.test',
    ]);
    $siteB = Site::factory()->create([
        'server_id' => $this->server->id, 'source_control_id' => $otherSource->id, 'repository' => $repositoryB,
        'user' => 'sharedkeys', 'domain' => 'key-b.test', 'path' => '/home/sharedkeys/key-b.test',
    ]);
    $siteA->isolatedUser->update(['ssh_key' => 'ssh-rsa shared-user-key']);
    $siteA->jsonUpdate('type_data', 'deploy_key_id', '321');
    $siteB->jsonUpdate('type_data', 'deploy_key_id', '321');
    Http::fake(fn ($request) => match ($request->method()) {
        'POST' => Http::response(['id' => 654], 201),
        'DELETE' => Http::response([], 204),
        default => Http::response(),
    });
    expect($siteA->fresh()->getSshKeyName())->toBe('iuser_'.$siteA->isolated_user_id);

    if ($operation === 'delete') {
        app(DeleteSite::class)->delete($siteA, ['domain' => $siteA->domain]);
        $this->assertDatabaseMissing('sites', ['id' => $siteA->id]);
    } else {
        $replacement = SourceControl::factory()->github()->create(['project_id' => $this->user->current_project_id, 'user_id' => $this->user->id]);
        $this->actingAs($this->user)->patch(route('site-settings.update-source-control', [$this->server, $siteA]), [
            'source_control' => $replacement->id,
        ])->assertSessionDoesntHaveErrors();
        $this->assertDatabaseHas('sites', ['id' => $siteA->id, 'source_control_id' => $replacement->id, 'type_data->deploy_key_id' => '654']);
        expect($siteA->fresh()->getSshKeyName())->toBe('site_'.$siteA->id);
    }

    Http::assertNotSent(fn ($request): bool => $request->method() === 'DELETE');
    $this->assertDatabaseHas('sites', ['id' => $siteB->id, 'type_data->deploy_key_id' => '321']);
    expect($siteB->fresh()->getSshKeyName())->toBe('iuser_'.$siteB->isolated_user_id);
    app(Deploy::class)->run($siteB->fresh());
    $this->assertDatabaseHas('deployments', ['site_id' => $siteB->id]);

    app(DeleteSite::class)->delete($siteB->fresh(), ['domain' => $siteB->domain]);
    Http::assertSent(fn ($request): bool => $request->method() === 'DELETE' && str_ends_with($request->url(), '/keys/321'));
    if ($operation !== 'delete') {
        app(DeleteSite::class)->delete($siteA->fresh(), ['domain' => $siteA->domain]);
        Http::assertSent(fn ($request): bool => $request->method() === 'DELETE' && str_ends_with($request->url(), '/keys/654'));
    }
})->with([false, true])->with(['delete', 'source swap'])->with([
    'same spelling' => ['owner/shared', 'owner/shared'],
    'case alias peer' => ['owner/shared', 'Owner/Shared'],
    'case alias removed' => ['Owner/Shared', 'owner/shared'],
]);

test('a new site sharing an isolated user registers its own deploy key', function (string $repository) {
    SSH::fake('ssh-rsa site-b-key');
    $source = $this->site->sourceControl;
    $siteA = Site::factory()->create([
        'server_id' => $this->server->id, 'source_control_id' => $source->id, 'repository' => 'owner/repo-a',
        'user' => 'sharedkeys', 'domain' => 'key-a.test', 'path' => '/home/sharedkeys/key-a.test',
    ]);
    $siteA->isolatedUser->update(['ssh_key' => 'ssh-rsa shared-user-key']);
    $siteA->jsonUpdate('type_data', 'deploy_key_id', '321');
    $siteB = Site::factory()->create([
        'server_id' => $this->server->id, 'source_control_id' => $source->id, 'repository' => $repository,
        'user' => 'sharedkeys', 'domain' => 'key-b.test', 'path' => '/home/sharedkeys/key-b.test',
        'ssh_key' => null, 'type_data' => [],
    ]);
    Http::fake(function ($request) use ($repository) {
        if ($request->method() === 'POST') {
            return $request['key'] === 'ssh-rsa shared-user-key'
                ? Http::response(['message' => 'Validation Failed', 'errors' => [['message' => 'key is already in use']]], 422)
                : Http::response(['id' => 654], 201);
        }

        return Http::response($repository === 'owner/repo-a' ? [['id' => 321, 'key' => 'ssh-rsa shared-user-key']] : []);
    });

    app(SyncSiteDeployKey::class)->setup($siteB);

    $this->assertDatabaseHas('sites', ['id' => $siteB->id, 'type_data->deploy_key_id' => '654']);
    $this->assertDatabaseHas('sites', ['id' => $siteB->id, 'ssh_key' => 'ssh-rsa site-b-key']);
    expect($siteB->fresh()->getSshKeyName())->toBe('site_'.$siteB->id);
    expect($siteA->isolatedUser->fresh()->ssh_key)->toBe('ssh-rsa shared-user-key');
    expect($siteA->fresh()->getSshKeyName())->toBe('iuser_'.$siteA->isolated_user_id);
    SSH::assertExecutedContains('~/.ssh/site_'.$siteB->id);
    Http::assertSent(fn ($request): bool => $request->method() === 'POST'
        && $request->url() === 'https://api.github.com/repos/'.$repository.'/keys'
        && $request['key'] === 'ssh-rsa site-b-key');
    Http::assertNotSent(fn ($request): bool => $request->method() === 'POST' && $request['key'] === 'ssh-rsa shared-user-key');

    app(Git::class)->clone($siteB->fresh());
    SSH::assertExecutedContains('github.com-site_'.$siteB->id);
})->with([
    'different repo' => 'owner/repo-b',
    'same repo' => 'owner/repo-a',
]);

test('retrying a legacy shared-key site keeps its registered isolated user key', function () {
    SSH::fake();
    Http::fake();
    $site = Site::factory()->create([
        'server_id' => $this->server->id, 'source_control_id' => $this->site->source_control_id, 'repository' => 'owner/repo-a',
        'user' => 'sharedkeys', 'domain' => 'key-a.test', 'path' => '/home/sharedkeys/key-a.test',
    ]);
    $site->isolatedUser->update(['ssh_key' => 'ssh-rsa shared-user-key']);
    $site->jsonUpdate('type_data', 'deploy_key_id', '321');

    app(SyncSiteDeployKey::class)->setup($site);

    $this->assertDatabaseHas('sites', ['id' => $site->id, 'ssh_key' => null, 'type_data->deploy_key_id' => '321']);
    expect($site->fresh()->getSshKeyName())->toBe('iuser_'.$site->isolated_user_id);
    expect(SSH::getExecutedCommands())->toBeEmpty();
    Http::assertNothingSent();

    app(Git::class)->clone($site->fresh());
    SSH::assertExecutedContains('github.com-iuser_'.$site->isolated_user_id);
});

test('site key registration holds its repository lock until the reference is saved', function (string $repository) {
    SSH::fake();
    Http::preventStrayRequests();
    $source = $this->site->sourceControl;
    $repoUrl = $source->provider()->fullRepoUrl('owner/shared', '');
    $lockKey = 'site-deploy-key:'.hash('sha256', $repoUrl);
    $this->site->update(['ssh_key' => 'ssh-rsa site-key', 'repository' => $repository]);
    Http::fake(function () use ($lockKey) {
        expect(Cache::lock($lockKey, 600)->get())->toBeFalse();

        return Http::response(['id' => 321], 201);
    });
    Event::listen('eloquent.saving: '.Site::class, function (Site $site) use ($lockKey): void {
        if (($site->type_data['deploy_key_id'] ?? null) === '321') {
            expect(Cache::lock($lockKey, 600)->get())->toBeFalse();
        }
    });

    app(SyncSiteDeployKey::class)->setup($this->site);

    $this->assertDatabaseHas('sites', ['id' => $this->site->id, 'type_data->deploy_key_id' => '321']);
    expect(Cache::lock($lockKey, 600)->get(fn (): bool => true))->toBeTrue();
})->with(['owner/shared', 'Owner/shared', 'owner/Shared']);

test('site key cleanup respects custom repository hosts and path casing', function (string $peerHost, string $peerRepository, int $deletions) {
    SSH::fake();
    Http::preventStrayRequests();
    $provider = new class(new SourceControl) extends Gitea
    {
        public static int $deletions = 0;

        public function deleteDeployKey(string $keyId, string $repo): void
        {
            self::$deletions++;
        }
    };
    $provider::$deletions = 0;
    config(['source-control.providers.case-sensitive-fixture.handler' => $provider::class]);
    $source = SourceControl::factory()->create(['provider' => 'case-sensitive-fixture', 'url' => 'https://git-one.example/']);
    $peer = SourceControl::factory()->create(['provider' => 'case-sensitive-fixture', 'url' => $peerHost]);
    $site = Site::factory()->create([
        'server_id' => $this->server->id, 'source_control_id' => $peer->id, 'repository' => $peerRepository,
    ]);
    $site->jsonUpdate('type_data', 'deploy_key_id', '321');

    app(SyncSiteDeployKey::class)->remove($source, 'owner/shared', '321');

    expect($provider::$deletions)->toBe($deletions);
    $this->assertDatabaseHas('sites', ['id' => $site->id, 'type_data->deploy_key_id' => '321']);
    Http::assertNothingSent();
})->with([
    'same host and path' => ['https://git-one.example/', 'owner/shared', 0],
    'different host' => ['https://git-two.example/', 'owner/shared', 1],
    'case-sensitive path' => ['https://git-one.example/', 'Owner/Shared', 1],
]);

test('site deletion still fails when remote teardown fails', function () {
    SSH::fake()->execWillFail();
    Http::fake();

    expect(fn () => app(DeleteSite::class)->delete($this->site, ['domain' => $this->site->domain]))
        ->toThrow(SSHCommandError::class);

    $this->assertDatabaseHas('sites', ['id' => $this->site->id]);
});

test('change php version', function () {
    SSH::fake();

    $this->actingAs($this->user);

    $site = Site::factory()->create([
        'server_id' => $this->server->id,
        'php_version' => '8.3',
    ]);

    $this->patch(route('site-settings.update-php-version', [
        'server' => $this->server->id,
        'site' => $site->id,
    ]), [
        'version' => '8.2',
    ])
        ->assertSessionDoesntHaveErrors();

    $site->refresh();

    expect($site->php_version)->toEqual('8.2');
});

test('update source control', function () {
    SSH::fake();

    $this->actingAs($this->user);

    Http::fake([
        'https://api.github.com/repos/*' => Http::response(['id' => 456], 201),
    ]);

    /** @var SourceControl $sourceControl */
    $sourceControl = SourceControl::factory()->create([
        'provider' => Github::id(),
        'user_id' => $this->user->id,
    ]);

    $this->patch(route('site-settings.update-source-control', [
        'server' => $this->server->id,
        'site' => $this->site,
    ]), [
        'source_control' => $sourceControl->id,
    ])
        ->assertSessionDoesntHaveErrors();

    $this->site->refresh();

    expect($this->site->source_control_id)->toEqual($sourceControl->id)
        ->and($this->site->type_data['deploy_key_id'])->toBe('456')
        ->and($this->site->ssh_key)->not->toBeEmpty();
    Http::assertSent(fn ($request): bool => $request->method() === 'POST' && str_ends_with($request->url(), '/repos/'.$this->site->repository.'/keys'));
});

test('update source control rotates the deploy key and auto-deployment hook to the new source control', function () {
    SSH::fake();
    $this->actingAs($this->user);
    $this->site->update(['ssh_key' => 'ssh-ed25519 site-key']);
    $this->site->jsonUpdate('type_data', 'deploy_key_id', '123');
    GitHook::factory()->create(['site_id' => $this->site->id, 'source_control_id' => $this->site->source_control_id, 'hook_id' => '77']);
    $sourceControl = SourceControl::factory()->gitlab()->create(['user_id' => $this->user->id]);
    Http::fake([
        'gitlab.com/api/v4/projects/*/deploy_keys' => Http::response(['id' => 456], 201),
        'gitlab.com/api/v4/projects/*/hooks' => Http::response(['id' => 88], 201),
        'gitlab.com/*' => Http::response(['id' => 1]),
        'api.github.com/*' => Http::response([], 204),
    ]);

    $this->patch(route('site-settings.update-source-control', [$this->server, $this->site]), [
        'source_control' => $sourceControl->id,
    ])->assertSessionDoesntHaveErrors();

    $this->assertDatabaseHas('sites', ['id' => $this->site->id, 'source_control_id' => $sourceControl->id, 'type_data->deploy_key_id' => '456']);
    $this->assertDatabaseHas('git_hooks', ['site_id' => $this->site->id, 'source_control_id' => $sourceControl->id]);
    $this->assertDatabaseMissing('git_hooks', ['site_id' => $this->site->id, 'hook_id' => '77']);
    Http::assertSent(fn ($request): bool => $request->method() === 'DELETE' && str_ends_with($request->url(), '/keys/123'));
    SSH::assertExecutedContains('Host gitlab.com-'.$this->site->getSshKeyName());
});

test('update source control drops the replacement hook record when the new provider rejects it', function () {
    SSH::fake();
    $this->actingAs($this->user);
    $this->site->update(['ssh_key' => 'ssh-ed25519 site-key']);
    GitHook::factory()->create(['site_id' => $this->site->id, 'source_control_id' => $this->site->source_control_id]);
    $sourceControl = SourceControl::factory()->gitlab()->create(['user_id' => $this->user->id]);
    Http::fake([
        'gitlab.com/api/v4/projects/*/deploy_keys' => Http::response(['id' => 456], 201),
        'gitlab.com/api/v4/projects/*/hooks' => Http::response([], 500),
        'gitlab.com/*' => Http::response(['id' => 1]),
        'api.github.com/*' => Http::response([], 204),
    ]);

    $this->patch(route('site-settings.update-source-control', [$this->server, $this->site]), [
        'source_control' => $sourceControl->id,
    ])->assertSessionDoesntHaveErrors();

    $this->assertDatabaseHas('sites', ['id' => $this->site->id, 'source_control_id' => $sourceControl->id]);
    $this->assertDatabaseMissing('git_hooks', ['site_id' => $this->site->id]);
});

test('update source control rejects concurrent updates of the same site', function () {
    SSH::fake();
    Http::fake(['api.github.com/*' => Http::response(['id' => 1])]);
    $originalSource = $this->site->source_control_id;
    $sourceControl = SourceControl::factory()->github()->create(['user_id' => $this->user->id]);
    $lock = Mockery::mock(Lock::class);
    $lock->shouldReceive('block')->once()->with(30, Mockery::type(Closure::class))->andThrow(new LockTimeoutException);
    Cache::shouldReceive('lock')->once()->with('site-source-control:'.$this->site->id, 600)->andReturn($lock);

    expect(fn () => app(UpdateSourceControl::class)->update($this->site, ['source_control' => $sourceControl->id], $this->user))
        ->toThrow(ValidationException::class, 'Another source control update on this site is in progress. Please retry.');

    $this->assertDatabaseHas('sites', ['id' => $this->site->id, 'source_control_id' => $originalSource]);
    Http::assertNotSent(fn ($request): bool => $request->method() !== 'GET');
});

test('update source control rolls back and removes the new deploy key when the remote cannot be rewritten', function () {
    SSH::fake()->execWillFail();
    $this->actingAs($this->user);
    $this->site->update(['ssh_key' => 'ssh-ed25519 site-key']);
    $this->site->jsonUpdate('type_data', 'deploy_key_id', '123');
    $originalSource = $this->site->source_control_id;
    $sourceControl = SourceControl::factory()->gitlab()->create(['user_id' => $this->user->id]);
    Http::fake([
        'gitlab.com/api/v4/projects/*/deploy_keys' => Http::response(['id' => 456], 201),
        'gitlab.com/*' => Http::response([], 204),
    ]);

    $this->patch(route('site-settings.update-source-control', [$this->server, $this->site]), [
        'source_control' => $sourceControl->id,
    ])->assertServerError();

    $this->assertDatabaseHas('sites', ['id' => $this->site->id, 'source_control_id' => $originalSource, 'type_data->deploy_key_id' => '123']);
    Http::assertSent(fn ($request): bool => $request->method() === 'DELETE' && str_ends_with($request->url(), '/deploy_keys/456'));
    Http::assertNotSent(fn ($request): bool => $request->method() === 'DELETE' && str_ends_with($request->url(), '/keys/123'));
});

test('update source control keeps the site untouched when the new deploy key cannot be registered', function () {
    SSH::fake();
    $this->actingAs($this->user);
    $this->site->update(['ssh_key' => 'ssh-ed25519 site-key']);
    $this->site->jsonUpdate('type_data', 'deploy_key_id', '123');
    $originalSource = $this->site->source_control_id;
    $sourceControl = SourceControl::factory()->gitlab()->create(['user_id' => $this->user->id]);
    Http::fake([
        'gitlab.com/api/v4/projects/*/deploy_keys*' => Http::response([], 500),
        'gitlab.com/*' => Http::response(),
    ]);

    $this->patch(route('site-settings.update-source-control', [$this->server, $this->site]), [
        'source_control' => $sourceControl->id,
    ])->assertSessionHasErrors(['source_control' => 'Failed to add the deploy key to the new source control']);

    $this->assertDatabaseHas('sites', ['id' => $this->site->id, 'source_control_id' => $originalSource, 'type_data->deploy_key_id' => '123']);
    Http::assertNotSent(fn ($request): bool => $request->method() === 'DELETE');
    expect(SSH::getExecutedCommands())->toBeEmpty();
});

test('update source control keeps a legacy shared-key site on its shared key when the new deploy key cannot be registered', function () {
    SSH::fake();
    $this->actingAs($this->user);
    $site = Site::factory()->create([
        'server_id' => $this->server->id, 'source_control_id' => $this->site->source_control_id, 'repository' => $this->site->repository,
        'user' => 'legacyshared', 'domain' => 'legacy.test', 'path' => '/home/legacyshared/legacy.test',
    ]);
    $site->isolatedUser->update(['ssh_key' => 'ssh-rsa shared-user-key']);
    $site->jsonUpdate('type_data', 'deploy_key_id', '123');
    expect($site->fresh()->getSshKeyName())->toBe('iuser_'.$site->isolated_user_id);
    $originalSource = $site->source_control_id;
    $sourceControl = SourceControl::factory()->gitlab()->create(['user_id' => $this->user->id]);
    Http::fake([
        'gitlab.com/api/v4/projects/*/deploy_keys*' => Http::response([], 500),
        'gitlab.com/*' => Http::response(),
    ]);

    $this->patch(route('site-settings.update-source-control', [$this->server, $site]), [
        'source_control' => $sourceControl->id,
    ])->assertSessionHasErrors(['source_control' => 'Failed to add the deploy key to the new source control']);

    $this->assertDatabaseHas('sites', ['id' => $site->id, 'source_control_id' => $originalSource, 'type_data->deploy_key_id' => '123']);
    $this->assertDatabaseHas('sites', ['id' => $site->id, 'ssh_key' => null]);
    expect($site->fresh()->getSshKeyName())->toBe('iuser_'.$site->isolated_user_id);
    SSH::assertExecutedContains('~/.ssh/site_'.$site->id);
    Http::assertNotSent(fn ($request): bool => $request->method() === 'DELETE');
});

test('failed to update source control', function () {
    SSH::fake();

    $this->actingAs($this->user);

    Http::fake([
        'https://api.github.com/repos/*' => Http::response([
        ], 404),
    ]);

    /** @var SourceControl $sourceControl */
    $sourceControl = SourceControl::factory()->create([
        'provider' => Github::id(),
        'user_id' => $this->user->id,
    ]);

    $this->patch(route('site-settings.update-source-control', [
        'server' => $this->server->id,
        'site' => $this->site,
    ]), [
        'source_control' => $sourceControl->id,
    ])
        ->assertSessionHasErrors();
});

test('update v host', function () {
    SSH::fake();

    $this->actingAs($this->user);

    Site::factory()->create([
        'server_id' => $this->server->id,
    ]);

    $this->patch(route('site-settings.update-vhost', [
        'server' => $this->server->id,
        'site' => $this->site,
    ]), [
        'vhost' => 'test',
    ])
        ->assertSessionDoesntHaveErrors();
});

test('see logs', function () {
    $this->actingAs($this->user);

    $this->get(route('sites.logs', [
        'server' => $this->server,
        'site' => $this->site,
    ]))
        ->assertSuccessful()
        ->assertInertia(fn (AssertableInertia $page) => $page->component('sites/logs'));
});

test('change branch', function (bool $bitbucket) {
    SSH::fake();
    if ($bitbucket) {
        $this->site->update(['source_control_id' => SourceControl::factory()->bitbucket()->create(['user_id' => $this->user->id])->id]);
    }

    $this->actingAs($this->user);

    $this->patch(route('site-settings.update-branch', [
        'server' => $this->server->id,
        'site' => $this->site,
    ]), [
        'branch' => 'master',
    ])
        ->assertSessionDoesntHaveErrors();

    $this->site->refresh();
    expect($this->site->branch)->toEqual('master');

    SSH::assertExecutedContains("git checkout -f 'master'");
    if ($bitbucket) {
        SSH::assertExecutedContains('Host bitbucket.org-'.$this->site->getSshKeyName()."\n        Hostname ssh.bitbucket.org");
    } else {
        SSH::assertNotExecutedContains('ssh-keyscan');
    }
})->with(['github' => false, 'bitbucket' => true]);

test('change branch with modern deployment checks out the source, not the live release', function () {
    SSH::fake();

    $this->site->update([
        'path' => '/home/vito/vito.test/current',
        'type_data' => [
            'modern_deployment' => true,
            'modern_deployment_history' => 10,
            'modern_deployment_shared_resources' => ['.env', 'storage'],
        ],
    ]);

    $this->actingAs($this->user);

    $this->patch(route('site-settings.update-branch', [
        'server' => $this->server->id,
        'site' => $this->site,
    ]), [
        'branch' => 'develop',
    ])
        ->assertSessionDoesntHaveErrors();

    expect($this->site->refresh()->branch)->toEqual('develop');

    SSH::assertExecutedContains("cd '/home/vito/vito.test/source'");
    SSH::assertExecutedContains("git checkout -f 'develop'");
    SSH::assertNotExecutedContains("cd '/home/vito/vito.test/current'");
});

test('update web directory', function () {
    SSH::fake();

    $this->actingAs($this->user);

    $this->patch(route('site-settings.update-web-directory', [
        'server' => $this->server->id,
        'site' => $this->site,
    ]), [
        'web_directory' => 'public',
    ])
        ->assertSessionDoesntHaveErrors();

    $this->site->refresh();
    expect($this->site->web_directory)->toEqual('public');
});

test('update web directory empty', function () {
    SSH::fake();

    $this->actingAs($this->user);

    $this->patch(route('site-settings.update-web-directory', [
        'server' => $this->server->id,
        'site' => $this->site,
    ]), [
        'web_directory' => '',
    ])
        ->assertSessionDoesntHaveErrors();

    $this->site->refresh();
    expect($this->site->web_directory)->toBeNull();
});

test('update web directory normalizes slashes', function () {
    SSH::fake();

    $this->actingAs($this->user);

    $this->patch(route('site-settings.update-web-directory', [
        'server' => $this->server->id,
        'site' => $this->site,
    ]), [
        'web_directory' => '/public/dist/',
    ])
        ->assertSessionDoesntHaveErrors();

    $this->site->refresh();
    expect($this->site->web_directory)->toEqual('public/dist');
});

test('update web directory normalizes root', function () {
    SSH::fake();

    $this->actingAs($this->user);

    $this->patch(route('site-settings.update-web-directory', [
        'server' => $this->server->id,
        'site' => $this->site,
    ]), [
        'web_directory' => '/',
    ])
        ->assertSessionDoesntHaveErrors();

    $this->site->refresh();
    expect($this->site->web_directory)->toBeNull();
});

test('update web directory rejects invalid characters', function () {
    SSH::fake();

    $this->actingAs($this->user);

    $this->patch(route('site-settings.update-web-directory', [
        'server' => $this->server->id,
        'site' => $this->site,
    ]), [
        'web_directory' => 'public@invalid!',
    ])
        ->assertSessionHasErrors(['web_directory']);
});

test('update web directory rejects directory traversal', function () {
    SSH::fake();

    $this->actingAs($this->user);

    $this->patch(route('site-settings.update-web-directory', [
        'server' => $this->server->id,
        'site' => $this->site,
    ]), [
        'web_directory' => '../etc/passwd',
    ])
        ->assertSessionHasErrors(['web_directory']);
});

test('create site with valid web directory', function () {
    SSH::fake();

    $this->actingAs($this->user);

    $this->post(route('sites.store', ['server' => $this->server]), [
        'type' => PHPBlank::id(),
        'domain' => 'example.com',
        'php_version' => '8.2',
        'web_directory' => 'public/dist',
        'user' => 'example',
    ])
        ->assertSessionDoesntHaveErrors();

    $this->assertDatabaseHas('sites', [
        'domain' => 'example.com',
        'web_directory' => 'public/dist',
    ]);
});

test('create site with special characters web directory', function () {
    SSH::fake();

    $this->actingAs($this->user);

    $this->post(route('sites.store', ['server' => $this->server]), [
        'type' => PHPBlank::id(),
        'domain' => 'example.com',
        'php_version' => '8.2',
        'web_directory' => 'public-dist_v1.0',
        'user' => 'example',
    ])
        ->assertSessionDoesntHaveErrors();

    $this->assertDatabaseHas('sites', [
        'domain' => 'example.com',
        'web_directory' => 'public-dist_v1.0',
    ]);
});

test('create site normalizes web directory slashes', function () {
    SSH::fake();

    $this->actingAs($this->user);

    $this->post(route('sites.store', ['server' => $this->server]), [
        'type' => PHPBlank::id(),
        'domain' => 'example.com',
        'php_version' => '8.2',
        'web_directory' => '/public/',
        'user' => 'example',
    ])
        ->assertSessionDoesntHaveErrors();

    $this->assertDatabaseHas('sites', [
        'domain' => 'example.com',
        'web_directory' => 'public',
    ]);
});

test('create site normalizes root web directory', function () {
    SSH::fake();

    $this->actingAs($this->user);

    $this->post(route('sites.store', ['server' => $this->server]), [
        'type' => PHPBlank::id(),
        'domain' => 'example.com',
        'php_version' => '8.2',
        'web_directory' => '/',
        'user' => 'example',
    ])
        ->assertSessionDoesntHaveErrors();

    $this->assertDatabaseHas('sites', [
        'domain' => 'example.com',
        'web_directory' => null,
    ]);
});

test('create site rejects invalid web directory characters', function () {
    SSH::fake();

    $this->actingAs($this->user);

    $this->post(route('sites.store', ['server' => $this->server]), [
        'type' => PHPBlank::id(),
        'domain' => 'example.com',
        'php_version' => '8.2',
        'web_directory' => 'public@invalid!',
        'user' => 'example',
    ])
        ->assertSessionHasErrors(['web_directory']);

    $this->assertDatabaseMissing('sites', [
        'domain' => 'example.com',
    ]);
});

test('create site rejects directory traversal', function () {
    SSH::fake();

    $this->actingAs($this->user);

    $this->post(route('sites.store', ['server' => $this->server]), [
        'type' => PHPBlank::id(),
        'domain' => 'example.com',
        'php_version' => '8.2',
        'web_directory' => '../etc/passwd',
        'user' => 'example',
    ])
        ->assertSessionHasErrors(['web_directory']);

    $this->assertDatabaseMissing('sites', [
        'domain' => 'example.com',
    ]);
});

dataset('failure_create_data', /** @return array<int, array{0: array<string, mixed>}> */ function (): array {
    return [
        [
            [
                'type' => PHPBlank::id(),
                'domain' => 'example.com',
                'php_version' => '8.2',
                'web_directory' => 'public',
                'user' => 'a',
            ],
        ],
        [
            [
                'type' => PHPBlank::id(),
                'domain' => 'example.com',
                'php_version' => '8.2',
                'web_directory' => 'public',
                'user' => 'root',
            ],
        ],
        [
            [
                'type' => PHPBlank::id(),
                'domain' => 'example.com',
                'php_version' => '8.2',
                'web_directory' => 'public',
                'user' => 'vito',
            ],
        ],
        [
            [
                'type' => PHPBlank::id(),
                'domain' => 'example.com',
                'php_version' => '8.2',
                'web_directory' => 'public',
                'user' => '123',
            ],
        ],
        [
            [
                'type' => PHPBlank::id(),
                'domain' => 'example.com',
                'php_version' => '8.2',
                'web_directory' => 'public',
                'user' => 'qwertyuiopasdfghjklzxcvbnmqwertyu',
            ],
        ],
        [
            [
                'type' => PHPBlank::id(),
                'domain' => 'example.com',
                'php_version' => '8.2',
                'web_directory' => 'public',
                'user' => 'www-data',
            ],
        ],
        [
            [
                'type' => PHPBlank::id(),
                'domain' => 'example.com',
                'php_version' => '8.2',
                'web_directory' => 'public',
                'user' => 'mysql',
            ],
        ],
        [
            [
                'type' => PHPBlank::id(),
                'domain' => 'example.com',
                'php_version' => '8.2',
                'web_directory' => 'public',
                'user' => 'ubuntu',
            ],
        ],
    ];
});

dataset('create_data', /** @return array<int, array{0: array<string, mixed>}> */ function (): array {
    return vitoPestSiteCreateData();
});

dataset('create_failure_data', /** @return array<int, array{0: int}> */ function (): array {
    return [
        [401],
        [403],
        [404],
    ];
});

test('deleting a site removes its generated ssh key', function () {
    SSH::fake();
    Http::fake();
    $siteId = $this->site->id;

    app(DeleteSite::class)->delete($this->site, ['domain' => $this->site->domain]);

    expect(collect(SSH::getExecutedCommands())->contains(fn (string $command): bool => str_contains($command, "sudo -H -u 'vito'")
        && str_contains($command, '"$HOME/.ssh/site_'.$siteId.'"')
        && str_contains($command, "suffix='-site_".$siteId."'")))->toBeTrue();
    $this->assertDatabaseMissing('sites', ['id' => $siteId]);
});

test('deleting a site on a shared isolated user removes its generated ssh key and keeps the shared key', function () {
    SSH::fake();
    Http::fake();
    $siteA = Site::factory()->create([
        'server_id' => $this->server->id, 'user' => 'sharedkeys', 'domain' => 'key-a.test', 'path' => '/home/sharedkeys/key-a.test',
    ]);
    $siteB = Site::factory()->create([
        'server_id' => $this->server->id, 'user' => 'sharedkeys', 'domain' => 'key-b.test', 'path' => '/home/sharedkeys/key-b.test',
    ]);
    $siteA->isolatedUser->update(['ssh_key' => 'ssh-rsa shared-user-key']);
    expect($siteA->fresh()->getSshKeyName())->toBe('iuser_'.$siteA->isolated_user_id);

    app(DeleteSite::class)->delete($siteA->fresh(), ['domain' => $siteA->domain]);

    expect(collect(SSH::getExecutedCommands())->contains(fn (string $command): bool => str_contains($command, "sudo -H -u 'sharedkeys'")
        && str_contains($command, '"$HOME/.ssh/site_'.$siteA->id.'"')))->toBeTrue();
    SSH::assertNotExecutedContains('iuser_');
    SSH::assertNotExecutedContains('userdel');
    $this->assertDatabaseMissing('sites', ['id' => $siteA->id]);
    $this->assertDatabaseHas('sites', ['id' => $siteB->id]);
    $this->assertDatabaseHas('isolated_users', ['id' => $siteA->isolated_user_id]);
});

test('wordpress needs a mysql family database and a user of the same service', function (string $databaseOn, string $userOn, array $errors) {
    SSH::fake();
    Http::fake();
    $this->actingAs($this->user);
    $services = [
        'mysql' => $this->server->database(),
        'postgresql' => $this->server->services()->create(['type' => 'database', 'name' => 'postgresql', 'version' => '17', 'status' => ServiceStatus::READY, 'is_default' => 0]),
    ];

    $this->post(route('sites.store', ['server' => $this->server]), [
        'type' => Wordpress::id(),
        'domain' => 'example.com',
        'php_version' => '8.2',
        'title' => 'Example',
        'username' => 'admin',
        'email' => 'email@example.com',
        'password' => 'password',
        'database' => Database::factory()->create(['server_id' => $this->server->id, 'service_id' => $services[$databaseOn]->id])->id,
        'database_user' => DatabaseUser::factory()->create(['server_id' => $this->server->id, 'service_id' => $services[$userOn]->id])->id,
        'user' => 'example',
    ])->assertSessionHasErrors($errors);

    SSH::assertNotExecutedContains('wp --path');
})->with([
    'postgresql database' => ['postgresql', 'postgresql', ['database']],
    'user of another service' => ['mysql', 'postgresql', ['database_user']],
]);
