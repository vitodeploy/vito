<?php

use App\Facades\SSH;
use App\Services\Database\Database;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

test('get users', function (string $name, string $version, string $output) {
    $database = $this->server->database();
    $database->name = $name;
    $database->version = $version;
    $database->save();

    SSH::fake($output);

    /** @var Database $databaseHandler */
    $databaseHandler = $database->handler();
    $users = $databaseHandler->getUsers();

    expect($users[0][0])->toEqual('vito');
})->with('data');

test('get users shows the names of databases and not the patterns of grants', function (string $name) {
    $database = $this->server->database();
    $database->update(['name' => $name]);

    SSH::fake("User\tHost\tPermission\tPrivileges\nvito\tlocalhost\tadmin\tmy_db\tmy\\_db\ta\\\\b\t50\\%\tmy shop, v2\t tenant \tperformance\\_schema");

    expect($database->handler()->getUsers()[0][2])->toBe(['my_db', 'a\\b', '50%', 'my shop, v2', ' tenant ']);
})->with(['mysql', 'mariadb']);

test('get users joins the databases with the column separator of the engine', function (string $name, string $separator) {
    $database = $this->server->database();
    $database->update(['name' => $name]);

    SSH::fake();

    $database->handler()->getUsers();

    SSH::assertExecutedContains($separator);
})->with([
    ['mysql', "SEPARATOR '\\t'"],
    ['mariadb', "SEPARATOR '\\t'"],
    ['postgresql', "STRING_AGG(d.datname, '|')"],
]);

test('get users returns the level and every database of each user', function (string $name, string $output, array $users) {
    $database = $this->server->database();
    $database->update(['name' => $name]);

    SSH::fake($output);

    expect($database->handler()->getUsers())->toBe($users);
})->with([
    ...array_map(fn (string $name): array => [
        $name,
        implode("\n", [
            "User\tHost\tPermission\tPrivileges",
            "reader\tlocalhost\tread\tshop",
            "writer\t%\twrite\tshop\tblog\tmy\\_db",
            "owner\tlocalhost\tadmin\tshop\tperformance\\_schema",
        ]),
        [
            ['reader', 'localhost', ['shop'], 'read'],
            ['writer', '%', ['shop', 'blog', 'my_db'], 'write'],
            ['owner', 'localhost', ['shop'], 'admin'],
        ],
    ], ['mysql' => 'mysql', 'mariadb' => 'mariadb']),
    'postgresql' => [
        'postgresql',
        implode("\n", [
            ' username | host | permission | databases',
            '----------+------+------------+-----------',
            ' reader   |      | read       | shop',
            ' writer   |      | write      | shop|blog|my_db',
            ' owner    |      | admin      | postgres|shop',
            ' unknown  |      |            | shop|blog',
            '(4 rows)',
        ]),
        [
            ['reader', '', ['shop'], 'read'],
            ['writer', '', ['shop', 'blog', 'my_db'], 'write'],
            ['owner', '', ['shop'], 'admin'],
            ['unknown', '', ['shop', 'blog'], ''],
        ],
    ],
]);

test('get users links a postgresql user only to databases it owns or was granted', function () {
    $database = $this->server->database();
    $database->update(['name' => 'postgresql']);

    SSH::fake();

    $database->handler()->getUsers();

    SSH::assertExecutedContains('LEFT JOIN');
    SSH::assertExecutedContains('(d.datdba = r.oid OR EXISTS (SELECT 1 FROM aclexplode(d.datacl) a WHERE a.grantee = r.oid))');
});

/**
 * @return array<int, array<int, mixed>>
 */
dataset('data', function () {
    return [
        [
            'mysql',
            '8.0',
            <<<'EOD'
                User	Host	Permission	Privileges
                vito	localhost	admin	mydb	testdb
                mysql.infoschema	localhost	NULL	NULL
                mysql.session	localhost	NULL	performance_schema
                mysql.sys	localhost	NULL	sys
                root	localhost	NULL	NULL
                EOD
        ],
        [
            'mysql',
            '5.7',
            <<<'EOD'
                User	Host	Permission	Privileges
                vito	localhost	admin	mydb	testdb
                mysql.infoschema	localhost	NULL	NULL
                mysql.session	localhost	NULL	performance_schema
                mysql.sys	localhost	NULL	sys
                root	localhost	NULL	NULL
                EOD
        ],
        [
            'mariadb',
            '11.4',
            <<<'EOD'
                User	Host	Permission	Privileges
                mariadb.sys	localhost	NULL	NULL
                mysql	localhost	NULL	NULL
                root	localhost	NULL	NULL
                vito	localhost	NULL	NULL
                EOD
        ],
        [
            'postgresql',
            '16',
            <<<'EOD'
                 username | host | permission |                databases
                ----------+------+------------+------------------------------------------
                 postgres |      |            | template1|template0|postgres|test|vitodb
                 vito     |      | admin      | template1|template0|postgres|test|vitodb
                (2 rows)
                EOD
        ],
    ];
});
