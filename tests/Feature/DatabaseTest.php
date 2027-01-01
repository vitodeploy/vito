<?php

use App\Actions\Database\CreateDatabase;
use App\Actions\Database\SyncDatabases;
use App\Actions\Database\SyncDatabaseUsers;
use App\Enums\DatabaseStatus;
use App\Enums\DatabaseUserStatus;
use App\Enums\ServiceStatus;
use App\Facades\SSH;
use App\Http\Resources\ServiceResource;
use App\Models\Database;
use App\Models\DatabaseUser;
use App\Models\Server;
use App\Models\ServerLog;
use App\Models\Service;
use App\Services\Database\Mysql;
use App\Services\Database\Postgresql;
use App\SSH\OS\AptSources;
use App\Support\Sql;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Queue;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia;

uses(RefreshDatabase::class);

test('create database', function () {
    $this->actingAs($this->user);

    SSH::fake();

    $this->post(route('databases.store', $this->server), [
        'name' => 'database',
        'charset' => 'utf8mb4',
        'collation' => 'utf8mb4_unicode_ci',
    ])->assertSessionDoesntHaveErrors();

    $this->assertDatabaseHas('databases', [
        'name' => 'database',
        'status' => DatabaseStatus::READY,
    ]);
});

test('deferred database creation rejects user options instead of discarding them', function (string $field, mixed $value) {
    SSH::fake();
    expect(fn () => app(CreateDatabase::class)->create($this->server, [
        'name' => 'deferred', 'charset' => 'utf8mb4', 'collation' => 'utf8mb4_unicode_ci', $field => $value,
    ], defer: true))->toThrow(ValidationException::class);
    $this->assertDatabaseMissing('databases', ['name' => 'deferred']);
    expect(SSH::getExecutedCommands())->toBeEmpty();
})->with([['user', true], ['existing_user_id', 1], ['username', 'ignored_user'], ['password', 'ignored_password']]);

test('create database with a hyphen in the name', function () {
    $this->actingAs($this->user);

    SSH::fake();

    $this->post(route('databases.store', $this->server), [
        'name' => 'my-database',
        'charset' => 'utf8mb4',
        'collation' => 'utf8mb4_unicode_ci',
    ])->assertSessionDoesntHaveErrors();

    $this->assertDatabaseHas('databases', [
        'name' => 'my-database',
        'status' => DatabaseStatus::READY,
    ]);

    SSH::assertExecutedContains('CREATE DATABASE IF NOT EXISTS `my-database`');
});

test('create database with user', function () {
    $this->actingAs($this->user);

    SSH::fake();

    $databaseUser = DatabaseUser::factory()->create([
        'server_id' => $this->server,
        'username' => 'user',
        'databases' => [],
        'status' => DatabaseUserStatus::READY,
    ]);

    $this->post(route('databases.store', $this->server), [
        'name' => 'database',
        'charset' => 'utf8mb4',
        'collation' => 'utf8mb4_unicode_ci',
        'user' => true,
        'existing_user_id' => $databaseUser->id,
    ])->assertSessionDoesntHaveErrors();

    $this->assertDatabaseHas('databases', [
        'name' => 'database',
        'status' => DatabaseStatus::READY,
    ]);

    $databaseUser->refresh();
    expect($databaseUser->databases)->toContain('database');
});

test('create database with existing user', function () {
    $this->actingAs($this->user);

    SSH::fake();

    Database::factory()->create([
        'server_id' => $this->server,
        'name' => 'existing_db',
        'status' => DatabaseStatus::READY,
    ]);

    $databaseUser = DatabaseUser::factory()->create([
        'server_id' => $this->server,
        'username' => 'existing_user',
        'databases' => ['existing_db'],
        'status' => DatabaseUserStatus::READY,
    ]);

    $this->post(route('databases.store', $this->server), [
        'name' => 'new_database',
        'charset' => 'utf8mb3',
        'collation' => 'utf8mb3_general_ci',
        'user' => true,
        'existing_user_id' => $databaseUser->id,
    ])->assertSessionDoesntHaveErrors();

    $this->assertDatabaseHas('databases', [
        'name' => 'new_database',
        'status' => DatabaseStatus::READY,
    ]);

    $databaseUser->refresh();
    expect($databaseUser->databases)->toContain('existing_db');
    expect($databaseUser->databases)->toContain('new_database');
});

test('create database keeps a change made to the existing user meanwhile', function () {
    $this->actingAs($this->user);

    SSH::fake();

    foreach (['kept_db', 'removed_db'] as $name) {
        Database::factory()->create(['server_id' => $this->server, 'name' => $name]);
    }
    $databaseUser = DatabaseUser::factory()->create([
        'server_id' => $this->server,
        'databases' => ['kept_db', 'removed_db'],
    ]);
    Database::created(fn () => DatabaseUser::query()->findOrFail($databaseUser->id)->update(['databases' => ['kept_db']]));

    $this->post(route('databases.store', $this->server), [
        'name' => 'new_database',
        'charset' => 'utf8mb3',
        'collation' => 'utf8mb3_general_ci',
        'user' => true,
        'existing_user_id' => $databaseUser->id,
    ])->assertSessionDoesntHaveErrors();

    expect($databaseUser->refresh()->databases)->toBe(['kept_db', 'new_database']);
});

test('see databases list', function () {
    $this->actingAs($this->user);

    Database::factory()->create([
        'server_id' => $this->server,
    ]);

    $this->get(route('databases', $this->server))
        ->assertSuccessful()
        ->assertInertia(fn (AssertableInertia $page) => $page->component('databases/index'));
});

test('delete database', function () {
    $this->actingAs($this->user);

    SSH::fake();

    /** @var Database $database */
    $database = Database::factory()->create([
        'server_id' => $this->server,
    ]);

    $this->delete(route('databases.destroy', [
        'server' => $this->server,
        'database' => $database,
    ]))->assertSessionDoesntHaveErrors();

    $this->assertSoftDeleted('databases', [
        'id' => $database->id,
    ]);
});

test('delete database with a hyphen in the name', function () {
    $this->actingAs($this->user);

    SSH::fake();

    /** @var Database $database */
    $database = Database::factory()->create([
        'server_id' => $this->server,
        'name' => 'my-database',
    ]);

    $this->delete(route('databases.destroy', [
        'server' => $this->server,
        'database' => $database,
    ]))->assertSessionDoesntHaveErrors();

    $this->assertSoftDeleted('databases', [
        'id' => $database->id,
    ]);

    SSH::assertExecutedContains('DROP DATABASE IF EXISTS `my-database`');
});

test('delete database keeps linked user databases a list', function () {
    $this->actingAs($this->user);

    SSH::fake();

    foreach (['db_one', 'db_two', 'db_three'] as $name) {
        Database::factory()->create([
            'server_id' => $this->server->id,
            'name' => $name,
        ]);
    }

    /** @var DatabaseUser $databaseUser */
    $databaseUser = DatabaseUser::factory()->create([
        'server_id' => $this->server->id,
        'databases' => ['db_one', 'db_two', 'db_three'],
    ]);

    /** @var Database $middle */
    $middle = Database::query()->where('name', 'db_two')->firstOrFail();

    $this->delete(route('databases.destroy', [
        'server' => $this->server,
        'database' => $middle,
    ]))->assertSessionDoesntHaveErrors();

    $databaseUser->refresh();

    expect($databaseUser->databases)->toBe(['db_one', 'db_three']);
    expect(json_encode($databaseUser->databases))->toBe('["db_one","db_three"]');

    $this->get(route('database-users', $this->server))
        ->assertSuccessful()
        ->assertInertia(function (AssertableInertia $page): void {
            $rows = $page->toArray()['props']['databaseUsers']['data'];

            expect(json_encode($rows[0]['databases']))->toBe('["db_one","db_three"]');
        });
});

test('sync databases', function () {
    $this->actingAs($this->user);

    SSH::fake();

    $this->patch(route('databases.sync', $this->server))
        ->assertSessionDoesntHaveErrors();
});

test('create postgresql database with icu collation', function () {
    $this->actingAs($this->user);

    vitoPestFeatureDatabaseTestUsePostgresql();

    SSH::fake();

    $this->post(route('databases.store', $this->server), [
        'name' => 'pg_database',
        'charset' => 'UTF8',
        'collation' => 'en-US-x-icu',
    ])->assertSessionDoesntHaveErrors();

    $this->assertDatabaseHas('databases', [
        'name' => 'pg_database',
        'collation' => 'en-US-x-icu',
        'status' => DatabaseStatus::READY,
    ]);
});

test('create database rejects malicious collation', function () {
    $this->actingAs($this->user);

    SSH::fake();

    $this->post(route('databases.store', $this->server), [
        'name' => 'database',
        'charset' => 'utf8mb4',
        'collation' => "x'; DROP DATABASE postgres; --",
    ])->assertSessionHasErrors('collation');

    $this->assertDatabaseMissing('databases', [
        'name' => 'database',
    ]);
});

test('postgresql create script applies collation locale', function () {
    $rendered = view('ssh.services.database.postgresql.create', [
        'name' => 'pg_database',
        'charset' => 'UTF8',
        'collation' => 'en-US-x-icu',
    ])->render();

    $this->assertStringContainsString('CREATE DATABASE', $rendered);
    $this->assertStringContainsString('LOCALE_PROVIDER', $rendered);
    $this->assertStringContainsString('\gexec', $rendered);
    $this->assertStringContainsString('en-US-x-icu', $rendered);
});

test('sync postgresql preserves icu collation', function () {
    $this->actingAs($this->user);

    vitoPestFeatureDatabaseTestUsePostgresql();

    Database::factory()->create([
        'server_id' => $this->server,
        'name' => 'pg_database',
        'charset' => 'UTF8',
        'collation' => 'af-NA-x-icu',
        'status' => DatabaseStatus::READY,
    ]);

    SSH::fake(<<<'EOD'
         database_name | charset | collation
        ---------------+---------+-------------
         pg_database   | UTF8    | af-NA-x-icu
        (1 row)
        EOD);

    $this->patch(route('databases.sync', $this->server))
        ->assertSessionDoesntHaveErrors();

    $this->assertDatabaseHas('databases', [
        'server_id' => $this->server->id,
        'name' => 'pg_database',
        'collation' => 'af-NA-x-icu',
    ]);
});

function vitoPestFeatureDatabaseTestUsePostgresql(): void
{
    test()->server->services()->where('type', Mysql::type())->delete();
    test()->server->services()->create([
        'type' => Postgresql::type(),
        'name' => Postgresql::id(),
        'version' => '15',
        'status' => ServiceStatus::READY,
    ]);
    test()->server->refresh();
}

test('database deletion rejects a database from another server', function () {
    $ssh = SSH::fake();
    Queue::fake();

    $otherServer = Server::factory()->create([
        'user_id' => $this->user->id,
        'project_id' => $this->server->project_id,
    ]);
    $service = $this->server->database()->replicate();
    $service->server_id = $otherServer->id;
    $service->save();
    $database = Database::factory()->create(['server_id' => $this->server->id]);

    $this->actingAs($this->user)->delete(route('databases.destroy', [
        'server' => $otherServer,
        'database' => $database,
    ]))->assertForbidden();

    $this->assertDatabaseHas('databases', [
        'id' => $database->id,
        'server_id' => $this->server->id,
        'deleted_at' => null,
    ]);
    expect($ssh->getExecutedCommands())->toBeEmpty();
    Queue::assertNothingPushed();
});

test('mysql install refuses a different apt candidate before touching an existing installation', function (string $version) {
    $rendered = view('ssh.services.database.mysql.install', ['version' => $version, 'aptSource' => AptSources::view($this->server, 'mysql', $version)])->render();

    expect($rendered)->toContain("mysql-{$version}-lts", "    {$version}.*) ;;", "VITO_SSH_ERROR: MySQL {$version} packages are not available")
        ->and(strpos($rendered, 'apt-cache policy mysql-server'))->toBeLessThan(strpos($rendered, 'sudo systemctl stop mysql'))
        ->and(strpos($rendered, 'sudo systemctl stop mysql'))->toBeLessThan(strpos($rendered, 'purge -y mysql-server'));
})->with(['8.4', '9.7']);

test('database scripts never contain a name the shell could read', function (string $engine, string $name) {
    $data = [
        ...array_fill_keys(['name', 'username', 'host', 'newHost', 'owner', 'database', 'charset', 'collation', 'password', 'newPassword'], $name),
        'path' => '/tmp/backup',
        'version' => '16',
        'permission' => 'write',
        'users' => [['username' => $name, 'permission' => 'write', 'owner' => $name]],
        'grantCreators' => [$name],
        'revokeCreators' => [$name],
        'scrubUsers' => [$name],
    ];

    $scripts = collect(File::files(resource_path("views/ssh/services/database/$engine")))
        ->map(fn (SplFileInfo $file): string => $file->getBasename('.blade.php'))
        ->reject(fn (string $script): bool => preg_match('/^(get-|install|uninstall|.*-networking)/', $script) === 1);

    expect($scripts)->toContain('create', 'create-user', 'update-user', 'delete-user', 'delete', 'backup', 'restore');

    foreach ($scripts as $script) {
        $rendered = (string) view("ssh.services.database.$engine.$script", $script === 'create' && $engine === 'postgresql' ? [...$data, 'charset' => 'UTF8', 'collation' => 'C'] : $data);
        $unquoted = str_replace([escapeshellarg($name), escapeshellarg(Sql::postgresConnection($name))], '', $rendered);

        expect($unquoted)->not->toContain($name, e($name));
    }
})->with(['mysql', 'mariadb', 'postgresql', 'clickhouse'])->with(['x$(touch /tmp/x)', 'x`touch /tmp/x`', 'x";touch /tmp/x;"', "x';touch /tmp/x;'", '--all-databases']);

test('database scripts quote names for sql', function (string $engine, string $drop, string $dropUser) {
    $ssh = SSH::fake();
    $name = 'a`b"c\'d\\e';

    foreach ([['delete', ['name' => $name]], ['delete-user', ['username' => $name, 'host' => '%']]] as [$script, $data]) {
        $ssh->exec(view("ssh.services.database.$engine.$script", $data));
    }

    SSH::assertExecutedContains($drop);
    SSH::assertExecutedContains($dropUser);
})->with([
    'mysql' => ['mysql', 'DROP DATABASE IF EXISTS `a``b"c\'d\\e`;', "DROP USER IF EXISTS 'a`b\"c''d\\\\e'@'%';"],
    'mariadb' => ['mariadb', 'DROP DATABASE IF EXISTS `a``b"c\'d\\e`;', "DROP USER IF EXISTS 'a`b\"c''d\\\\e'@'%';"],
    'postgresql' => ['postgresql', 'DROP DATABASE IF EXISTS "a`b""c\'d\\e";', 'DROP USER "a`b""c\'d\\e";'],
    'clickhouse' => ['clickhouse', 'DROP DATABASE IF EXISTS `a\\`b"c\'d\\\\e` SYNC', 'DROP USER IF EXISTS `a\\`b"c\'d\\\\e`'],
]);

test('sync keeps unusual names and never lists names with control characters', function () {
    $this->actingAs($this->user);

    SSH::fake("database_name\tcharset\tcollation\nmy shop.v2\tutf8mb4\tutf8mb4_general_ci");
    $this->patch(route('databases.sync', $this->server))->assertSessionDoesntHaveErrors();

    expect($this->server->databases()->pluck('name')->all())->toBe(['my shop.v2']);

    foreach (['mysql', 'mariadb', 'postgresql'] as $engine) {
        foreach (['get-db-list', 'get-users-list'] as $script) {
            expect((string) view("ssh.services.database.$engine.$script"))->toContain('[[:cntrl:]');
        }
    }
});

test('the owner of a postgresql database is quoted in privilege changes', function () {
    SSH::fake()->exec(view('ssh.services.database.postgresql.reconcile', [
        'database' => 'shop',
        'version' => '17',
        'users' => [['username' => 'app', 'permission' => 'admin', 'owner' => null]],
        'grantCreators' => ['postgres'],
        'revokeCreators' => ['postgres'],
        'scrubUsers' => ['app'],
    ]));

    SSH::assertExecutedContains("pg_catalog.format('ALTER DEFAULT PRIVILEGES FOR ROLE %I IN SCHEMA public GRANT ALL PRIVILEGES ON TABLES TO %I', pg_catalog.pg_get_userbyid(d.datdba), E'app')");
});

test('mysql and mariadb restores only run sql', function (string $engine) {
    $script = (string) view("ssh.services.database.$engine.restore", ['database' => 'app', 'path' => '/tmp/x.sql.gz']);

    expect($script)->toContain($engine.' --binary-mode -u root');
})->with(['mysql', 'mariadb']);

test('mariadb restores drop the sandbox line that some clients refuse in binary mode', function () {
    $script = (string) view('ssh.services.database.mariadb.restore', ['database' => 'app', 'path' => '/tmp/x.sql.gz']);

    expect($script)->toContain('gunzip -c "$2" | LC_ALL=C sed "1{/^\/\*M\{0,1\}!999999.- enable the sandbox mode/d}" | sudo');
});

function vitoPestFeatureDatabaseTestAddPostgresql(): Service
{
    return test()->server->services()->create([
        'type' => Postgresql::type(),
        'name' => Postgresql::id(),
        'version' => '17',
        'status' => ServiceStatus::READY,
        'is_default' => 0,
        'type_data' => [
            'charsets' => ['UTF8' => ['default' => null, 'list' => ['C', 'C.utf8', 'POSIX']]],
            'defaultCharset' => 'UTF8',
        ],
    ]);
}

test('create database on a chosen database service', function () {
    $this->actingAs($this->user);
    $postgresql = vitoPestFeatureDatabaseTestAddPostgresql();
    SSH::fake();

    $this->post(route('databases.store', $this->server), [
        'service_id' => $postgresql->id,
        'name' => 'pg_app',
        'charset' => 'UTF8',
        'collation' => 'C.utf8',
    ])->assertSessionDoesntHaveErrors();

    SSH::assertExecutedContains('sudo -u postgres psql');
    SSH::assertNotExecutedContains('sudo mysql');
    $this->assertDatabaseHas('databases', ['name' => 'pg_app', 'service_id' => $postgresql->id]);
});

test('create database without a service uses the default database service', function () {
    $this->actingAs($this->user);
    vitoPestFeatureDatabaseTestAddPostgresql();
    SSH::fake();

    $this->post(route('databases.store', $this->server), [
        'name' => 'my_app',
        'charset' => 'utf8mb4',
        'collation' => 'utf8mb4_unicode_ci',
    ])->assertSessionDoesntHaveErrors();

    SSH::assertExecutedContains('sudo mysql');
    $this->assertDatabaseHas('databases', ['name' => 'my_app', 'service_id' => $this->server->database()->id]);
});

test('create database rejects a service that is not a ready database service of the server', function () {
    $this->actingAs($this->user);
    $postgresql = vitoPestFeatureDatabaseTestAddPostgresql();
    $postgresql->update(['status' => ServiceStatus::STOPPED]);
    $redis = $this->server->services()->where('name', 'redis')->firstOrFail();
    SSH::fake();

    foreach ([$postgresql->id, $redis->id] as $serviceId) {
        $this->post(route('databases.store', $this->server), [
            'service_id' => $serviceId,
            'name' => 'nope',
            'charset' => 'UTF8',
            'collation' => 'C.utf8',
        ])->assertSessionHasErrors('service_id');
    }

    $this->assertDatabaseMissing('databases', ['name' => 'nope']);
});

test('create database cannot link a user of another database service', function () {
    $this->actingAs($this->user);
    $postgresql = vitoPestFeatureDatabaseTestAddPostgresql();
    SSH::fake();
    $mysqlUser = DatabaseUser::factory()->create(['server_id' => $this->server->id, 'username' => 'mysql_user']);

    $this->post(route('databases.store', $this->server), [
        'service_id' => $postgresql->id,
        'name' => 'pg_app',
        'charset' => 'UTF8',
        'collation' => 'C.utf8',
        'user' => true,
        'existing_user_id' => $mysqlUser->id,
    ])->assertSessionHasErrors('existing_user_id');
});

test('delete database on a mixed server only runs its own engine', function () {
    $this->actingAs($this->user);
    $postgresql = vitoPestFeatureDatabaseTestAddPostgresql();
    SSH::fake();
    $database = Database::factory()->create(['server_id' => $this->server->id, 'service_id' => $postgresql->id, 'name' => 'pg_app']);

    $this->delete(route('databases.destroy', ['server' => $this->server, 'database' => $database]))
        ->assertSessionDoesntHaveErrors();

    SSH::assertExecutedContains('sudo -u postgres psql');
    SSH::assertNotExecutedContains('sudo mysql');
    $this->assertSoftDeleted('databases', ['id' => $database->id]);
});

test('delete database without a database service is rejected', function () {
    $this->actingAs($this->user);
    SSH::fake();
    $database = Database::factory()->create(['server_id' => $this->server->id, 'service_id' => null]);

    $this->delete(route('databases.destroy', ['server' => $this->server, 'database' => $database]))
        ->assertSessionHasErrors('database');
});

test('sync assigns names across database services', function () {
    $mysql = $this->server->database();
    $postgresql = vitoPestFeatureDatabaseTestAddPostgresql();
    $postgresql->update(['type_data' => [...$postgresql->type_data, 'needs_sync' => ['databases', 'users']]]);
    $mariadb = $this->server->services()->create(['type' => 'database', 'name' => 'mariadb', 'version' => '11.4', 'status' => ServiceStatus::STOPPED, 'is_default' => 0]);
    Database::factory()->create(['server_id' => $this->server->id, 'service_id' => $mysql->id, 'name' => 'moved']);
    Database::factory()->create(['server_id' => $this->server->id, 'service_id' => $mysql->id, 'name' => 'both']);
    Database::factory()->create(['server_id' => $this->server->id, 'service_id' => null, 'name' => 'orphan']);
    Database::factory()->create(['server_id' => $this->server->id, 'service_id' => $mariadb->id, 'name' => 'stopped']);
    Database::factory()->create(['server_id' => $this->server->id, 'service_id' => $mariadb->id, 'name' => 'clash']);

    $decisions = collect(app(SyncDatabases::class)->assign($this->server, [
        $mysql->id => ['both'],
        $postgresql->id => ['moved', 'both', 'orphan', 'clash', 'fresh'],
    ]))->map(fn (array $decision): string => "{$decision['type']}:{$decision['name']}:{$decision['service_id']}")->all();

    expect($decisions)->toEqualCanonicalizing([
        "update:both:{$mysql->id}",
        "skip:both:{$postgresql->id}",
        "reassign:moved:{$postgresql->id}",
        "adopt:orphan:{$postgresql->id}",
        "skip:clash:{$postgresql->id}",
        "create:fresh:{$postgresql->id}",
    ]);
});

test('sync does not move a database to another engine unless a service still needs its first sync', function () {
    $mysql = $this->server->database();
    $postgresql = vitoPestFeatureDatabaseTestAddPostgresql();
    $database = Database::factory()->create(['server_id' => $this->server->id, 'service_id' => $mysql->id, 'name' => 'moved']);
    $syncDatabases = app(SyncDatabases::class);

    $decisions = $syncDatabases->assign($this->server, [$mysql->id => [], $postgresql->id => ['moved']]);
    $syncDatabases->applyOwnership($this->server, 'databases', $decisions);

    expect(collect($decisions)->map(fn (array $decision): string => "{$decision['type']}:{$decision['name']}:{$decision['service_id']}")->all())
        ->toBe(["skip:moved:{$postgresql->id}"])
        ->and($database->refresh()->service_id)->toBe($mysql->id)
        ->and(ServerLog::query()->where('server_id', $this->server->id)->where('type', 'sync-database-name-conflict')->count())->toBe(1);
});

test('a service that only still needs its user sync does not take over databases', function () {
    $mysql = $this->server->database();
    $postgresql = vitoPestFeatureDatabaseTestAddPostgresql();
    $postgresql->update(['type_data' => [...$postgresql->type_data, 'needs_sync' => ['users']]]);
    $database = Database::factory()->create(['server_id' => $this->server->id, 'service_id' => $mysql->id, 'name' => 'moved']);
    $syncDatabases = app(SyncDatabases::class);

    $decisions = $syncDatabases->assign($this->server, [$mysql->id => [], $postgresql->id => ['moved']]);
    $syncDatabases->applyOwnership($this->server, 'databases', $decisions);

    expect(array_column($decisions, 'type'))->toBe(['skip'])
        ->and($database->refresh()->service_id)->toBe($mysql->id)
        ->and(ServerLog::query()->where('server_id', $this->server->id)->where('type', 'sync-database-name-conflict')->count())->toBe(1);
});

test('installing a database service only syncs that service', function () {
    $postgresql = vitoPestFeatureDatabaseTestAddPostgresql();
    $postgresql->update(['status' => ServiceStatus::INSTALLING]);
    SSH::fake('');

    app(SyncDatabases::class)->sync($this->server, $postgresql);

    SSH::assertExecutedContains('sudo -u postgres psql');
    SSH::assertNotExecutedContains('sudo mysql');
});

test('deleting a database keeps the same name in users of another service', function () {
    $this->actingAs($this->user);
    $postgresql = vitoPestFeatureDatabaseTestAddPostgresql();
    SSH::fake();
    $database = Database::factory()->create(['server_id' => $this->server->id, 'name' => 'shared']);
    $mysqlUser = DatabaseUser::factory()->create(['server_id' => $this->server->id, 'databases' => ['shared']]);
    $pgUser = DatabaseUser::factory()->create(['server_id' => $this->server->id, 'service_id' => $postgresql->id, 'databases' => ['shared'], 'host' => '']);

    $this->delete(route('databases.destroy', ['server' => $this->server, 'database' => $database]))->assertSessionDoesntHaveErrors();

    expect($mysqlUser->refresh()->databases)->toBe([])
        ->and($pgUser->refresh()->databases)->toBe(['shared']);
});

test('sync never creates a row that clashes with a stopped service', function () {
    $this->actingAs($this->user);
    $mysql = $this->server->database();
    $mysql->update(['status' => ServiceStatus::STOPPED]);
    $postgresql = vitoPestFeatureDatabaseTestAddPostgresql();
    $stopped = Database::factory()->create(['server_id' => $this->server->id, 'service_id' => $mysql->id, 'name' => 'pg_database']);

    SSH::fake(<<<'EOD'
         database_name | charset | collation
        ---------------+---------+-------------
         pg_database   | UTF8    | C.utf8
         pg_other      | UTF8    | C.utf8
        (2 rows)
        EOD);

    app(SyncDatabases::class)->sync($this->server);

    expect($stopped->refresh()->service_id)->toBe($mysql->id)
        ->and($this->server->databases()->where('name', 'pg_database')->count())->toBe(1)
        ->and(ServerLog::query()->where('server_id', $this->server->id)->where('type', 'sync-database-name-conflict')->count())->toBe(1);
    $this->assertDatabaseHas('databases', ['name' => 'pg_other', 'service_id' => $postgresql->id]);
});

test('sync gives synced databases the service that holds them', function () {
    $this->actingAs($this->user);

    SSH::fake("database_name\tcharset\tcollation\nsynced_db\tutf8mb4\tutf8mb4_unicode_ci");

    $this->patch(route('databases.sync', $this->server))->assertSessionDoesntHaveErrors();

    $this->assertDatabaseHas('databases', ['name' => 'synced_db', 'service_id' => $this->server->database()->id]);
});

test('syncing databases and users clears the needs sync flag', function () {
    $postgresql = vitoPestFeatureDatabaseTestAddPostgresql();
    $postgresql->update(['type_data' => [...$postgresql->type_data, 'needs_sync' => ['databases', 'users']]]);
    SSH::fake('');

    app(SyncDatabases::class)->sync($this->server);
    expect($postgresql->refresh()->type_data['needs_sync'])->toBe(['users']);

    app(SyncDatabaseUsers::class)->sync($this->server);
    expect($postgresql->refresh()->type_data)->not->toHaveKey('needs_sync');
});

test('the needs sync flag stays while another database service is not synced', function () {
    $this->server->database()->update(['status' => ServiceStatus::STOPPED]);
    $postgresql = vitoPestFeatureDatabaseTestAddPostgresql();
    $postgresql->update(['type_data' => [...$postgresql->type_data, 'needs_sync' => ['databases', 'users']]]);
    SSH::fake('');

    app(SyncDatabases::class)->sync($this->server);
    app(SyncDatabaseUsers::class)->sync($this->server);

    expect($postgresql->refresh()->type_data['needs_sync'])->toBe(['databases', 'users']);
});

test('postgresql privilege reconcile leaves out users of another database service', function () {
    $this->actingAs($this->user);
    $postgresql = vitoPestFeatureDatabaseTestAddPostgresql();
    SSH::fake();
    Database::factory()->create(['server_id' => $this->server->id, 'service_id' => $postgresql->id, 'name' => 'app']);
    DatabaseUser::factory()->create(['server_id' => $this->server->id, 'username' => 'mysql_user', 'databases' => ['app']]);
    $pgUser = DatabaseUser::factory()->create(['server_id' => $this->server->id, 'service_id' => $postgresql->id, 'username' => 'pg_user', 'host' => '']);

    $this->put(route('database-users.link', ['server' => $this->server, 'databaseUser' => $pgUser]), ['databases' => ['app']])
        ->assertSessionDoesntHaveErrors();

    SSH::assertExecutedContains('pg_user');
    SSH::assertNotExecutedContains('mysql_user');
});

test('databases list shows the service column only with several database services', function () {
    $this->actingAs($this->user);

    $database = Database::factory()->create(['server_id' => $this->server]);

    $this->get(route('databases', $this->server))
        ->assertSuccessful()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('databases.columns', fn ($columns) => ! collect($columns)->contains('name', 'service'))
            ->where('databases.data.0.service_id', $database->service_id));

    $postgresql = vitoPestFeatureDatabaseTestAddPostgresql();
    Database::factory()->create(['server_id' => $this->server, 'service_id' => $postgresql->id]);

    $this->get(route('databases', $this->server))
        ->assertSuccessful()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('databases.columns', fn ($columns) => collect($columns)->contains('name', 'service'))
            ->where('databases.data', fn ($rows) => collect($rows)->pluck('service')->sort()->values()->all() === ['MySQL 8.4', 'PostgreSQL 17']));
});

test('databases json exposes the owning service', function () {
    $this->actingAs($this->user);

    $postgresql = vitoPestFeatureDatabaseTestAddPostgresql();
    Database::factory()->create(['server_id' => $this->server, 'service_id' => $postgresql->id, 'name' => 'pg_app']);

    $this->getJson(route('databases.json', $this->server))
        ->assertSuccessful()
        ->assertJsonFragment(['name' => 'pg_app', 'service_id' => $postgresql->id, 'service_name' => 'postgresql']);
});

test('database services endpoint lists every database service of the server', function () {
    $this->actingAs($this->user);

    $postgresql = vitoPestFeatureDatabaseTestAddPostgresql();

    $this->getJson(route('databases.services', $this->server))
        ->assertSuccessful()
        ->assertJsonCount(2)
        ->assertJsonFragment(['id' => $postgresql->id, 'name' => 'postgresql', 'uses_host' => false, 'is_default' => false])
        ->assertJsonFragment(['name' => 'mysql', 'uses_host' => true]);
});

test('server pages share the database services of the server', function () {
    $this->actingAs($this->user);

    $postgresql = vitoPestFeatureDatabaseTestAddPostgresql();

    $this->get(route('databases', $this->server))
        ->assertSuccessful()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->has('serverDatabaseServices', 2)
            ->where('serverDatabaseServices', fn ($services) => collect($services)->pluck('name')->sort()->values()->all() === ['mysql', 'postgresql'])
            ->where('serverDatabaseServices', fn ($services) => collect($services)->firstWhere('id', $postgresql->id) === [
                'id' => $postgresql->id,
                'server_id' => $this->server->id,
                'name' => 'postgresql',
                'version' => '17',
                'status' => 'ready',
                'is_default' => false,
                'uses_host' => false,
                'uses_charsets' => true,
                'default_charset' => 'UTF8',
            ]));
});

test('charsets and collations follow the requested database service', function () {
    $this->actingAs($this->user);

    $postgresql = vitoPestFeatureDatabaseTestAddPostgresql();

    $this->getJson(route('databases.charsets', ['server' => $this->server, 'service' => $postgresql->id]))
        ->assertSuccessful()
        ->assertExactJson(['UTF8']);

    $this->getJson(route('databases.collations', ['server' => $this->server, 'charset' => 'UTF8', 'service' => $postgresql->id]))
        ->assertSuccessful()
        ->assertExactJson(['default' => 'C.utf8', 'list' => ['C', 'C.utf8', 'POSIX']]);

    $this->getJson(route('databases.charsets', $this->server))
        ->assertSuccessful()
        ->assertExactJson(array_keys($this->server->database()->type_data['charsets']));
});

test('create database without a service is rejected when the default database service is not ready', function () {
    $this->actingAs($this->user);
    $this->server->database()->update(['status' => ServiceStatus::STOPPED]);
    SSH::fake();

    $this->post(route('databases.store', $this->server), [
        'name' => 'my_app',
        'charset' => 'utf8mb4',
        'collation' => 'utf8mb4_unicode_ci',
        'username' => 'my_user',
        'password' => 'password',
    ])->assertSessionHasErrors(['service_id' => 'The database service is not ready.']);

    $this->assertDatabaseMissing('databases', ['name' => 'my_app']);
    $this->assertDatabaseMissing('database_users', ['username' => 'my_user']);
    expect(SSH::getExecutedCommands())->toBeEmpty();
});

test('a database sync keeps type data that changed after the service was read', function () {
    $stale = $this->server->database();
    $this->server->services()->whereKey($stale->id)->update(['type_data' => json_encode(['needs_sync' => ['databases', 'users'], 'networking' => true])]);
    SSH::fake('');

    app(SyncDatabases::class)->sync($this->server, $stale);

    expect($stale->refresh()->type_data)->toMatchArray(['needs_sync' => ['users'], 'networking' => true])
        ->and($stale->type_data)->toHaveKeys(['charsets', 'defaultCharset']);
});

test('database services expose the default charset of their engine', function () {
    $this->actingAs($this->user);
    $this->server->database()->update(['type_data' => [
        'charsets' => [
            'utf8mb3' => ['default' => 'utf8mb3_general_ci', 'list' => ['utf8mb3_general_ci']],
            'utf8mb4' => ['default' => 'utf8mb4_0900_ai_ci', 'list' => ['utf8mb4_0900_ai_ci']],
        ],
        'defaultCharset' => 'utf8mb3',
    ]]);
    $postgresql = vitoPestFeatureDatabaseTestAddPostgresql();

    $services = collect($this->getJson(route('databases.services', $this->server))->assertOk()->json())->keyBy('name');

    expect($services['mysql']['default_charset'])->toBe('utf8mb4')
        ->and($services['postgresql']['default_charset'])->toBe('UTF8');
    $this->getJson(route('databases.collations', ['server' => $this->server, 'service' => $this->server->database()->id]))
        ->assertJson(['default' => 'utf8mb4_0900_ai_ci']);
});

test('collations are listed for a database service without a registered handler', function () {
    $this->actingAs($this->user);
    $service = $this->server->services()->create([
        'type' => 'database', 'name' => 'removed-plugin', 'version' => '1', 'status' => ServiceStatus::READY, 'is_default' => 0,
        'type_data' => ['charsets' => ['UTF8' => ['default' => 'b', 'list' => ['a', 'b']]]],
    ]);

    $this->getJson(route('databases.collations', ['server' => $this->server, 'charset' => 'UTF8', 'service' => $service->id]))
        ->assertSuccessful()
        ->assertExactJson(['default' => 'b', 'list' => ['a', 'b']]);
});

test('the default collation falls back to the first one when the engine default is not installed', function () {
    $postgresql = vitoPestFeatureDatabaseTestAddPostgresql();

    expect($postgresql->handler()->defaultCollation('UTF8'))->toBe('C.utf8')
        ->and($postgresql->handler()->defaultCollation('LATIN1'))->toBe('');

    $postgresql->update(['type_data' => ['charsets' => ['UTF8' => ['default' => null, 'list' => ['C', 'POSIX']]]]]);

    expect($postgresql->handler()->defaultCollation('UTF8'))->toBe('C');
});

test('a database service without its default charset falls back to the stored one', function () {
    expect($this->server->database()->handler()->defaultCharset())->toBe('utf8mb3');
});

function vitoPestFeatureDatabaseTestAddClickhouse(): Service
{
    return test()->server->services()->create([
        'type' => 'database',
        'name' => 'clickhouse',
        'version' => '26.8',
        'status' => ServiceStatus::READY,
        'is_default' => 0,
    ]);
}

test('create clickhouse database without a charset', function (array $input) {
    $this->actingAs($this->user);
    $clickhouse = vitoPestFeatureDatabaseTestAddClickhouse();
    SSH::fake();

    $this->post(route('databases.store', $this->server), ['service_id' => $clickhouse->id, 'name' => 'my-app', ...$input])
        ->assertSessionDoesntHaveErrors();

    $this->assertDatabaseHas('databases', ['name' => 'my-app', 'service_id' => $clickhouse->id, 'charset' => null, 'collation' => null]);
    SSH::assertExecutedContains('CREATE DATABASE `my-app`');
})->with([
    'nothing sent' => [[]],
    'sent values are ignored' => [['charset' => 'utf8mb4', 'collation' => 'utf8mb4_unicode_ci']],
]);

test('names that clickhouse reserves are refused on clickhouse only', function (string $name) {
    $this->actingAs($this->user);
    $clickhouse = vitoPestFeatureDatabaseTestAddClickhouse();
    SSH::fake();

    $this->post(route('databases.store', $this->server), ['service_id' => $clickhouse->id, 'name' => $name])
        ->assertSessionHasErrors('name');
    expect(SSH::getExecutedCommands())->toBeEmpty();

    $this->post(route('databases.store', $this->server), [
        'service_id' => $this->server->database()->id, 'name' => $name, 'charset' => 'utf8mb4', 'collation' => 'utf8mb4_unicode_ci',
    ])->assertSessionDoesntHaveErrors();
})->with(['default', 'system', 'information_schema', 'INFORMATION_SCHEMA']);

test('mysql still requires a charset and collation next to clickhouse', function () {
    $this->actingAs($this->user);
    vitoPestFeatureDatabaseTestAddClickhouse();
    SSH::fake();

    $this->post(route('databases.store', $this->server), ['service_id' => $this->server->database()->id, 'name' => 'app'])
        ->assertSessionHasErrors(['charset', 'collation']);
});

test('sync stores clickhouse databases without a charset', function () {
    $clickhouse = vitoPestFeatureDatabaseTestAddClickhouse();
    SSH::fake("[\"default\"]\n[\"events\"]\n[\"system\"]");

    app(SyncDatabases::class)->sync($this->server, $clickhouse);
    app(SyncDatabases::class)->sync($this->server, $clickhouse);

    expect($clickhouse->databases()->get(['name', 'charset', 'collation'])->toArray())->toBe([['name' => 'events', 'charset' => null, 'collation' => null]]);
});

test('database resources expose whether the engine uses charsets', function () {
    $this->actingAs($this->user);
    vitoPestFeatureDatabaseTestAddClickhouse();

    $services = collect($this->getJson(route('databases.services', $this->server))->assertOk()->json())->keyBy('name');
    $resource = (new ServiceResource($this->server->services()->where('name', 'clickhouse')->sole()))->toArray(request());

    expect($services['mysql']['uses_charsets'])->toBeTrue()
        ->and($services['clickhouse']['uses_charsets'])->toBeFalse()
        ->and($services['clickhouse']['default_charset'])->toBeNull()
        ->and($resource['uses_charsets'])->toBeFalse()
        ->and($resource['default_charset'])->toBeNull();
});

test('databases list hides the charset columns when no engine uses them', function () {
    $this->actingAs($this->user);
    $clickhouse = vitoPestFeatureDatabaseTestAddClickhouse();
    $hasCharset = fn (bool $expected) => fn (AssertableInertia $page) => $page
        ->where('databases.columns', fn ($columns) => collect($columns)->contains('name', 'charset') === $expected
            && collect($columns)->contains('name', 'collation') === $expected);

    $this->get(route('databases', $this->server))->assertInertia($hasCharset(true));
    $this->server->services()->where('type', 'database')->whereKeyNot($clickhouse->id)->delete();
    $this->get(route('databases', $this->server))->assertInertia($hasCharset(false));
});
