<?php

use App\Actions\Database\CreateDatabase;
use App\Enums\DatabaseStatus;
use App\Enums\DatabaseUserStatus;
use App\Enums\ServiceStatus;
use App\Facades\SSH;
use App\Models\Database;
use App\Models\DatabaseUser;
use App\Models\Server;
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
        ->and(strpos($rendered, 'sudo systemctl stop mysql'))->toBeLessThan(strpos($rendered, 'apt-get purge -y mysql-server'));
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
})->with(['mysql', 'mariadb', 'postgresql'])->with(['x$(touch /tmp/x)', 'x`touch /tmp/x`', 'x";touch /tmp/x;"', "x';touch /tmp/x;'", '--all-databases']);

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
