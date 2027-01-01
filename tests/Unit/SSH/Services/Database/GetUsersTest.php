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

    SSH::fake("User\tHost\tPrivileges\nvito\tlocalhost\tmy_db\tmy\\_db\ta\\\\b\t50\\%\tmy shop, v2\t tenant \tperformance\\_schema");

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

/**
 * @return array<int, array<int, mixed>>
 */
dataset('data', function () {
    return [
        [
            'mysql',
            '8.0',
            <<<'EOD'
                User	Host	Privileges
                vito	localhost	mydb	testdb
                mysql.infoschema	localhost	NULL
                mysql.session	localhost	performance_schema
                mysql.sys	localhost	sys
                root	localhost	NULL
                EOD
        ],
        [
            'mysql',
            '5.7',
            <<<'EOD'
                User	Host	Privileges
                vito	localhost	mydb	testdb
                mysql.infoschema	localhost	NULL
                mysql.session	localhost	performance_schema
                mysql.sys	localhost	sys
                root	localhost	NULL
                EOD
        ],
        [
            'mariadb',
            '11.4',
            <<<'EOD'
                User	Host	Privileges
                mariadb.sys	localhost	NULL
                mysql	localhost	NULL
                root	localhost	NULL
                vito	localhost	NULL
                EOD
        ],
        [
            'postgresql',
            '16',
            <<<'EOD'
                 username | host |                databases
                ----------+------+------------------------------------------
                 postgres |      | template1|template0|postgres|test|vitodb
                 vito     |      | template1|template0|postgres|test|vitodb
                (2 rows)
                EOD
        ],
    ];
});

test('get clickhouse users keeps unusual names and drops system objects', function () {
    $database = $this->server->database();
    $database->update(['name' => 'clickhouse', 'version' => '26.8']);

    SSH::fake(implode("\n", ['["default", "", ["events"], "admin"]', 'noise', '["my user", "", ["events","a\tb","system","back\\\\slash"], "write"]', '["empty", "", [], "read"]']));

    expect($database->handler()->getUsers())->toBe([
        ['my user', '', ['events', "a\tb", 'back\\slash'], 'write'],
        ['empty', '', [], 'read'],
    ]);
});
