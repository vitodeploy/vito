<?php

use App\Facades\SSH;
use App\Services\Database\Database;
use App\Support\Sql;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

test('get databases', function (string $name, string $version, string $output) {
    $database = $this->server->database();
    $database->name = $name;
    $database->version = $version;
    $database->save();

    SSH::fake($output);

    /** @var Database $databaseHandler */
    $databaseHandler = $database->handler();
    $databases = $databaseHandler->getDatabases();

    expect($databases[0][0])->toEqual('vito');
})->with('data');

/**
 * @return array<int, array<int, mixed>>
 */
dataset('data', function () {
    return [
        [
            'mysql',
            '8.0',
            <<<'EOD'
                database_name	charset	collation
                mysql	utf8mb4	utf8mb4_0900_ai_ci
                information_schema	utf8mb3	utf8mb3_general_ci
                performance_schema	utf8mb4	utf8mb4_0900_ai_ci
                sys	utf8mb4	utf8mb4_0900_ai_ci
                vito	utf8mb3	utf8mb3_general_ci
                EOD
        ],
        [
            'mysql',
            '5.7',
            <<<'EOD'
                database_name	charset	collation
                mysql	utf8mb4	utf8mb4_0900_ai_ci
                information_schema	utf8mb3	utf8mb3_general_ci
                performance_schema	utf8mb4	utf8mb4_0900_ai_ci
                sys	utf8mb4	utf8mb4_0900_ai_ci
                vito	utf8mb3	utf8mb3_general_ci
                EOD
        ],
        [
            'mariadb',
            '11.4',
            <<<'EOD'
                database_name	charset	collation
                information_schema	utf8mb3	utf8mb3_general_ci
                mysql	utf8mb4	utf8mb4_uca1400_ai_ci
                performance_schema	utf8mb3	utf8mb3_general_ci
                sys	utf8mb3	utf8mb3_general_ci
                vito	utf8mb3	utf8mb3_general_ci
                EOD
        ],
        [
            'postgresql',
            '16',
            <<<'EOD'
                 database_name | charset |  collation
                ---------------+---------+-------------
                 postgres      | UTF8    | en_US.UTF-8
                 template1     | UTF8    | en_US.UTF-8
                 template0     | UTF8    | en_US.UTF-8
                 vito          | UTF8    | en_US.UTF-8
                (3 rows)
                EOD
        ],
    ];
});

test('get clickhouse databases keeps unusual names and ignores other output', function () {
    $database = $this->server->database();
    $database->update(['name' => 'clickhouse', 'version' => '26.8']);

    SSH::fake(implode("\n", ['a warning', '["INFORMATION_SCHEMA"]', '["default"]', '["my shop"]', '["a\tb"]', '["q\"\'`"]', '["back\\\\slash"]', '["information_schema"]', '["system"]', '[broken', '']));

    expect($database->handler()->getDatabases())->toBe([
        ['my shop', null, null],
        ["a\tb", null, null],
        ['q"\'`', null, null],
        ['back\\slash', null, null],
    ]);
});

test('clickhouse identifiers escape backslashes and backticks', function () {
    expect(Sql::clickhouseIdentifier('a\\b`c"d'))->toBe('`a\\\\b\\`c"d`');
});
