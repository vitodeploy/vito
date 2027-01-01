<?php

use App\Actions\Database\CreateDatabaseUser;
use App\Actions\Database\ValidateGrantDatabases;
use App\Enums\DatabaseStatus;
use App\Enums\DatabaseUserPermission;
use App\Enums\DatabaseUserStatus;
use App\Enums\ServiceStatus;
use App\Exceptions\SSHCommandError;
use App\Facades\SSH;
use App\Models\Database;
use App\Models\DatabaseUser;
use App\Models\EnvironmentAttachment;
use App\Models\Server;
use App\Models\Service;
use App\Services\Database\Mysql;
use App\Services\Database\Postgresql;
use App\Support\Sql;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia;

uses(RefreshDatabase::class);

test('create database user', function () {
    $this->actingAs($this->user);

    SSH::fake();

    $this->post(route('database-users.store', [
        'server' => $this->server,
    ]), [
        'username' => 'user',
        'password' => 'password',
    ])
        ->assertSessionDoesntHaveErrors();

    $this->assertDatabaseHas('database_users', [
        'username' => 'user',
        'status' => DatabaseUserStatus::READY,
    ]);
});

test('create database user with remote', function () {
    $this->actingAs($this->user);

    SSH::fake();

    $this->post(route('database-users.store', [
        'server' => $this->server,
    ]), [
        'username' => 'user',
        'password' => 'password',
        'remote' => true,
        'host' => '%',
    ])
        ->assertSessionDoesntHaveErrors();

    $this->assertDatabaseHas('database_users', [
        'username' => 'user',
        'host' => '%',
        'status' => DatabaseUserStatus::READY,
    ]);
});

test('see database users list', function () {
    $this->actingAs($this->user);

    DatabaseUser::factory()->create([
        'server_id' => $this->server,
    ]);

    $this->get(route('database-users', $this->server))
        ->assertSuccessful()
        ->assertInertia(fn (AssertableInertia $page) => $page->component('database-users/index'));
});

test('delete database user', function () {
    $this->actingAs($this->user);

    SSH::fake();

    $databaseUser = DatabaseUser::factory()->create([
        'server_id' => $this->server,
    ]);

    $this->delete(route('database-users.destroy', [
        'server' => $this->server,
        'databaseUser' => $databaseUser,
    ]))->assertSessionDoesntHaveErrors();

    $this->assertDatabaseMissing('database_users', [
        'id' => $databaseUser->id,
    ]);
});

test('unlink database', function () {
    $this->actingAs($this->user);

    SSH::fake();

    $databaseUser = DatabaseUser::factory()->create([
        'server_id' => $this->server,
    ]);

    $this->put(route('database-users.link', [
        'server' => $this->server,
        'databaseUser' => $databaseUser,
    ]), [
        'databases' => [],
    ])->assertSessionDoesntHaveErrors();

    $this->assertDatabaseHas('database_users', [
        'username' => $databaseUser->username,
        'databases' => $this->castAsJson([]),
    ]);
});

test('update database user password', function () {
    $this->actingAs($this->user);

    SSH::fake();

    $databaseUser = DatabaseUser::factory()->create([
        'server_id' => $this->server,
        'password' => 'old_password',
    ]);

    $this->put(route('database-users.update', [
        'server' => $this->server,
        'databaseUser' => $databaseUser,
    ]), [
        'password' => 'new_password',
        'permission' => $databaseUser->permission->value,
    ])->assertSessionDoesntHaveErrors();

    $databaseUser->refresh();

    expect($databaseUser->password)->toEqual('new_password');
});

test('mysql family database user passwords with special characters reach the server unchanged', function (string $engine) {
    $this->actingAs($this->user);

    $this->server->services()->where('type', Mysql::type())->update(['name' => $engine]);
    $this->server->refresh();

    SSH::fake();

    $password = <<<'TXT'
    pä&b<c>"d'e$f`g\h!i@j#k%l m
    TXT;

    $this->post(route('database-users.store', ['server' => $this->server]), [
        'username' => 'user',
        'password' => $password,
    ])->assertSessionDoesntHaveErrors();

    $sql = <<<'SQL'
    CREATE USER IF NOT EXISTS 'user'@'localhost' IDENTIFIED BY 'pä&b<c>\"d\'e$f`g\\h!i@j#k%l m';
    SQL;
    SSH::assertExecutedContains('echo '.base64_encode($sql).' | base64 -d | sudo '.$engine.';');

    $this->put(route('database-users.update', [
        'server' => $this->server,
        'databaseUser' => DatabaseUser::query()->where('username', 'user')->sole(),
    ]), [
        'password' => $password.'2',
        'permission' => DatabaseUserPermission::ADMIN->value,
    ])->assertSessionDoesntHaveErrors();

    $sql = <<<'SQL'
    ALTER USER 'user'@'localhost' IDENTIFIED BY 'pä&b<c>\"d\'e$f`g\\h!i@j#k%l m2';
    SQL;
    SSH::assertExecutedContains('echo '.base64_encode($sql).' | base64 -d | sudo '.$engine.';');
})->with(['mysql', 'mariadb']);

test('database user passwords with control characters are rejected', function (string $password) {
    $this->actingAs($this->user);

    SSH::fake();

    $this->post(route('database-users.store', ['server' => $this->server]), [
        'username' => 'user',
        'password' => $password,
    ])->assertSessionHasErrors('password');

    $databaseUser = DatabaseUser::factory()->create(['server_id' => $this->server]);

    $this->put(route('database-users.update', [
        'server' => $this->server,
        'databaseUser' => $databaseUser,
    ]), [
        'password' => $password,
        'permission' => $databaseUser->permission->value,
    ])->assertSessionHasErrors('password');

    SSH::assertNotExecutedContains('IDENTIFIED BY');
})->with([
    'null byte' => ["secret\0password"],
    'newline' => ["secret\npassword"],
]);

test('postgresql database user passwords with special characters reach the server unchanged', function () {
    $this->actingAs($this->user);

    vitoPestFeatureDatabaseUserTestUsePostgresql();

    SSH::fake();

    $password = <<<'TXT'
    pä&b<c>"d'e$f`g\h!i@j#k%l m
    TXT;

    $this->post(route('database-users.store', ['server' => $this->server]), [
        'username' => 'user',
        'password' => $password,
    ])->assertSessionDoesntHaveErrors();

    $sql = <<<'SQL'
    CREATE ROLE "user" WITH LOGIN PASSWORD E'pä&b<c>"d''e$f`g\\h!i@j#k%l m';

    SQL;
    SSH::assertExecutedContains('echo '.base64_encode($sql).' | base64 -d | sudo -u postgres psql');

    $this->put(route('database-users.update', [
        'server' => $this->server,
        'databaseUser' => DatabaseUser::query()->where('username', 'user')->sole(),
    ]), [
        'password' => $password.'2',
        'permission' => DatabaseUserPermission::ADMIN->value,
    ])->assertSessionDoesntHaveErrors();

    $sql = <<<'SQL'
    ALTER ROLE "user" WITH PASSWORD E'pä&b<c>"d''e$f`g\\h!i@j#k%l m2';

    SQL;
    SSH::assertExecutedContains('echo '.base64_encode($sql).' | base64 -d | sudo -u postgres psql');
});

test('update database user host', function () {
    $this->actingAs($this->user);

    SSH::fake();

    $databaseUser = DatabaseUser::factory()->create([
        'server_id' => $this->server,
        'host' => 'localhost',
    ]);

    $this->put(route('database-users.update', [
        'server' => $this->server,
        'databaseUser' => $databaseUser,
    ]), [
        'remote' => true,
        'host' => '%',
        'permission' => $databaseUser->permission->value,
    ])->assertSessionDoesntHaveErrors();

    $this->assertDatabaseHas('database_users', [
        'id' => $databaseUser->id,
        'host' => '%',
    ]);
});

test('update database user password and host', function () {
    $this->actingAs($this->user);

    SSH::fake();

    $databaseUser = DatabaseUser::factory()->create([
        'server_id' => $this->server,
        'password' => 'old_password',
        'host' => 'localhost',
    ]);

    $this->put(route('database-users.update', [
        'server' => $this->server,
        'databaseUser' => $databaseUser,
    ]), [
        'password' => 'new_password',
        'remote' => true,
        'host' => '192.168.1.1',
        'permission' => $databaseUser->permission->value,
    ])->assertSessionDoesntHaveErrors();

    $databaseUser->refresh();

    expect($databaseUser->password)->toEqual('new_password');
    expect($databaseUser->host)->toEqual('192.168.1.1');
});

test('create database user with admin permission', function () {
    $this->actingAs($this->user);

    SSH::fake();

    $this->post(route('database-users.store', [
        'server' => $this->server,
    ]), [
        'username' => 'user',
        'password' => 'password',
        'permission' => 'admin',
    ])
        ->assertSessionDoesntHaveErrors();

    $this->assertDatabaseHas('database_users', [
        'username' => 'user',
        'permission' => 'admin',
        'status' => DatabaseUserStatus::READY,
    ]);
});

test('create database user with write permission', function () {
    $this->actingAs($this->user);

    SSH::fake();

    $this->post(route('database-users.store', [
        'server' => $this->server,
    ]), [
        'username' => 'user',
        'password' => 'password',
        'permission' => 'write',
    ])
        ->assertSessionDoesntHaveErrors();

    $this->assertDatabaseHas('database_users', [
        'username' => 'user',
        'permission' => 'write',
        'status' => DatabaseUserStatus::READY,
    ]);
});

test('create database user with read permission', function () {
    $this->actingAs($this->user);

    SSH::fake();

    $this->post(route('database-users.store', [
        'server' => $this->server,
    ]), [
        'username' => 'user',
        'password' => 'password',
        'permission' => 'read',
    ])
        ->assertSessionDoesntHaveErrors();

    $this->assertDatabaseHas('database_users', [
        'username' => 'user',
        'permission' => 'read',
        'status' => DatabaseUserStatus::READY,
    ]);
});

test('update database user permission', function () {
    $this->actingAs($this->user);

    SSH::fake();

    $database = Database::factory()->create([
        'server_id' => $this->server,
        'name' => 'test_db',
    ]);

    $databaseUser = DatabaseUser::factory()->create([
        'server_id' => $this->server,
        'permission' => 'admin',
        'databases' => ['test_db'],
    ]);

    $this->put(route('database-users.update', [
        'server' => $this->server,
        'databaseUser' => $databaseUser,
    ]), [
        'permission' => 'read',
    ])->assertSessionDoesntHaveErrors();

    $databaseUser->refresh();

    expect($databaseUser->permission)->toEqual(DatabaseUserPermission::READ);
});

test('a user with a database that vito does not know keeps its grants', function (array $input) {
    $this->actingAs($this->user);

    SSH::fake();

    Database::factory()->create(['server_id' => $this->server, 'name' => 'my_db']);

    $databaseUser = DatabaseUser::factory()->create([
        'server_id' => $this->server,
        'host' => 'localhost',
        'permission' => 'admin',
        'databases' => ['my_db', 'tenant_%', 'my\\\\_db'],
    ]);
    $attributes = $databaseUser->refresh()->getAttributes();

    $this->put(route('database-users.update', [
        'server' => $this->server,
        'databaseUser' => $databaseUser,
    ]), ['password' => 'new_password', ...$input])
        ->assertSessionHasErrors(['permission' => 'Vito does not know these databases of the user: tenant_%, my\\\\_db. Sync the databases and the database users, or link the user to its databases again.']);

    expect($databaseUser->refresh()->getAttributes())->toBe($attributes)
        ->and(SSH::getExecutedCommands())->toBe([]);

    $this->put(route('database-users.update', [
        'server' => $this->server,
        'databaseUser' => $databaseUser,
    ]), ['password' => 'new_password', 'permission' => 'admin'])->assertSessionDoesntHaveErrors();
})->with([
    'permission' => [['permission' => 'read']],
    'host' => [['permission' => 'admin', 'remote' => true, 'host' => '%']],
]);

test('creating a database for an existing user does not check the databases it already has', function (string $other, bool $known) {
    $this->actingAs($this->user);

    SSH::fake();

    if ($known) {
        Database::factory()->create(['server_id' => $this->server, 'name' => $other]);
    }

    $databaseUser = DatabaseUser::factory()->create([
        'server_id' => $this->server,
        'username' => 'app',
        'host' => 'localhost',
        'permission' => 'admin',
        'databases' => [$other],
    ]);

    $this->post(route('databases.store', ['server' => $this->server]), [
        'name' => 'newdb',
        'charset' => 'utf8mb4',
        'collation' => 'utf8mb4_unicode_ci',
        'user' => true,
        'existing_user_id' => $databaseUser->id,
    ])->assertSessionDoesntHaveErrors();

    expect($databaseUser->refresh()->databases)->toBe(array_values(array_unique([$other, 'newdb'])))
        ->and(SSH::getExecutedCommands())->toHaveCount(2);
    SSH::assertExecutedContains("GRANT ALL PRIVILEGES ON `newdb`.* TO 'app'@'localhost'");
    SSH::assertNotExecutedContains('REVOKE ALL PRIVILEGES, GRANT OPTION FROM');
})->with([
    'a pattern' => ['tenant_%', false],
    'a deleted database' => ['old_db', false],
    'the name of the new database' => ['newdb', false],
    'a name too long to grant' => [str_repeat('a', 63).'%', true],
]);

test('sync database users creates rows per host for mysql', function () {
    $this->actingAs($this->user);

    $mysqlFakeOutput = implode("\n", [
        "User\tHost\tPrivileges",
        "app\tlocalhost\tappdb",
        "app\t127.0.0.1\tappdb\tdevdb",
        "monitor\tlocalhost\tsys\tperformance_schema",
    ]);

    SSH::fake($mysqlFakeOutput);

    $this->patch(route('database-users.sync', ['server' => $this->server]))
        ->assertSessionDoesntHaveErrors();

    expect(DatabaseUser::query()->where('username', 'monitor')->sole()->databases)->toBe([]);

    $this->assertDatabaseHas('database_users', [
        'server_id' => $this->server->id,
        'username' => 'app',
        'host' => 'localhost',
        'databases' => $this->castAsJson(['appdb']),
    ]);

    $this->assertDatabaseHas('database_users', [
        'server_id' => $this->server->id,
        'username' => 'app',
        'host' => '127.0.0.1',
        'databases' => $this->castAsJson(['appdb', 'devdb']),
    ]);

    expect(DatabaseUser::where('server_id', $this->server->id)->where('username', 'app')->count())->toBe(2);
});

test('sync database users is idempotent for mysql multi host', function () {
    $this->actingAs($this->user);

    $mysqlFakeOutput = implode("\n", [
        "User\tHost\tPrivileges",
        "app\tlocalhost\tappdb",
        "app\t127.0.0.1\tappdb\tdevdb",
    ]);

    SSH::fake($mysqlFakeOutput);

    $this->patch(route('database-users.sync', ['server' => $this->server]));
    $this->patch(route('database-users.sync', ['server' => $this->server]));

    expect(DatabaseUser::where('server_id', $this->server->id)->where('username', 'app')->count())->toBe(2);
});

test('sync database users gives clickhouse users the permission their grants give and never raises it', function () {
    $this->actingAs($this->user);

    $this->server->services()->where('type', Mysql::type())->delete();
    $this->server->services()->create([
        'type' => 'database',
        'name' => 'clickhouse',
        'version' => '26.8',
        'status' => ServiceStatus::READY,
    ]);
    $this->server->refresh();

    DatabaseUser::factory()->create([
        'server_id' => $this->server->id,
        'service_id' => $this->server->database()->id,
        'username' => 'existing',
        'host' => 'localhost',
        'databases' => [],
        'permission' => 'write',
    ]);
    DatabaseUser::factory()->create([
        'server_id' => $this->server->id,
        'service_id' => $this->server->database()->id,
        'username' => 'unlinked',
        'host' => 'localhost',
        'databases' => [],
        'permission' => 'admin',
    ]);
    DatabaseUser::factory()->create([
        'server_id' => $this->server->id,
        'service_id' => $this->server->database()->id,
        'username' => 'raised',
        'host' => 'localhost',
        'databases' => ['events'],
        'permission' => 'read',
    ]);

    SSH::fake(implode("\n", [
        '["reader", "", ["events"], "read"]',
        '["writer", "", ["events"], "write"]',
        '["owner", "", ["events"], "admin"]',
        '["existing", "", ["events"], "read"]',
        '["unlinked", "", [], "read"]',
        '["raised", "", ["events"], "admin"]',
    ]));

    $this->patch(route('database-users.sync', ['server' => $this->server]));

    foreach (['reader' => 'read', 'writer' => 'write', 'owner' => 'admin', 'existing' => 'read', 'unlinked' => 'admin', 'raised' => 'read'] as $username => $permission) {
        $this->assertDatabaseHas('database_users', [
            'server_id' => $this->server->id,
            'username' => $username,
            'permission' => $permission,
        ]);
    }
});

test('sync database users does not duplicate postgresql rows', function () {
    $this->actingAs($this->user);

    $this->server->services()->where('type', Mysql::type())->delete();
    $this->server->services()->create([
        'type' => Postgresql::type(),
        'name' => Postgresql::id(),
        'version' => '15',
        'status' => ServiceStatus::READY,
    ]);
    $this->server->refresh();

    DatabaseUser::factory()->create([
        'server_id' => $this->server->id,
        'username' => 'appuser',
        'host' => 'localhost',
        'databases' => [],
    ]);

    $pgFakeOutput = implode("\n", [
        ' username | host | databases',
        '----------+------+-----------',
        ' appuser  |      | appdb',
        '(1 row)',
    ]);

    SSH::fake($pgFakeOutput);

    $this->patch(route('database-users.sync', ['server' => $this->server]));
    $this->patch(route('database-users.sync', ['server' => $this->server]));

    expect(DatabaseUser::where('server_id', $this->server->id)->where('username', 'appuser')->count())->toBe(1);

    $this->assertDatabaseHas('database_users', [
        'server_id' => $this->server->id,
        'username' => 'appuser',
        'host' => 'localhost',
        'databases' => $this->castAsJson(['appdb']),
    ]);
});

test('a synced user keeps a database name with a comma and can be linked and deleted', function (string $engine, string $output) {
    $this->actingAs($this->user);

    if ($engine === 'postgresql') {
        vitoPestFeatureDatabaseUserTestUsePostgresql();
    }

    Database::factory()->create(['server_id' => $this->server, 'name' => 'my shop, v2']);

    $databaseUser = DatabaseUser::factory()->create([
        'server_id' => $this->server,
        'username' => 'app',
        'host' => $engine === 'postgresql' ? '' : 'localhost',
        'databases' => ['my shop', 'v2'],
    ]);

    SSH::fake($output);

    $this->patch(route('database-users.sync', ['server' => $this->server]))
        ->assertSessionDoesntHaveErrors();

    expect($databaseUser->refresh()->databases)->toBe(['my shop, v2']);

    $this->put(route('database-users.link', [
        'server' => $this->server,
        'databaseUser' => $databaseUser,
    ]), ['databases' => ['my shop, v2']])->assertSessionDoesntHaveErrors();

    expect($databaseUser->refresh()->databases)->toBe(['my shop, v2']);

    if ($engine === 'postgresql') {
        SSH::assertExecutedContains(escapeshellarg(Sql::postgresConnection('my shop, v2')));
    }

    $this->delete(route('database-users.destroy', [
        'server' => $this->server,
        'databaseUser' => $databaseUser,
    ]))->assertSessionDoesntHaveErrors();

    $this->assertDatabaseMissing('database_users', ['id' => $databaseUser->id]);
})->with([
    'mysql' => ['mysql', "User\tHost\tPrivileges\napp\tlocalhost\tmy shop, v2\tperformance\\_schema"],
    'postgresql' => ['postgresql', " username | host | databases\n----------+------+-----------\n app      |      | template1|my shop, v2|postgres\n(1 row)"],
]);

test('create database user same username different host succeeds', function () {
    $this->actingAs($this->user);

    SSH::fake();

    DatabaseUser::factory()->create([
        'server_id' => $this->server,
        'username' => 'app',
        'host' => 'localhost',
    ]);

    $this->post(route('database-users.store', ['server' => $this->server]), [
        'username' => 'app',
        'password' => 'password',
        'remote' => true,
        'host' => '10.0.0.1',
    ])->assertSessionDoesntHaveErrors();

    $this->assertDatabaseHas('database_users', [
        'server_id' => $this->server->id,
        'username' => 'app',
        'host' => '10.0.0.1',
    ]);

    expect(DatabaseUser::where('server_id', $this->server->id)->where('username', 'app')->count())->toBe(2);
});

test('create database user duplicate username and host fails', function () {
    $this->actingAs($this->user);

    SSH::fake();

    DatabaseUser::factory()->create([
        'server_id' => $this->server,
        'username' => 'app',
        'host' => '%',
    ]);

    $this->post(route('database-users.store', ['server' => $this->server]), [
        'username' => 'app',
        'password' => 'password',
        'remote' => true,
        'host' => '%',
    ])->assertSessionHasErrors(['username' => 'A database user with this username and host already exists.']);

    expect(DatabaseUser::where('server_id', $this->server->id)->where('username', 'app')->count())->toBe(1);
});

test('create database user duplicate username fails for postgresql', function () {
    $this->actingAs($this->user);

    vitoPestFeatureDatabaseUserTestUsePostgresql();

    SSH::fake();

    DatabaseUser::factory()->create([
        'server_id' => $this->server,
        'username' => 'appuser',
        'host' => 'localhost',
    ]);

    $this->post(route('database-users.store', ['server' => $this->server]), [
        'username' => 'appuser',
        'password' => 'password',
    ])->assertSessionHasErrors(['username' => 'A database user with this username already exists.']);

    expect(DatabaseUser::where('server_id', $this->server->id)->where('username', 'appuser')->count())->toBe(1);
});

test('update database user host collision fails', function () {
    $this->actingAs($this->user);

    SSH::fake();

    DatabaseUser::factory()->create([
        'server_id' => $this->server,
        'username' => 'app',
        'host' => '10.0.0.1',
    ]);

    $databaseUser = DatabaseUser::factory()->create([
        'server_id' => $this->server,
        'username' => 'app',
        'host' => 'localhost',
    ]);

    $this->put(route('database-users.update', [
        'server' => $this->server,
        'databaseUser' => $databaseUser,
    ]), [
        'remote' => true,
        'host' => '10.0.0.1',
        'permission' => $databaseUser->permission->value,
    ])->assertSessionHasErrors('host');

    $this->assertDatabaseHas('database_users', [
        'id' => $databaseUser->id,
        'host' => 'localhost',
    ]);
});

test('create database user rejects malicious host', function () {
    $this->actingAs($this->user);

    SSH::fake();

    $this->post(route('database-users.store', ['server' => $this->server]), [
        'username' => 'user',
        'password' => 'password',
        'remote' => true,
        'host' => '$(touch /tmp/pwn)',
    ])->assertSessionHasErrors('host');

    $this->assertDatabaseMissing('database_users', [
        'username' => 'user',
    ]);
});

test('create database user with empty host defaults to localhost', function () {
    $this->actingAs($this->user);

    SSH::fake();

    $this->post(route('database-users.store', ['server' => $this->server]), [
        'username' => 'user',
        'password' => 'password',
        'remote' => false,
        'host' => '',
    ])->assertSessionDoesntHaveErrors();

    $this->assertDatabaseHas('database_users', [
        'username' => 'user',
        'host' => 'localhost',
    ]);
});

test('update synced postgresql user with empty host succeeds', function () {
    $this->actingAs($this->user);

    vitoPestFeatureDatabaseUserTestUsePostgresql();

    SSH::fake();

    $databaseUser = DatabaseUser::factory()->create([
        'server_id' => $this->server,
        'username' => 'appuser',
        'host' => '',
        'permission' => 'admin',
    ]);

    $this->put(route('database-users.update', [
        'server' => $this->server,
        'databaseUser' => $databaseUser,
    ]), [
        'remote' => true,
        'host' => '',
        'permission' => 'read',
    ])->assertSessionDoesntHaveErrors();

    $databaseUser->refresh();

    expect($databaseUser->permission)->toEqual(DatabaseUserPermission::READ);
    expect($databaseUser->host)->toBe('');
});

test('database users index shows host column for mysql', function () {
    $this->actingAs($this->user);

    $this->get(route('database-users', $this->server))
        ->assertSuccessful()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('database-users/index')
            ->where('databaseUsers.columns', fn ($columns) => collect($columns)->contains(
                fn ($column) => ($column['name'] ?? null) === 'host' && empty($column['hidden'])
            ))
        );
});

test('database users index hides host column for postgresql', function () {
    $this->actingAs($this->user);

    vitoPestFeatureDatabaseUserTestUsePostgresql();

    $this->get(route('database-users', $this->server))
        ->assertSuccessful()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('database-users/index')
            ->where('databaseUsers.columns', fn ($columns) => collect($columns)->doesntContain(
                fn ($column) => ($column['name'] ?? null) === 'host' && empty($column['hidden'])
            ))
        );
});

test('postgresql multiple admins get cross default privileges', function () {
    $this->actingAs($this->user);

    vitoPestFeatureDatabaseUserTestUsePostgresql();

    SSH::fake();

    Database::factory()->create(['server_id' => $this->server, 'name' => 'app']);

    $adminA = DatabaseUser::factory()->create([
        'server_id' => $this->server,
        'username' => 'admin_a',
        'permission' => 'admin',
        'host' => '',
    ]);
    $this->put(route('database-users.link', [
        'server' => $this->server,
        'databaseUser' => $adminA,
    ]), ['databases' => ['app']])->assertSessionDoesntHaveErrors();

    $adminB = DatabaseUser::factory()->create([
        'server_id' => $this->server,
        'username' => 'admin_b',
        'permission' => 'admin',
        'host' => '',
    ]);
    $this->put(route('database-users.link', [
        'server' => $this->server,
        'databaseUser' => $adminB,
    ]), ['databases' => ['app']])->assertSessionDoesntHaveErrors();

    SSH::assertExecutedContains('ALTER DEFAULT PRIVILEGES FOR ROLE "admin_a" IN SCHEMA public GRANT ALL PRIVILEGES ON TABLES TO "admin_b"');
    SSH::assertExecutedContains('ALTER DEFAULT PRIVILEGES FOR ROLE "admin_b" IN SCHEMA public GRANT ALL PRIVILEGES ON TABLES TO "admin_a"');
});

test('postgresql write user is a creator with write default privileges', function () {
    $this->actingAs($this->user);

    vitoPestFeatureDatabaseUserTestUsePostgresql();

    SSH::fake();

    Database::factory()->create(['server_id' => $this->server, 'name' => 'app']);

    $admin = DatabaseUser::factory()->create([
        'server_id' => $this->server,
        'username' => 'admin_a',
        'permission' => 'admin',
        'host' => '',
    ]);
    $this->put(route('database-users.link', [
        'server' => $this->server,
        'databaseUser' => $admin,
    ]), ['databases' => ['app']])->assertSessionDoesntHaveErrors();

    $writer = DatabaseUser::factory()->create([
        'server_id' => $this->server,
        'username' => 'writer',
        'permission' => 'write',
        'host' => '',
    ]);
    $this->put(route('database-users.link', [
        'server' => $this->server,
        'databaseUser' => $writer,
    ]), ['databases' => ['app']])->assertSessionDoesntHaveErrors();

    SSH::assertExecutedContains('ALTER DEFAULT PRIVILEGES FOR ROLE "admin_a" IN SCHEMA public GRANT SELECT, INSERT, UPDATE, DELETE, REFERENCES, TRIGGER ON TABLES TO "writer"');
    SSH::assertExecutedContains('ALTER DEFAULT PRIVILEGES FOR ROLE "writer" IN SCHEMA public GRANT ALL PRIVILEGES ON TABLES TO "admin_a"');
});

test('postgresql read user is not a creator but is granted', function () {
    $this->actingAs($this->user);

    vitoPestFeatureDatabaseUserTestUsePostgresql();

    SSH::fake();

    Database::factory()->create(['server_id' => $this->server, 'name' => 'app']);

    $admin = DatabaseUser::factory()->create([
        'server_id' => $this->server,
        'username' => 'admin_a',
        'permission' => 'admin',
        'host' => '',
    ]);
    $this->put(route('database-users.link', [
        'server' => $this->server,
        'databaseUser' => $admin,
    ]), ['databases' => ['app']])->assertSessionDoesntHaveErrors();

    $reader = DatabaseUser::factory()->create([
        'server_id' => $this->server,
        'username' => 'reader',
        'permission' => 'read',
        'host' => '',
    ]);
    $this->put(route('database-users.link', [
        'server' => $this->server,
        'databaseUser' => $reader,
    ]), ['databases' => ['app']])->assertSessionDoesntHaveErrors();

    SSH::assertExecutedContains('ALTER DEFAULT PRIVILEGES FOR ROLE "admin_a" IN SCHEMA public GRANT SELECT ON TABLES TO "reader"');
    SSH::assertNotExecutedContains('FOR ROLE "reader" IN SCHEMA public GRANT');
});

test('postgresql v15 user gets schema create', function () {
    $this->actingAs($this->user);

    vitoPestFeatureDatabaseUserTestUsePostgresql();

    SSH::fake();

    Database::factory()->create(['server_id' => $this->server, 'name' => 'app']);

    $admin = DatabaseUser::factory()->create([
        'server_id' => $this->server,
        'username' => 'admin_a',
        'permission' => 'admin',
        'host' => '',
    ]);
    $this->put(route('database-users.link', [
        'server' => $this->server,
        'databaseUser' => $admin,
    ]), ['databases' => ['app']])->assertSessionDoesntHaveErrors();

    SSH::assertExecutedContains('GRANT USAGE, CREATE ON SCHEMA public TO "admin_a"');
});

test('postgresql deleting user revokes its default privileges before drop', function () {
    $this->actingAs($this->user);

    vitoPestFeatureDatabaseUserTestUsePostgresql();

    SSH::fake();

    Database::factory()->create(['server_id' => $this->server, 'name' => 'app']);

    $adminA = DatabaseUser::factory()->create([
        'server_id' => $this->server,
        'username' => 'admin_a',
        'permission' => 'admin',
        'host' => '',
        'databases' => ['app'],
    ]);
    $adminB = DatabaseUser::factory()->create([
        'server_id' => $this->server,
        'username' => 'admin_b',
        'permission' => 'admin',
        'host' => '',
        'databases' => ['app'],
    ]);

    $this->delete(route('database-users.destroy', [
        'server' => $this->server,
        'databaseUser' => $adminB,
    ]))->assertSessionDoesntHaveErrors();

    SSH::assertExecutedContains('ALTER DEFAULT PRIVILEGES FOR ROLE "admin_b" IN SCHEMA public REVOKE ALL ON TABLES FROM "admin_b"');
    SSH::assertExecutedContains('ALTER DEFAULT PRIVILEGES FOR ROLE "admin_a" IN SCHEMA public GRANT ALL PRIVILEGES ON TABLES TO "admin_a"');
    $this->assertDatabaseMissing('database_users', ['id' => $adminB->id]);
});

test('postgresql links users and databases with unusual names', function (string $database, string $username) {
    $this->actingAs($this->user);

    vitoPestFeatureDatabaseUserTestUsePostgresql();

    SSH::fake();

    Database::factory()->create(['server_id' => $this->server, 'name' => $database]);

    $databaseUser = DatabaseUser::factory()->create([
        'server_id' => $this->server,
        'username' => $username,
        'permission' => 'write',
        'host' => '',
    ]);

    $this->put(route('database-users.link', [
        'server' => $this->server,
        'databaseUser' => $databaseUser,
    ]), ['databases' => [$database]])->assertSessionDoesntHaveErrors();

    SSH::assertExecutedContains(escapeshellarg(Sql::postgresConnection($database)));
    SSH::assertExecutedContains('psql -v ON_ERROR_STOP=1');
    SSH::assertExecutedContains("BEGIN;\n");
    SSH::assertExecutedContains("COMMIT;\n");
    SSH::assertExecutedContains('GRANT CONNECT ON DATABASE '.Sql::identifier($database, '"').' TO '.Sql::identifier($username, '"').';');
    SSH::assertExecutedContains('GRANT SELECT, INSERT, UPDATE, DELETE, REFERENCES, TRIGGER ON ALL TABLES IN SCHEMA public TO '.Sql::identifier($username, '"').';');
    SSH::assertExecutedContains('rolname = E'.Sql::literal($username));
})->with([
    'unusual' => ['my shop.v2', 'odd.user'],
    'quotes and backslashes' => ['a"b\'c\\d', 'a"b\'c\\d'],
]);

test('postgresql unlink revokes access for unusual names', function () {
    $this->actingAs($this->user);

    vitoPestFeatureDatabaseUserTestUsePostgresql();

    SSH::fake();

    Database::factory()->create(['server_id' => $this->server, 'name' => 'my shop.v2']);

    $databaseUser = DatabaseUser::factory()->create([
        'server_id' => $this->server,
        'username' => 'odd.user',
        'permission' => 'write',
        'host' => '',
        'databases' => ['my shop.v2'],
    ]);

    $this->put(route('database-users.link', [
        'server' => $this->server,
        'databaseUser' => $databaseUser,
    ]), ['databases' => []])->assertSessionDoesntHaveErrors();

    SSH::assertExecutedContains('REVOKE ALL PRIVILEGES ON DATABASE "my shop.v2" FROM "odd.user" CASCADE');
    SSH::assertExecutedContains('REVOKE ALL PRIVILEGES ON ALL TABLES IN SCHEMA public FROM "odd.user" CASCADE');
    SSH::assertExecutedContains("\\gexec\nBEGIN;\nCOMMIT;\n");
    SSH::assertNotExecutedContains('TO "odd.user"');
});

test('mysql link does not run privilege reconcile', function () {
    $this->actingAs($this->user);

    SSH::fake();

    Database::factory()->create(['server_id' => $this->server, 'name' => 'app']);

    $databaseUser = DatabaseUser::factory()->create([
        'server_id' => $this->server,
        'username' => 'app',
        'host' => 'localhost',
    ]);

    $this->put(route('database-users.link', [
        'server' => $this->server,
        'databaseUser' => $databaseUser,
    ]), ['databases' => ['app']])->assertSessionDoesntHaveErrors();

    SSH::assertNotExecutedContains('ALTER DEFAULT PRIVILEGES');
});

test('mysql link quotes a database name with a hyphen', function () {
    $this->actingAs($this->user);

    SSH::fake();

    Database::factory()->create(['server_id' => $this->server, 'name' => 'my-database']);

    $databaseUser = DatabaseUser::factory()->create([
        'server_id' => $this->server,
        'username' => 'app',
        'host' => 'localhost',
    ]);

    $this->put(route('database-users.link', [
        'server' => $this->server,
        'databaseUser' => $databaseUser,
    ]), ['databases' => ['my-database']])->assertSessionDoesntHaveErrors();

    SSH::assertExecutedContains('REVOKE ALL PRIVILEGES ON `my-database`.*');
    SSH::assertExecutedContains('GRANT ALL PRIVILEGES ON `my-database`.*');
});

test('a grant covers only the named database and replaces a wider one', function (string $engine, string $name, string $pattern) {
    $ssh = SSH::fake();

    $ssh->exec(view("ssh.services.database.$engine.link", ['username' => 'app', 'host' => 'localhost', 'database' => $name]));

    SSH::assertExecutedContains("REVOKE ALL PRIVILEGES ON `$name`.*");
    SSH::assertExecutedContains("REVOKE ALL PRIVILEGES ON `$pattern`.*");
    SSH::assertExecutedContains("GRANT ALL PRIVILEGES ON `$pattern`.*");
})->with(['mysql', 'mariadb'])->with([
    ['my_db', 'my\\_db'],
    ['50%\\x', '50\\%\\\\x'],
    'longer than the engine allows' => [str_repeat('a_', 31).'%', str_repeat('a_', 31).'\\%'],
]);

test('mysql gets the plain name with partial revokes and the escaped one without', function () {
    $script = (string) view('ssh.services.database.mysql.link', ['username' => 'app', 'host' => 'localhost', 'database' => 'my_db']);
    $plain = base64_encode("GRANT ALL PRIVILEGES ON `my_db`.* TO 'app'@'localhost';");
    $escaped = base64_encode("GRANT ALL PRIVILEGES ON `my\\_db`.* TO 'app'@'localhost';");
    [$with, $without] = explode('elif', Str::after($script, "SHOW GLOBAL VARIABLES LIKE 'partial_revokes'\" | grep -qw ON; then"));

    expect($with)->toContain($plain)->not->toContain($escaped)
        ->and($without)->toContain($escaped)->not->toContain($plain);
});

test('a database name too long to grant is refused before anything changes', function (string $engine, string $route) {
    $this->actingAs($this->user);
    vitoPestFeatureDatabaseUserTestUseEngine($engine);

    SSH::fake();

    $name = str_repeat('a', 63).'%';
    Database::factory()->create(['server_id' => $this->server, 'name' => $name]);
    $databaseUser = DatabaseUser::factory()->create([
        'server_id' => $this->server,
        'host' => 'localhost',
        'permission' => 'admin',
        'databases' => [$name],
    ]);
    $attributes = $databaseUser->refresh()->getAttributes();

    [$method, $input, $error] = match ($route) {
        'database-users.link' => ['put', ['databases' => [$name]], 'databases'],
        'database-users.update' => ['put', ['permission' => 'read', 'password' => 'new_password'], 'permission'],
    };

    $this->$method(route($route, ['server' => $this->server, 'databaseUser' => $databaseUser]), $input)
        ->assertSessionHasErrors([$error => "The database server can't grant access to $name. A grant takes at most 64 characters, and each % and \\ in the name counts twice. Link the user to databases without such a name."]);

    expect($databaseUser->refresh()->getAttributes())->toBe($attributes);
    SSH::assertNotExecutedContains('REVOKE');
    SSH::assertNotExecutedContains('ALTER USER');
})->with(['mysql', 'mariadb'])->with(['database-users.link', 'database-users.update']);

test('a database user is not created for a database name too long to grant', function () {
    SSH::fake();
    $name = str_repeat('a', 63).'\\';
    Database::factory()->create(['server_id' => $this->server, 'name' => $name]);

    expect(fn () => app(CreateDatabaseUser::class)->create($this->server, ['username' => 'app', 'password' => 'password'], [$name]))
        ->toThrow(ValidationException::class);

    $this->assertDatabaseMissing('database_users', ['username' => 'app']);
    SSH::assertNotExecutedContains('CREATE USER');
});

test('a long database name is linked when the server can grant it', function (string $engine, string $name, string $output) {
    $this->actingAs($this->user);
    vitoPestFeatureDatabaseUserTestUseEngine($engine);

    SSH::fake($output);

    Database::factory()->create(['server_id' => $this->server, 'name' => $name]);
    $databaseUser = DatabaseUser::factory()->create(['server_id' => $this->server, 'host' => 'localhost']);

    $this->put(route('database-users.link', ['server' => $this->server, 'databaseUser' => $databaseUser]), ['databases' => [$name]])
        ->assertSessionDoesntHaveErrors();

    expect($databaseUser->refresh()->databases)->toBe([$name]);
    SSH::assertExecutedContains('GRANT ALL PRIVILEGES ON');
})->with([
    'mysql with partial revokes' => ['mysql', str_repeat('a', 63).'%', "partial_revokes\tON"],
    'mysql at the limit with an unescaped underscore' => ['mysql', str_repeat('a', 61).'_%', ''],
    'mariadb at the limit with an unescaped underscore' => ['mariadb', str_repeat('a', 61).'_%', ''],
]);

test('a change made to the user during the grant check is kept', function () {
    $this->actingAs($this->user);
    SSH::fake();
    Database::factory()->create(['server_id' => $this->server, 'name' => 'app_db']);
    $databaseUser = DatabaseUser::factory()->create(['server_id' => $this->server, 'host' => 'localhost', 'permission' => 'admin']);
    $this->mock(ValidateGrantDatabases::class)->shouldReceive('validate')->once()
        ->andReturnUsing(fn () => DatabaseUser::query()->whereKey($databaseUser->id)->update(['permission' => 'read']));

    $this->put(route('database-users.link', ['server' => $this->server, 'databaseUser' => $databaseUser]), ['databases' => ['app_db']])
        ->assertSessionDoesntHaveErrors();

    SSH::assertExecutedContains('GRANT SELECT, SHOW VIEW ON');
    SSH::assertNotExecutedContains('GRANT ALL PRIVILEGES ON');
});

test('an update stops when the access of the user changes during the check', function (array $change) {
    $this->actingAs($this->user);
    SSH::fake();
    Database::factory()->create(['server_id' => $this->server, 'name' => 'app_db']);
    $databaseUser = DatabaseUser::factory()->create(['server_id' => $this->server, 'host' => 'localhost', 'permission' => 'admin', 'databases' => ['app_db']]);
    $this->mock(ValidateGrantDatabases::class)->shouldReceive('validate')->once()
        ->andReturnUsing(fn () => DatabaseUser::query()->findOrFail($databaseUser->id)->update($change));

    $this->put(route('database-users.update', ['server' => $this->server, 'databaseUser' => $databaseUser]), ['permission' => 'write', 'password' => 'new_password'])
        ->assertSessionHasErrors(['permission' => 'The access of this user has just changed. Try again.']);

    expect($databaseUser->refresh()->permission->value)->toBe($change['permission'] ?? 'admin')
        ->and($databaseUser->password)->not->toBe('new_password')
        ->and(SSH::getExecutedCommands())->toBeEmpty();
})->with([
    'databases' => [['databases' => ['app_db', 'synced%']]],
    'permission' => [['permission' => 'read']],
    'host' => [['host' => '%']],
]);

test('a user deleted during the grant check gets no access', function (string $route, array $input) {
    $this->actingAs($this->user);
    SSH::fake();
    Database::factory()->create(['server_id' => $this->server, 'name' => 'app_db']);
    $databaseUser = DatabaseUser::factory()->create(['server_id' => $this->server, 'host' => 'localhost', 'permission' => 'admin', 'databases' => ['app_db']]);
    $this->mock(ValidateGrantDatabases::class)->shouldReceive('validate')->once()
        ->andReturnUsing(fn () => DatabaseUser::query()->whereKey($databaseUser->id)->delete());

    $this->put(route($route, ['server' => $this->server, 'databaseUser' => $databaseUser]), $input)->assertNotFound();

    expect(SSH::getExecutedCommands())->toBeEmpty();
})->with([
    'link' => ['database-users.link', ['databases' => ['app_db']]],
    'update' => ['database-users.update', ['permission' => 'read']],
]);

test('creating a database user checks the grant only before it changes anything', function () {
    SSH::fake();
    Database::factory()->create(['server_id' => $this->server, 'name' => 'app_db']);
    $this->mock(ValidateGrantDatabases::class)->shouldReceive('validate')->once()
        ->andReturnUsing(fn () => expect(SSH::getExecutedCommands())->toBeEmpty());

    app(CreateDatabaseUser::class)->create($this->server, ['username' => 'app', 'password' => 'password'], ['app_db']);

    SSH::assertExecutedContains('GRANT ALL PRIVILEGES ON');
});

function vitoPestFeatureDatabaseUserTestUseEngine(string $engine): void
{
    test()->server->database()->update(['type' => Mysql::type(), 'name' => $engine, 'version' => $engine === 'mysql' ? '8.4' : '11.4']);
    test()->server->refresh();
}

function vitoPestFeatureDatabaseUserTestUsePostgresql(): void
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

test('database user routes reject a user from another server', function (string $method, string $route) {
    $ssh = SSH::fake();
    Queue::fake();

    $otherServer = Server::factory()->create([
        'user_id' => $this->user->id,
        'project_id' => $this->server->project_id,
    ]);
    $service = $this->server->database()->replicate();
    $service->server_id = $otherServer->id;
    $service->save();
    $databaseUser = DatabaseUser::factory()->create([
        'server_id' => $this->server->id,
        'password' => 'old_password',
        'databases' => ['existing_database'],
    ]);
    $attributes = $databaseUser->refresh()->getAttributes();

    $this->actingAs($this->user)->json($method, route($route, [
        'server' => $otherServer,
        'databaseUser' => $databaseUser,
    ]), [
        'password' => 'new_password',
        'permission' => $databaseUser->permission->value,
        'databases' => [],
    ])->assertForbidden();

    $this->assertDatabaseHas('database_users', ['id' => $databaseUser->id]);
    expect($databaseUser->refresh()->getAttributes())->toBe($attributes);
    expect($ssh->getExecutedCommands())->toBeEmpty();
    Queue::assertNothingPushed();
})->with([
    ['PUT', 'database-users.update'],
    ['PUT', 'database-users.link'],
    ['DELETE', 'database-users.destroy'],
]);

test('create database user on postgresql of a mixed server needs no host', function () {
    $this->actingAs($this->user);
    $postgresql = vitoPestFeatureDatabaseUserTestAddPostgresql();
    SSH::fake();

    $this->post(route('database-users.store', ['server' => $this->server]), [
        'service_id' => $postgresql->id,
        'username' => 'pg_user',
        'password' => 'password',
    ])->assertSessionDoesntHaveErrors();

    SSH::assertExecutedContains('sudo -u postgres psql');
    $this->assertDatabaseHas('database_users', ['username' => 'pg_user', 'service_id' => $postgresql->id]);
});

test('a username cannot exist on two database services', function (string $existingOn, string $existingHost, string $newOn, array $input) {
    $this->actingAs($this->user);
    $services = ['mysql' => $this->server->database(), 'postgresql' => vitoPestFeatureDatabaseUserTestAddPostgresql()];
    SSH::fake();
    DatabaseUser::factory()->create(['server_id' => $this->server->id, 'service_id' => $services[$existingOn]->id, 'username' => 'app', 'host' => $existingHost]);

    $this->post(route('database-users.store', ['server' => $this->server]), [
        'service_id' => $services[$newOn]->id,
        'username' => 'app',
        'password' => 'password',
        ...$input,
    ])->assertSessionHasErrors(['username' => 'A database user with this username already exists.']);
})->with([
    'postgresql user next to mysql app@localhost' => ['mysql', 'localhost', 'postgresql', []],
    'mysql app@% next to postgresql user' => ['postgresql', '', 'mysql', ['remote' => true, 'host' => '%']],
]);

test('a mysql user cannot be linked to a postgresql database', function () {
    $this->actingAs($this->user);
    $postgresql = vitoPestFeatureDatabaseUserTestAddPostgresql();
    SSH::fake();
    Database::factory()->create(['server_id' => $this->server->id, 'service_id' => $postgresql->id, 'name' => 'pg_app']);
    $databaseUser = DatabaseUser::factory()->create(['server_id' => $this->server->id, 'username' => 'mysql_user']);

    $this->put(route('database-users.link', ['server' => $this->server, 'databaseUser' => $databaseUser]), ['databases' => ['pg_app']])
        ->assertSessionHasErrors('databases.0');

    expect($databaseUser->refresh()->databases)->toBe([]);
});

test('delete a postgresql user on a mixed server only runs its own engine', function () {
    $this->actingAs($this->user);
    $postgresql = vitoPestFeatureDatabaseUserTestAddPostgresql();
    SSH::fake();
    $databaseUser = DatabaseUser::factory()->create(['server_id' => $this->server->id, 'service_id' => $postgresql->id, 'username' => 'pg_user', 'host' => '']);

    $this->delete(route('database-users.destroy', ['server' => $this->server, 'databaseUser' => $databaseUser]))
        ->assertSessionDoesntHaveErrors();

    SSH::assertExecutedContains('sudo -u postgres psql');
    SSH::assertNotExecutedContains('sudo mysql');
    $this->assertDatabaseMissing('database_users', ['id' => $databaseUser->id]);
});

test('database user actions reject a user without a database service', function () {
    $this->actingAs($this->user);
    SSH::fake();
    $databaseUser = DatabaseUser::factory()->create(['server_id' => $this->server->id, 'service_id' => null]);

    $this->put(route('database-users.update', ['server' => $this->server, 'databaseUser' => $databaseUser]), ['password' => 'new-password', 'permission' => 'admin'])
        ->assertSessionHasErrors('database_user');
    $this->delete(route('database-users.destroy', ['server' => $this->server, 'databaseUser' => $databaseUser]))
        ->assertSessionHasErrors('database_user');

    expect(SSH::getExecutedCommands())->toBeEmpty();
});

function vitoPestFeatureDatabaseUserTestAddPostgresql(): Service
{
    return test()->server->services()->create([
        'type' => Postgresql::type(),
        'name' => Postgresql::id(),
        'version' => '17',
        'status' => ServiceStatus::READY,
        'is_default' => 0,
    ]);
}

test('database users list shows the service column and a dash host for postgresql users', function () {
    $this->actingAs($this->user);

    DatabaseUser::factory()->create(['server_id' => $this->server, 'username' => 'mysql_user']);

    $this->get(route('database-users', $this->server))
        ->assertSuccessful()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('databaseUsers.columns', fn ($columns) => ! collect($columns)->contains('name', 'service')));

    $postgresql = vitoPestFeatureDatabaseUserTestAddPostgresql();
    DatabaseUser::factory()->create(['server_id' => $this->server, 'service_id' => $postgresql->id, 'username' => 'pg_user']);

    $this->get(route('database-users', $this->server))
        ->assertSuccessful()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('usesHost', true)
            ->where('databaseUsers.columns', fn ($columns) => collect($columns)->contains('name', 'service'))
            ->where('databaseUsers.data', function ($rows) use ($postgresql) {
                $pg = collect($rows)->firstWhere('username', 'pg_user');
                $mysql = collect($rows)->firstWhere('username', 'mysql_user');

                return $pg['host'] === '-' && $pg['service_id'] === $postgresql->id && $pg['service'] === 'PostgreSQL 17'
                    && $mysql['host'] === '%';
            }));
});

test('create database user links a repeated database name once', function () {
    SSH::fake();

    Database::factory()->create(['server_id' => $this->server->id, 'name' => 'app']);

    $databaseUser = app(CreateDatabaseUser::class)->create($this->server, [
        'username' => 'repeat',
        'password' => 'password',
    ], ['app', 'app']);

    expect($databaseUser->refresh()->databases)->toBe(['app']);
});

test('a user moved to another database service during the grant check is not changed', function (string $route, array $input) {
    $this->actingAs($this->user);
    $postgresql = vitoPestFeatureDatabaseUserTestAddPostgresql();
    SSH::fake();
    Database::factory()->create(['server_id' => $this->server, 'name' => 'app_db']);
    $databaseUser = DatabaseUser::factory()->create(['server_id' => $this->server, 'host' => 'localhost', 'permission' => 'admin', 'databases' => ['app_db']]);
    $this->mock(ValidateGrantDatabases::class)->shouldReceive('validate')->once()
        ->andReturnUsing(fn () => DatabaseUser::query()->whereKey($databaseUser->id)->update(['service_id' => $postgresql->id]));

    $this->put(route($route, ['server' => $this->server, 'databaseUser' => $databaseUser]), $input)
        ->assertSessionHasErrors();

    expect(SSH::getExecutedCommands())->toBeEmpty()
        ->and($databaseUser->refresh()->permission->value)->toBe('admin');
})->with([
    'link' => ['database-users.link', ['databases' => ['app_db']]],
    'update' => ['database-users.update', ['permission' => 'write']],
]);

test('creating a database for an existing user grants the new database only', function (string $engine, string $grant) {
    $this->actingAs($this->user);
    $engine === 'postgresql' ? vitoPestFeatureDatabaseUserTestUsePostgresql() : vitoPestFeatureDatabaseUserTestUseEngine($engine);
    SSH::fake();
    Database::factory()->create(['server_id' => $this->server, 'name' => 'legacy']);
    $databaseUser = DatabaseUser::factory()->create(['server_id' => $this->server, 'username' => 'app', 'host' => 'localhost', 'permission' => 'admin', 'databases' => ['legacy']]);

    $this->post(route('databases.store', ['server' => $this->server]), [
        'name' => 'newdb',
        'charset' => 'utf8mb4',
        'collation' => 'utf8mb4_unicode_ci',
        'user' => true,
        'existing_user_id' => $databaseUser->id,
    ])->assertSessionDoesntHaveErrors();

    expect($databaseUser->refresh()->databases)->toBe(['legacy', 'newdb']);
    SSH::assertExecutedContains($grant);
    SSH::assertNotExecutedContains('legacy');
    SSH::assertNotExecutedContains('REVOKE ALL PRIVILEGES, GRANT OPTION FROM');
})->with([
    'mysql' => ['mysql', "GRANT ALL PRIVILEGES ON `newdb`.* TO 'app'@'localhost'"],
    'mariadb' => ['mariadb', "GRANT ALL PRIVILEGES ON `newdb`.* TO 'app'@'localhost'"],
    'postgresql' => ['postgresql', 'GRANT ALL PRIVILEGES ON DATABASE "newdb" TO "app"'],
]);

test('a database is not created for a user that an environment manages', function () {
    $this->actingAs($this->user);
    SSH::fake();
    $database = Database::factory()->create(['server_id' => $this->server, 'name' => 'legacy']);
    $databaseUser = DatabaseUser::factory()->create([
        'server_id' => $this->server,
        'databases' => ['legacy'],
        'environment_attachment_id' => EnvironmentAttachment::factory()->create(['attachable_id' => $database->id])->id,
    ]);

    $this->post(route('databases.store', ['server' => $this->server]), [
        'name' => 'newdb',
        'charset' => 'utf8mb4',
        'collation' => 'utf8mb4_unicode_ci',
        'user' => true,
        'existing_user_id' => $databaseUser->id,
    ])->assertSessionHasErrors('existing_user_id');

    $this->assertDatabaseMissing('databases', ['name' => 'newdb']);
    expect(SSH::getExecutedCommands())->toBeEmpty()
        ->and($databaseUser->refresh()->databases)->toBe(['legacy']);
});

test('a user moved to another database service while its database is created gets no access', function () {
    $this->actingAs($this->user);
    $postgresql = vitoPestFeatureDatabaseUserTestAddPostgresql();
    SSH::fake();
    Database::factory()->create(['server_id' => $this->server, 'name' => 'legacy']);
    $databaseUser = DatabaseUser::factory()->create(['server_id' => $this->server, 'host' => 'localhost', 'databases' => ['legacy']]);
    Database::created(fn (Database $database) => $database->name === 'newdb' && DatabaseUser::query()->whereKey($databaseUser->id)->update(['service_id' => $postgresql->id]));

    $this->post(route('databases.store', ['server' => $this->server]), [
        'name' => 'newdb',
        'charset' => 'utf8mb4',
        'collation' => 'utf8mb4_unicode_ci',
        'user' => true,
        'existing_user_id' => $databaseUser->id,
    ])->assertSessionHasErrors(['existing_user_id' => 'The database was created, but the access of this user has just changed. Link the user to the database yourself.']);

    expect($databaseUser->refresh()->databases)->toBe(['legacy']);
    $this->assertDatabaseHas('databases', ['name' => 'newdb', 'status' => DatabaseStatus::READY]);
    SSH::assertExecutedContains('CREATE DATABASE');
    SSH::assertNotExecutedContains('GRANT');
});

test('a user that an environment starts to manage while its database is created gets no access', function () {
    $this->actingAs($this->user);
    SSH::fake();
    Database::factory()->create(['server_id' => $this->server, 'name' => 'legacy']);
    $databaseUser = DatabaseUser::factory()->create(['server_id' => $this->server, 'host' => 'localhost', 'databases' => ['legacy']]);
    $attachment = EnvironmentAttachment::factory()->create();
    Database::created(fn (Database $database) => $database->name === 'newdb' && DatabaseUser::query()->whereKey($databaseUser->id)->update(['environment_attachment_id' => $attachment->id]));

    $this->post(route('databases.store', ['server' => $this->server]), [
        'name' => 'newdb',
        'charset' => 'utf8mb4',
        'collation' => 'utf8mb4_unicode_ci',
        'user' => true,
        'existing_user_id' => $databaseUser->id,
    ])->assertSessionHasErrors(['existing_user_id' => 'The database was created, but this user is now managed by an environment resource. Detach the resource to link the user to the database.']);

    expect($databaseUser->refresh()->databases)->toBe(['legacy']);
    $this->assertDatabaseHas('databases', ['name' => 'newdb', 'status' => DatabaseStatus::READY]);
    SSH::assertNotExecutedContains('GRANT');
});

function vitoPestFeatureDatabaseUserTestAddClickhouse(): Service
{
    return test()->server->services()->create([
        'type' => 'database',
        'name' => 'clickhouse',
        'version' => '26.8',
        'status' => ServiceStatus::READY,
        'is_default' => 0,
    ]);
}

test('the clickhouse default user cannot be created', function () {
    $this->actingAs($this->user);
    $clickhouse = vitoPestFeatureDatabaseUserTestAddClickhouse();
    SSH::fake();

    $this->post(route('database-users.store', $this->server), ['service_id' => $clickhouse->id, 'username' => 'default', 'password' => 'password'])
        ->assertSessionHasErrors('username');
    expect(SSH::getExecutedCommands())->toBeEmpty();
});

test('clickhouse user permissions become grants', function (string $permission, string $grants) {
    $this->actingAs($this->user);
    $clickhouse = vitoPestFeatureDatabaseUserTestAddClickhouse();
    Database::factory()->create(['server_id' => $this->server, 'service_id' => $clickhouse->id, 'name' => 'events']);
    SSH::fake();

    $this->post(route('database-users.store', $this->server), [
        'service_id' => $clickhouse->id, 'username' => 'ch_user', 'password' => 'secret-password', 'permission' => $permission,
    ])->assertSessionDoesntHaveErrors();
    $user = DatabaseUser::query()->where('username', 'ch_user')->sole();
    $this->put(route('database-users.link', ['server' => $this->server, 'databaseUser' => $user]), ['databases' => ['events']])
        ->assertSessionDoesntHaveErrors();

    SSH::assertExecutedContains("CREATE USER `ch_user` IDENTIFIED WITH sha256_hash BY '".hash('sha256', 'secret-password')."'");
    SSH::assertExecutedContains('REVOKE ALL ON *.* FROM `ch_user`');
    SSH::assertExecutedContains("GRANT {$grants} ON `events`.* TO `ch_user`");
    SSH::assertNotExecutedContains('secret-password');
})->with([
    'read' => ['read', 'SHOW, SELECT, dictGet'],
    'write' => ['write', 'SHOW, SELECT, dictGet, INSERT, ALTER, CREATE TABLE, CREATE VIEW, CREATE DICTIONARY, OPTIMIZE'],
    'admin' => ['admin', 'ALL'],
]);

test('a failed permission change keeps the old permission so a retry runs again', function () {
    $this->actingAs($this->user);
    Database::factory()->create(['server_id' => $this->server, 'name' => 'test_db']);
    $user = DatabaseUser::factory()->create(['server_id' => $this->server, 'permission' => 'admin', 'databases' => ['test_db']]);
    $url = route('database-users.update', ['server' => $this->server, 'databaseUser' => $user]);

    SSH::fake()->execWillFail();
    $this->withoutExceptionHandling();
    expect(fn () => $this->put($url, ['permission' => 'read']))->toThrow(SSHCommandError::class);
    expect($user->refresh()->permission->value)->toBe('admin');

    SSH::fake();
    $this->put($url, ['permission' => 'read'])->assertSessionDoesntHaveErrors();
    SSH::assertExecutedContains('REVOKE');
    expect($user->refresh()->permission->value)->toBe('read');
});

test('a database user is not updated while another operation holds the server', function () {
    $this->actingAs($this->user);
    $user = DatabaseUser::factory()->create(['server_id' => $this->server, 'permission' => 'admin', 'databases' => []]);
    SSH::fake();
    $lock = Mockery::mock(Lock::class);
    $lock->shouldReceive('block')->once()->andThrow(new LockTimeoutException);
    Cache::partialMock()->shouldReceive('lock')->once()->with('unique-queue:server-'.$this->server->id, 600)->andReturn($lock);

    $this->put(route('database-users.update', ['server' => $this->server, 'databaseUser' => $user]), ['permission' => 'read'])
        ->assertSessionHasErrors('permission');

    expect($user->refresh()->permission->value)->toBe('admin');
});

test('a database user is not linked while another operation holds the server', function () {
    $this->actingAs($this->user);
    Database::factory()->create(['server_id' => $this->server, 'name' => 'test_db']);
    $user = DatabaseUser::factory()->create(['server_id' => $this->server, 'permission' => 'admin', 'databases' => []]);
    SSH::fake();
    $lock = Mockery::mock(Lock::class);
    $lock->shouldReceive('block')->once()->andThrow(new LockTimeoutException);
    Cache::partialMock()->shouldReceive('lock')->once()->with('unique-queue:server-'.$this->server->id, 600)->andReturn($lock);

    $this->put(route('database-users.link', ['server' => $this->server, 'databaseUser' => $user]), ['databases' => ['test_db']])
        ->assertSessionHasErrors('databases');

    expect($user->refresh()->databases)->toBe([]);
});

test('creating a database user with links does not take the server lock again', function () {
    Database::factory()->create(['server_id' => $this->server, 'name' => 'test_db']);
    SSH::fake();
    $lock = Cache::lock('unique-queue:server-'.$this->server->id, 600);
    $lock->get();

    try {
        $user = app(CreateDatabaseUser::class)->create($this->server, ['username' => 'linked', 'password' => 'password', 'permission' => 'read'], ['test_db']);
    } finally {
        $lock->release();
    }

    expect($user->databases)->toBe(['test_db']);
});

test('lowering a postgresql user permission grants the new level', function () {
    $this->actingAs($this->user);
    vitoPestFeatureDatabaseUserTestUsePostgresql();
    Database::factory()->create(['server_id' => $this->server, 'name' => 'test_db']);
    $user = DatabaseUser::factory()->create(['server_id' => $this->server, 'username' => 'appuser', 'host' => '', 'permission' => 'admin', 'databases' => ['test_db']]);
    SSH::fake();

    $this->put(route('database-users.update', ['server' => $this->server, 'databaseUser' => $user]), ['permission' => 'read'])
        ->assertSessionDoesntHaveErrors();

    SSH::assertExecutedContains('GRANT CONNECT ON DATABASE "test_db" TO "appuser";');
    SSH::assertNotExecutedContains('GRANT ALL PRIVILEGES ON DATABASE "test_db" TO "appuser"');
    expect($user->refresh()->permission->value)->toBe('read');
});

test('changing the permission of an unlinked clickhouse user revokes its grants', function () {
    $this->actingAs($this->user);
    $clickhouse = vitoPestFeatureDatabaseUserTestAddClickhouse();
    $user = DatabaseUser::factory()->create(['server_id' => $this->server, 'service_id' => $clickhouse->id, 'username' => 'ch_user', 'host' => '', 'databases' => [], 'permission' => 'read']);
    $other = DatabaseUser::factory()->create(['server_id' => $this->server, 'username' => 'my_user', 'databases' => [], 'permission' => 'read']);
    SSH::fake();

    $this->put(route('database-users.update', ['server' => $this->server, 'databaseUser' => $other]), ['permission' => 'write'])
        ->assertSessionDoesntHaveErrors();
    SSH::assertNotExecutedContains('REVOKE');

    $this->put(route('database-users.update', ['server' => $this->server, 'databaseUser' => $user]), ['permission' => 'write'])
        ->assertSessionDoesntHaveErrors();

    SSH::assertExecutedContains('REVOKE ALL ON *.* FROM `ch_user`');
    SSH::assertNotExecutedContains('GRANT');
    expect($user->refresh()->permission->value)->toBe('write');
});

test('clickhouse password changes send only the hash and never log a failed query', function () {
    $this->actingAs($this->user);
    $clickhouse = vitoPestFeatureDatabaseUserTestAddClickhouse();
    $user = DatabaseUser::factory()->create(['server_id' => $this->server, 'service_id' => $clickhouse->id, 'username' => 'ch_user']);
    SSH::fake();

    $this->put(route('database-users.update', ['server' => $this->server, 'databaseUser' => $user]), [
        'password' => 'another-password', 'permission' => $user->permission->value,
    ])->assertSessionDoesntHaveErrors();

    SSH::assertExecutedContains("ALTER USER `ch_user` IDENTIFIED WITH sha256_hash BY '".hash('sha256', 'another-password')."'");
    SSH::assertNotExecutedContains('another-password');
    foreach (['create-user', 'update-user'] as $script) {
        expect((string) view("ssh.services.database.clickhouse.$script", ['username' => 'a', 'password' => 'b', 'newPassword' => 'b']))
            ->toContain("sed '/^(query:/,\$d'");
    }
});

test('database users list shows a dash host for clickhouse users', function () {
    $this->actingAs($this->user);
    $clickhouse = vitoPestFeatureDatabaseUserTestAddClickhouse();
    DatabaseUser::factory()->create(['server_id' => $this->server, 'service_id' => $clickhouse->id, 'username' => 'ch_user']);

    $this->get(route('database-users', $this->server))
        ->assertSuccessful()
        ->assertInertia(fn (AssertableInertia $page) => $page->where('databaseUsers.data.0.host', '-'));
});
