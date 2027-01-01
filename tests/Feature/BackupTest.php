<?php

use App\Actions\Backup\ManageBackup;
use App\Actions\Backup\ManageBackupFile;
use App\Actions\Backup\RestoreBackup;
use App\Actions\Backup\RunBackup;
use App\Enums\BackupFileStatus;
use App\Enums\BackupStatus;
use App\Enums\BackupType;
use App\Enums\DatabaseStatus;
use App\Enums\ServerStatus;
use App\Enums\ServiceStatus;
use App\Events\SocketEvent;
use App\Facades\Notifier;
use App\Facades\SSH;
use App\Jobs\Backup\DeleteFileJob;
use App\Jobs\Backup\DeleteJob;
use App\Jobs\Backup\RestoreDatabaseJob;
use App\Jobs\Backup\RestoreFileJob;
use App\Jobs\Backup\RunJob;
use App\Models\Backup;
use App\Models\BackupFile;
use App\Models\Database;
use App\Models\Project;
use App\Models\Server;
use App\Models\StorageProvider;
use App\Models\User;
use App\Notifications\FailedToDeleteBackupFileFromProvider;
use App\Services\Database\Database as DatabaseHandler;
use App\SSH\Storage\S3 as S3Storage;
use App\StorageProviders\Local;
use App\StorageProviders\S3;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia;

uses(RefreshDatabase::class);

beforeEach(function () {
    Http::fake(['*/ws/broadcast' => Http::response()]);
    $this->storageProvider = StorageProvider::factory()->create([
        'user_id' => $this->user->id,
    ]);
    $this->backup = Backup::factory()->create([
        'type' => BackupType::FILE,
        'server_id' => $this->server->id,
        'storage_id' => $this->storageProvider->id,
        'path' => '/home/vito/x.com',
        'status' => null,
    ]);
    $this->backupFile = BackupFile::factory()->create([
        'backup_id' => $this->backup->id,
        'status' => BackupFileStatus::CREATED,
    ]);
});

test('backup creation rejects inaccessible storage before dispatching work', function (string $scope) {
    SSH::fake();
    Http::fake();
    Bus::fake();

    $storage = StorageProvider::factory()->create([
        'user_id' => $scope === 'foreign-owner' ? User::factory()->create()->id : $this->user->id,
        'project_id' => $scope === 'foreign-project' ? Project::factory()->create()->id : null,
    ]);

    $response = $this->actingAs($this->user)->post(route('backups.store', ['server' => $this->server]), [
        'type' => BackupType::FILE->value,
        'path' => '/home/vito/private',
        'storage' => $storage->id,
        'interval' => '0 * * * *',
        'keep' => 10,
    ]);

    $response->assertSessionHasErrors(['storage' => 'The selected storage is invalid.']);

    $this->assertDatabaseMissing('backups', ['storage_id' => $storage->id]);
    Bus::assertNothingDispatched();
    Http::assertNothingSent();
})->with(['foreign-owner', 'foreign-project']);

test('backup creation accepts owned storage in the server project or globally', function (bool $global) {
    SSH::fake();
    Http::fake();
    Bus::fake();

    $storage = StorageProvider::factory()->create([
        'user_id' => $this->user->id,
        'project_id' => $global ? null : $this->server->project_id,
    ]);

    $this->actingAs($this->user)->post(route('backups.store', ['server' => $this->server]), [
        'type' => BackupType::FILE->value,
        'path' => '/home/vito/private',
        'storage' => $storage->id,
        'interval' => '0 * * * *',
        'keep' => 10,
    ])->assertSessionDoesntHaveErrors()->assertRedirect();

    $this->assertDatabaseHas('backups', ['storage_id' => $storage->id, 'server_id' => $this->server->id]);
})->with([true, false]);

test('backup model can have path field', function () {
    $server = Server::factory()->create();
    $storage = StorageProvider::factory()->create();

    $backup = Backup::create([
        'type' => BackupType::FILE,
        'server_id' => $server->id,
        'storage_id' => $storage->id,
        'path' => '/var/www/html',
        'interval' => '0 0 * * *',
        'keep_backups' => 5,
        'status' => null,
    ]);

    expect($backup)->toBeInstanceOf(Backup::class);
    expect($backup->type)->toEqual(BackupType::FILE);
    expect($backup->path)->toEqual('/var/www/html');
    expect($backup->database_id)->toBeNull();
    expect($backup->storage_id)->toEqual($storage->id);
});

test('backup model can have database field', function () {
    $server = Server::factory()->create();
    $storage = StorageProvider::factory()->create();
    $database = $server->databases()->create([
        'name' => 'test_db',
        'status' => 'ready',
    ]);

    $backup = Backup::create([
        'type' => BackupType::DATABASE,
        'server_id' => $server->id,
        'storage_id' => $storage->id,
        'database_id' => $database->id,
        'interval' => '0 0 * * *',
        'keep_backups' => 5,
        'status' => null,
    ]);

    expect($backup)->toBeInstanceOf(Backup::class);
    expect($backup->type)->toEqual(BackupType::DATABASE);
    expect($backup->database_id)->toEqual($database->id);
    expect($backup->path)->toBeNull();
    expect($backup->storage_id)->toEqual($storage->id);
});

test('create database backup', function (string $db, string $version) {
    SSH::fake();
    Http::fake([
        '*oauth2/token' => Http::response([
            'access_token' => 'fresh-access',
            'expires_in' => 14400,
        ]),
        '*' => Http::response([], 200),
    ]);

    vitoPestFeatureBackupTestSetupDatabase($db, $version);

    $this->actingAs($this->user);

    $database = Database::factory()->create([
        'server_id' => $this->server,
    ]);

    $storage = StorageProvider::factory()->dropbox()->create([
        'user_id' => $this->user->id,
    ]);

    $this->post(route('backups.store', [
        'server' => $this->server,
    ]), [
        'type' => 'database',
        'database' => $database->id,
        'storage' => $storage->id,
        'interval' => '0 * * * *',
        'keep' => '10',
    ])
        ->assertSessionDoesntHaveErrors();

    $this->assertDatabaseHas('backups', [
        'status' => null,
    ]);

    $this->assertDatabaseHas('backup_files', [
        'status' => BackupFileStatus::CREATED,
    ]);
})->with('data');

test('create custom interval database backup', function () {
    Bus::fake();

    $this->actingAs($this->user);

    $database = Database::factory()->create([
        'server_id' => $this->server,
    ]);

    $storage = StorageProvider::factory()->dropbox()->create([
        'user_id' => $this->user->id,
    ]);

    $this->post(route('backups.store', ['server' => $this->server]), [
        'type' => 'database',
        'database' => $database->id,
        'storage' => $storage->id,
        'interval' => 'custom',
        'custom_interval' => '* * * * *',
        'keep' => '10',
    ])
        ->assertSessionDoesntHaveErrors();

    $this->assertDatabaseHas('backups', [
        'status' => null,
    ]);
});

test('see database backups list', function () {
    $this->actingAs($this->user);

    $database = Database::factory()->create([
        'server_id' => $this->server,
    ]);

    $storage = StorageProvider::factory()->dropbox()->create([
        'user_id' => $this->user->id,
    ]);

    Backup::factory()->create([
        'server_id' => $this->server->id,
        'database_id' => $database->id,
        'storage_id' => $storage->id,
    ]);

    $this->get(route('backups', ['server' => $this->server]))
        ->assertSuccessful();
});

test('update database backup', function () {
    $this->actingAs($this->user);

    $database = Database::factory()->create([
        'server_id' => $this->server,
    ]);

    $storage = StorageProvider::factory()->dropbox()->create([
        'user_id' => $this->user->id,
    ]);

    $backup = Backup::factory()->create([
        'server_id' => $this->server->id,
        'database_id' => $database->id,
        'storage_id' => $storage->id,
        'interval' => '0 * * * *',
        'keep_backups' => 5,
    ]);

    $this->patch(route('backups.update', [
        'server' => $this->server,
        'backup' => $backup,
    ]), [
        'interval' => '0 0 * * *',
        'keep' => 10,
    ])
        ->assertSessionDoesntHaveErrors();

    $this->assertDatabaseHas('backups', [
        'id' => $backup->id,
        'interval' => '0 0 * * *',
        'keep_backups' => 10,
    ]);
});

test('delete database backup', function (string $db, string $version) {
    vitoPestFeatureBackupTestSetupDatabase($db, $version);

    $this->actingAs($this->user);

    $database = Database::factory()->create([
        'server_id' => $this->server,
    ]);

    $storage = StorageProvider::factory()->dropbox()->create([
        'user_id' => $this->user->id,
    ]);

    $backup = Backup::factory()->create([
        'server_id' => $this->server->id,
        'database_id' => $database->id,
        'storage_id' => $storage->id,
    ]);

    $this->delete(route('backups.destroy', ['server' => $this->server, 'backup' => $backup]))
        ->assertSessionDoesntHaveErrors();

    $this->assertDatabaseMissing('backups', [
        'id' => $backup->id,
    ]);
})->with('data');

test('file restore validation requires path', function () {
    $this->expectException(ValidationException::class);
    $this->expectExceptionMessage('The path field is required.');

    app(RestoreBackup::class)->restore($this->backupFile, []);
});

test('file restore validation path must be string', function () {
    $this->expectException(ValidationException::class);
    $this->expectExceptionMessage('The path field must be a string.');

    app(RestoreBackup::class)->restore($this->backupFile, [
        'path' => 123,
    ]);
});

test('file restore validation path must not be empty', function () {
    $this->expectException(ValidationException::class);
    $this->expectExceptionMessage('The path field is required.');

    app(RestoreBackup::class)->restore($this->backupFile, [
        'path' => '',
    ]);
});

test('file restore sets correct status and restored to', function () {
    Bus::fake();

    app(RestoreBackup::class)->restore($this->backupFile, [
        'path' => '/home/vito/restored-x.com',
        'owner' => 'vito:vito',
        'permissions' => '755',
    ]);

    $this->backupFile->refresh();

    expect($this->backupFile->status)->toEqual(BackupFileStatus::RESTORING);
    expect($this->backupFile->restored_to)->toEqual('/home/vito/restored-x.com');
});

test('file restore dispatches job', function () {
    Bus::fake();

    app(RestoreBackup::class)->restore($this->backupFile, [
        'path' => '/home/vito/restored-x.com',
        'owner' => 'vito:vito',
        'permissions' => '755',
    ]);

    Bus::assertDispatched(RestoreFileJob::class);
});

test('database restore validation requires database', function () {
    $databaseBackup = Backup::factory()->create([
        'type' => BackupType::DATABASE,
        'server_id' => $this->server->id,
        'storage_id' => $this->storageProvider->id,
        'database_id' => 1,
        'status' => null,
    ]);
    $databaseBackupFile = BackupFile::factory()->create([
        'backup_id' => $databaseBackup->id,
        'status' => BackupFileStatus::CREATED,
    ]);

    $this->expectException(ValidationException::class);
    $this->expectExceptionMessage('The database field is required.');

    app(RestoreBackup::class)->restore($databaseBackupFile, []);
});

test('database restore validation database must exist', function () {
    $databaseBackup = Backup::factory()->create([
        'type' => BackupType::DATABASE,
        'server_id' => $this->server->id,
        'storage_id' => $this->storageProvider->id,
        'database_id' => 1,
        'status' => null,
    ]);
    $databaseBackupFile = BackupFile::factory()->create([
        'backup_id' => $databaseBackup->id,
        'status' => BackupFileStatus::CREATED,
    ]);

    $this->expectException(ValidationException::class);
    $this->expectExceptionMessage('The selected database is invalid.');

    app(RestoreBackup::class)->restore($databaseBackupFile, [
        'database' => 999,
    ]);
});

test('restore database backup', function (string $db, string $version) {
    Http::fake([
        '*oauth2/token' => Http::response([
            'access_token' => 'fresh-access',
            'expires_in' => 14400,
        ]),
        '*' => Http::response([], 200),
    ]);
    SSH::fake('{"id": "id:a4ayc", "size": 1024}');

    vitoPestFeatureBackupTestSetupDatabase($db, $version);

    $this->actingAs($this->user);

    $database = Database::factory()->create([
        'server_id' => $this->server,
    ]);

    $storage = StorageProvider::factory()->dropbox()->create([
        'user_id' => $this->user->id,
    ]);

    $backup = Backup::factory()->create([
        'server_id' => $this->server->id,
        'database_id' => $database->id,
        'storage_id' => $storage->id,
    ]);

    $backupFile = app(RunBackup::class)->run($backup);

    $this->post(route('backup-files.restore', [
        'server' => $this->server,
        'backup' => $backup,
        'backupFile' => $backupFile,
    ]), [
        'database' => $database->id,
    ])
        ->assertSessionDoesntHaveErrors();

    $this->assertDatabaseHas('backup_files', [
        'id' => $backupFile->id,
        'status' => BackupFileStatus::RESTORED,
    ]);
})->with('data');

test('database backup and restore are streamed', function (string $db, string $version) {
    Http::fake([
        '*oauth2/token' => Http::response([
            'access_token' => 'fresh-access',
            'expires_in' => 14400,
        ]),
        '*' => Http::response([], 200),
    ]);
    SSH::fake('{"id": "id:a4ayc", "size": 1024}');

    vitoPestFeatureBackupTestSetupDatabase($db, $version);

    $this->actingAs($this->user);

    $database = Database::factory()->create([
        'server_id' => $this->server,
    ]);

    $storage = StorageProvider::factory()->dropbox()->create([
        'user_id' => $this->user->id,
    ]);

    $backup = Backup::factory()->create([
        'server_id' => $this->server->id,
        'database_id' => $database->id,
        'storage_id' => $storage->id,
    ]);

    $backupFile = app(RunBackup::class)->run($backup);

    SSH::assertExecutedContains('| ');
    SSH::assertExecutedContains('gzip');
    SSH::assertNotExecutedContains('unzip');

    $this->post(route('backup-files.restore', [
        'server' => $this->server,
        'backup' => $backup,
        'backupFile' => $backupFile,
    ]), [
        'database' => $database->id,
    ])
        ->assertSessionDoesntHaveErrors();

    SSH::assertExecutedContains('gunzip -c');
})->with('data');

test('database backup captures compressed size', function () {
    Http::fake();
    SSH::fake('12345');

    vitoPestFeatureBackupTestSetupDatabase('mysql', '8.4');

    $database = Database::factory()->create([
        'server_id' => $this->server,
    ]);

    $storage = StorageProvider::factory()->create([
        'user_id' => $this->user->id,
        'provider' => Local::id(),
        'credentials' => ['path' => '/home/vito/backups'],
    ]);

    $backup = Backup::factory()->create([
        'server_id' => $this->server->id,
        'database_id' => $database->id,
        'storage_id' => $storage->id,
    ]);

    $backupFile = app(RunBackup::class)->run($backup);

    $this->assertDatabaseHas('backup_files', [
        'id' => $backupFile->id,
        'status' => BackupFileStatus::CREATED,
        'size' => 12345,
    ]);
});

test('database backup file uses sql gz extension', function () {
    $database = Database::factory()->create([
        'server_id' => $this->server,
    ]);

    $storage = StorageProvider::factory()->dropbox()->create([
        'user_id' => $this->user->id,
    ]);

    $backup = Backup::factory()->create([
        'type' => BackupType::DATABASE,
        'server_id' => $this->server->id,
        'database_id' => $database->id,
        'storage_id' => $storage->id,
    ]);

    $file = BackupFile::factory()->create([
        'backup_id' => $backup->id,
        'name' => 'db-20260101000000',
    ]);

    expect($file->tempPath())->toEndWith('.sql.gz');
    expect($file->path())->toEndWith('.sql.gz');
});

test('file backup file uses tar gz extension', function () {
    expect($this->backupFile->tempPath())->toEndWith('.tar.gz');
});

test('can disable backup', function () {
    $this->actingAs($this->user);

    $backup = Backup::factory()->create([
        'type' => BackupType::FILE,
        'server_id' => $this->server->id,
        'storage_id' => $this->storageProvider->id,
        'path' => '/home/vito/x.com',
        'status' => null,
        'enabled' => true,
    ]);

    $this->post(route('backups.disable', ['server' => $this->server, 'backup' => $backup]))
        ->assertSessionDoesntHaveErrors();

    $this->assertDatabaseHas('backups', [
        'id' => $backup->id,
        'enabled' => false,
        'status' => null,
    ]);
});

test('can enable backup', function () {
    $this->actingAs($this->user);

    $backup = Backup::factory()->create([
        'type' => BackupType::FILE,
        'server_id' => $this->server->id,
        'storage_id' => $this->storageProvider->id,
        'path' => '/home/vito/x.com',
        'status' => null,
        'enabled' => false,
    ]);

    $this->post(route('backups.enable', ['server' => $this->server, 'backup' => $backup]))
        ->assertSessionDoesntHaveErrors();

    $this->assertDatabaseHas('backups', [
        'id' => $backup->id,
        'enabled' => true,
        'status' => null,
    ]);
});

test('cannot enable a backup being deleted', function () {
    $this->actingAs($this->user);

    $backup = Backup::factory()->create([
        'type' => BackupType::FILE,
        'server_id' => $this->server->id,
        'storage_id' => $this->storageProvider->id,
        'path' => '/home/vito/x.com',
        'status' => BackupStatus::DELETING,
        'enabled' => false,
    ]);

    $this->post(route('backups.enable', ['server' => $this->server, 'backup' => $backup]))
        ->assertSessionHasErrors('backup');

    $this->assertDatabaseHas('backups', [
        'id' => $backup->id,
        'enabled' => false,
        'status' => BackupStatus::DELETING->value,
    ]);
});

test('delete orphaned backup file hard deletes without dispatching job', function () {
    DB::statement('PRAGMA defer_foreign_keys = ON');
    Bus::fake();

    $backup = Backup::factory()->create([
        'type' => BackupType::DATABASE,
        'server_id' => 999999,
        'storage_id' => $this->storageProvider->id,
        'status' => null,
    ]);
    $file = BackupFile::factory()->create([
        'backup_id' => $backup->id,
        'status' => BackupFileStatus::CREATED,
    ]);

    app(ManageBackupFile::class)->delete($file);

    $this->assertDatabaseMissing('backup_files', ['id' => $file->id]);
    Bus::assertNotDispatched(DeleteFileJob::class);
});

test('deleting a server row cascades to its backups and backup files', function () {
    $server = Server::factory()->create([
        'project_id' => $this->user->currentProject->id,
        'user_id' => $this->user->id,
    ]);
    $backup = Backup::factory()->create([
        'type' => BackupType::FILE,
        'server_id' => $server->id,
        'storage_id' => $this->storageProvider->id,
        'path' => '/home/vito/y.com',
        'status' => null,
    ]);
    $file = BackupFile::factory()->create([
        'backup_id' => $backup->id,
        'status' => BackupFileStatus::CREATED,
    ]);

    DB::table('servers')->where('id', $server->id)->delete();

    $this->assertDatabaseMissing('backups', ['id' => $backup->id]);
    $this->assertDatabaseMissing('backup_files', ['id' => $file->id]);
});

test('see global backups list scoped to current project', function () {
    $this->actingAs($this->user);

    $secondServer = Server::factory()->create([
        'project_id' => $this->server->project_id,
        'user_id' => $this->user->id,
    ]);
    $secondBackup = Backup::factory()->create([
        'type' => BackupType::FILE,
        'server_id' => $secondServer->id,
        'storage_id' => $this->storageProvider->id,
        'path' => '/home/vito/y.com',
        'status' => null,
    ]);

    $otherProject = Project::factory()->create();
    $otherServer = Server::factory()->create([
        'project_id' => $otherProject->id,
        'user_id' => $this->user->id,
    ]);
    $otherBackup = Backup::factory()->create([
        'type' => BackupType::FILE,
        'server_id' => $otherServer->id,
        'storage_id' => $this->storageProvider->id,
        'path' => '/home/vito/z.com',
        'status' => null,
    ]);

    $this->get(route('backups.all'))
        ->assertSuccessful()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('backups/index')
            ->where('backups.data', function ($rows) use ($secondBackup, $otherBackup): bool {
                $ids = collect($rows)->pluck('id');

                return $ids->contains($this->backup->id)
                    && $ids->contains($secondBackup->id)
                    && ! $ids->contains($otherBackup->id);
            })
        );
});

test('per server backups list is filtered to server', function () {
    $this->actingAs($this->user);

    $secondServer = Server::factory()->create([
        'project_id' => $this->server->project_id,
        'user_id' => $this->user->id,
    ]);
    $secondBackup = Backup::factory()->create([
        'type' => BackupType::FILE,
        'server_id' => $secondServer->id,
        'storage_id' => $this->storageProvider->id,
        'path' => '/home/vito/y.com',
        'status' => null,
    ]);

    $this->get(route('backups', ['server' => $secondServer]))
        ->assertSuccessful()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('backups/index')
            ->where('backups.data', function ($rows) use ($secondBackup): bool {
                $ids = collect($rows)->pluck('id');

                return $ids->contains($secondBackup->id) && ! $ids->contains($this->backup->id);
            })
        );
});

test('backup run captures database engine and version', function () {
    Http::fake();
    SSH::fake('8.0.36');

    vitoPestFeatureBackupTestSetupDatabase('mysql', '8.4');

    $database = Database::factory()->create([
        'server_id' => $this->server,
    ]);

    $storage = StorageProvider::factory()->create([
        'user_id' => $this->user->id,
        'provider' => Local::id(),
        'credentials' => ['path' => '/home/vito/backups'],
    ]);

    $backup = Backup::factory()->create([
        'server_id' => $this->server->id,
        'database_id' => $database->id,
        'storage_id' => $storage->id,
    ]);

    $backupFile = app(RunBackup::class)->run($backup);

    $this->assertDatabaseHas('backup_files', [
        'id' => $backupFile->id,
        'status' => BackupFileStatus::CREATED,
        'database_engine' => 'mysql',
        'database_version' => '8.0.36',
    ]);
});

test('file backup to local storage quotes paths with special characters', function () {
    Http::fake();
    SSH::fake();

    $path = '/home/vito/it\'s & $(x)';

    $storage = StorageProvider::factory()->create([
        'user_id' => $this->user->id,
        'provider' => Local::id(),
        'credentials' => ['path' => '/home/vito/backups'],
    ]);

    $backup = Backup::factory()->create([
        'type' => BackupType::FILE,
        'server_id' => $this->server->id,
        'storage_id' => $storage->id,
        'path' => $path,
    ]);

    $backupFile = app(RunBackup::class)->run($backup);
    $remotePath = $backupFile->path();

    SSH::assertExecutedContains('test -e '.escapeshellarg($path));
    SSH::assertExecutedContains('basename '.escapeshellarg($path));
    SSH::assertExecutedContains('mkdir -p '.escapeshellarg(dirname($remotePath)));
    SSH::assertExecutedContains('cp '.escapeshellarg($backupFile->tempPath()).' '.escapeshellarg($remotePath));

    $backupFile->deleteFile();

    SSH::assertExecutedContains('rm -rf '.escapeshellarg($remotePath));
    SSH::assertNotExecutedContains('&amp;');
});

test('backup run succeeds with null version when version query yields nothing', function () {
    Http::fake();
    SSH::fake();

    vitoPestFeatureBackupTestSetupDatabase('mysql', '8.4');

    $database = Database::factory()->create([
        'server_id' => $this->server,
    ]);

    $storage = StorageProvider::factory()->create([
        'user_id' => $this->user->id,
        'provider' => Local::id(),
        'credentials' => ['path' => '/home/vito/backups'],
    ]);

    $backup = Backup::factory()->create([
        'server_id' => $this->server->id,
        'database_id' => $database->id,
        'storage_id' => $storage->id,
    ]);

    $backupFile = app(RunBackup::class)->run($backup);

    $this->assertDatabaseHas('backup_files', [
        'id' => $backupFile->id,
        'status' => BackupFileStatus::CREATED,
        'database_engine' => 'mysql',
        'database_version' => null,
    ]);
});

test('restore to database on same server without metadata is allowed', function () {
    Bus::fake();

    $this->actingAs($this->user);

    $backupFile = vitoPestFeatureBackupTestDatabaseBackupFile();
    $targetDatabase = Database::factory()->create(['server_id' => $this->server->id]);

    vitoPestFeatureBackupTestPostRestore($backupFile, $targetDatabase)
        ->assertSessionDoesntHaveErrors();

    Bus::assertDispatched(RestoreDatabaseJob::class);
});

test('restore to compatible server is allowed', function () {
    Bus::fake();

    $this->actingAs($this->user);

    $backupFile = vitoPestFeatureBackupTestDatabaseBackupFile(['database_engine' => 'mysql', 'database_version' => '8.0.36']);
    $targetServer = vitoPestFeatureBackupTestCreateTargetServer('mysql', '8.4');
    $targetDatabase = Database::factory()->create(['server_id' => $targetServer->id]);

    vitoPestFeatureBackupTestPostRestore($backupFile, $targetDatabase)
        ->assertSessionDoesntHaveErrors();

    Bus::assertDispatched(RestoreDatabaseJob::class);

    expect($backupFile->refresh()->restored_to)->toEqual("{$targetDatabase->name} ({$targetServer->name})");
});

test('restore to server with lower version is rejected', function () {
    Bus::fake();

    $this->actingAs($this->user);

    $backupFile = vitoPestFeatureBackupTestDatabaseBackupFile(['database_engine' => 'mysql', 'database_version' => '8.0.36']);
    $targetServer = vitoPestFeatureBackupTestCreateTargetServer('mysql', '5.7');
    $targetDatabase = Database::factory()->create(['server_id' => $targetServer->id]);

    vitoPestFeatureBackupTestPostRestore($backupFile, $targetDatabase)
        ->assertSessionHasErrors('database');

    Bus::assertNotDispatched(RestoreDatabaseJob::class);
});

test('restore to server with different engine is rejected', function () {
    Bus::fake();

    $this->actingAs($this->user);

    $backupFile = vitoPestFeatureBackupTestDatabaseBackupFile(['database_engine' => 'mysql', 'database_version' => '8.0.36']);
    $targetServer = vitoPestFeatureBackupTestCreateTargetServer('mariadb', '11.4');
    $targetDatabase = Database::factory()->create(['server_id' => $targetServer->id]);

    vitoPestFeatureBackupTestPostRestore($backupFile, $targetDatabase)
        ->assertSessionHasErrors('database');

    Bus::assertNotDispatched(RestoreDatabaseJob::class);
});

test('restore without metadata to another server is rejected', function () {
    Bus::fake();

    $this->actingAs($this->user);

    $backupFile = vitoPestFeatureBackupTestDatabaseBackupFile();
    $targetServer = vitoPestFeatureBackupTestCreateTargetServer('mysql', '8.4');
    $targetDatabase = Database::factory()->create(['server_id' => $targetServer->id]);

    vitoPestFeatureBackupTestPostRestore($backupFile, $targetDatabase)
        ->assertSessionHasErrors('database');

    Bus::assertNotDispatched(RestoreDatabaseJob::class);
});

test('restore from local storage to another server is rejected', function () {
    Bus::fake();

    $this->actingAs($this->user);

    $localStorage = StorageProvider::factory()->create([
        'user_id' => $this->user->id,
        'provider' => Local::id(),
        'credentials' => ['path' => '/home/vito/backups'],
    ]);
    $backupFile = vitoPestFeatureBackupTestDatabaseBackupFile(['database_engine' => 'mysql', 'database_version' => '8.0.36'], $localStorage);
    $targetServer = vitoPestFeatureBackupTestCreateTargetServer('mysql', '8.4');
    $targetDatabase = Database::factory()->create(['server_id' => $targetServer->id]);

    vitoPestFeatureBackupTestPostRestore($backupFile, $targetDatabase)
        ->assertSessionHasErrors('database');

    Bus::assertNotDispatched(RestoreDatabaseJob::class);
});

test('restore to database in another project is rejected', function () {
    Bus::fake();

    $this->actingAs($this->user);

    $backupFile = vitoPestFeatureBackupTestDatabaseBackupFile(['database_engine' => 'mysql', 'database_version' => '8.0.36']);
    $otherProject = Project::factory()->create();
    $targetServer = vitoPestFeatureBackupTestCreateTargetServer('mysql', '8.4', $otherProject->id);
    $targetDatabase = Database::factory()->create(['server_id' => $targetServer->id]);

    vitoPestFeatureBackupTestPostRestore($backupFile, $targetDatabase)
        ->assertSessionHasErrors('database');

    $foreign = session('errors')->get('database');
    $targetDatabase->forceDelete();
    vitoPestFeatureBackupTestPostRestore($backupFile, $targetDatabase);

    expect(session('errors')->get('database'))->toBe($foreign);

    Bus::assertNotDispatched(RestoreDatabaseJob::class);
});

test('restore to not ready server is rejected', function () {
    Bus::fake();

    $this->actingAs($this->user);

    $backupFile = vitoPestFeatureBackupTestDatabaseBackupFile(['database_engine' => 'mysql', 'database_version' => '8.0.36']);
    $targetServer = vitoPestFeatureBackupTestCreateTargetServer('mysql', '8.4');
    $targetServer->update(['status' => ServerStatus::INSTALLING]);
    $targetDatabase = Database::factory()->create(['server_id' => $targetServer->id]);

    vitoPestFeatureBackupTestPostRestore($backupFile, $targetDatabase)
        ->assertSessionHasErrors('database');

    Bus::assertNotDispatched(RestoreDatabaseJob::class);
});

test('restore to not ready database is rejected', function () {
    Bus::fake();

    $this->actingAs($this->user);

    $backupFile = vitoPestFeatureBackupTestDatabaseBackupFile(['database_engine' => 'mysql', 'database_version' => '8.0.36']);
    $targetServer = vitoPestFeatureBackupTestCreateTargetServer('mysql', '8.4');
    $targetDatabase = Database::factory()->create([
        'server_id' => $targetServer->id,
        'status' => DatabaseStatus::DELETING,
    ]);

    vitoPestFeatureBackupTestPostRestore($backupFile, $targetDatabase)
        ->assertSessionHasErrors('database');

    Bus::assertNotDispatched(RestoreDatabaseJob::class);
});

test('restore to soft deleted database is rejected', function () {
    Bus::fake();

    $this->actingAs($this->user);

    $backupFile = vitoPestFeatureBackupTestDatabaseBackupFile(['database_engine' => 'mysql', 'database_version' => '8.0.36']);
    $targetServer = vitoPestFeatureBackupTestCreateTargetServer('mysql', '8.4');
    $targetDatabase = Database::factory()->create(['server_id' => $targetServer->id]);
    $targetDatabase->delete();

    vitoPestFeatureBackupTestPostRestore($backupFile, $targetDatabase)
        ->assertSessionHasErrors('database');

    Bus::assertNotDispatched(RestoreDatabaseJob::class);
});

test('restore is rejected when target version cannot be determined', function () {
    Bus::fake();

    $this->actingAs($this->user);

    $backupFile = vitoPestFeatureBackupTestDatabaseBackupFile(['database_engine' => 'mysql', 'database_version' => '8.0.36']);
    $targetServer = vitoPestFeatureBackupTestCreateTargetServer('mysql', 'latest');
    $targetDatabase = Database::factory()->create(['server_id' => $targetServer->id]);

    vitoPestFeatureBackupTestPostRestore($backupFile, $targetDatabase)
        ->assertSessionHasErrors('database');

    Bus::assertNotDispatched(RestoreDatabaseJob::class);
});

test('restore allows less precise target version', function () {
    Bus::fake();

    $this->actingAs($this->user);

    $backupFile = vitoPestFeatureBackupTestDatabaseBackupFile(['database_engine' => 'mysql', 'database_version' => '8.0.39']);
    $targetServer = vitoPestFeatureBackupTestCreateTargetServer('mysql', '8.0');
    $targetDatabase = Database::factory()->create(['server_id' => $targetServer->id]);

    vitoPestFeatureBackupTestPostRestore($backupFile, $targetDatabase)
        ->assertSessionDoesntHaveErrors();

    Bus::assertDispatched(RestoreDatabaseJob::class);
});

test('restore with foreign backup file returns 404', function () {
    Bus::fake();

    $this->actingAs($this->user);

    $backupFile = vitoPestFeatureBackupTestDatabaseBackupFile();
    $foreignFile = vitoPestFeatureBackupTestDatabaseBackupFile();
    $targetDatabase = Database::factory()->create(['server_id' => $this->server->id]);

    $this->post(route('backup-files.restore', [
        'server' => $this->server,
        'backup' => $backupFile->backup,
        'backupFile' => $foreignFile,
    ]), [
        'database' => $targetDatabase->id,
    ])->assertNotFound();

    Bus::assertNotDispatched(RestoreDatabaseJob::class);
});

test('delete with foreign backup file returns 404', function () {
    $this->actingAs($this->user);

    $backupFile = vitoPestFeatureBackupTestDatabaseBackupFile();
    $foreignFile = vitoPestFeatureBackupTestDatabaseBackupFile();

    $this->delete(route('backup-files.destroy', [
        'server' => $this->server,
        'backup' => $backupFile->backup,
        'backupFile' => $foreignFile,
    ]))->assertNotFound();

    $this->assertDatabaseHas('backup_files', [
        'id' => $foreignFile->id,
        'status' => BackupFileStatus::CREATED,
    ]);
});

test('restore backup on another server', function () {
    Http::fake([
        '*oauth2/token' => Http::response([
            'access_token' => 'fresh-access',
            'expires_in' => 14400,
        ]),
        '*' => Http::response([], 200),
    ]);
    SSH::fake();

    $this->actingAs($this->user);

    $backupFile = vitoPestFeatureBackupTestDatabaseBackupFile(['database_engine' => 'mysql', 'database_version' => '8.0.36']);
    $targetServer = vitoPestFeatureBackupTestCreateTargetServer('mysql', '8.4');
    $targetDatabase = Database::factory()->create(['server_id' => $targetServer->id]);

    vitoPestFeatureBackupTestPostRestore($backupFile, $targetDatabase)
        ->assertSessionDoesntHaveErrors();

    $backupFile->refresh();

    expect($backupFile->status)->toEqual(BackupFileStatus::RESTORED);
    expect($backupFile->restored_to)->toEqual("{$targetDatabase->name} ({$targetServer->name})");
});

test('temp path uses target server ssh user', function () {
    $targetServer = Server::factory()->create([
        'project_id' => $this->server->project_id,
        'user_id' => $this->user->id,
        'ssh_user' => 'other-user',
    ]);

    expect($this->backupFile->tempPath())->toStartWith('/home/vito/');
    expect($this->backupFile->restoreTempPath($targetServer))->toStartWith('/home/other-user/');
});

test('version gte', function (string $target, string $source, bool $expected) {
    expect(BackupFile::versionGte($target, $source))->toBe($expected);
})->with('versionComparisons');

/**
 * @return array<int, array<int, string|bool>>
 */
dataset('versionComparisons', function () {
    return [
        ['8.4', '8.0.36', true],
        ['8.0', '8.0.39', true],
        ['16', '16.4', true],
        ['15', '16.1', false],
        ['5.7', '8.0.36', false],
        ['10.11.6', '10.11.6', true],
        ['11.4', '10.11.6', true],
    ];
});

test('normalize version', function () {
    expect(BackupFile::normalizeVersion("8.0.42\n0.24.04"))->toBe('8.0.42');
    expect(BackupFile::normalizeVersion('16'))->toBe('16');
    expect(BackupFile::normalizeVersion('10.11.6-MariaDB'))->toBe('10.11.6');
    expect(BackupFile::normalizeVersion('latest'))->toBeNull();
    expect(BackupFile::normalizeVersion(''))->toBeNull();
    expect(BackupFile::normalizeVersion(null))->toBeNull();
});

/**
 * @param  array<string, mixed>  $fileAttributes
 */
function vitoPestFeatureBackupTestDatabaseBackupFile(array $fileAttributes = [], ?StorageProvider $storage = null): BackupFile
{
    $database = Database::factory()->create(['server_id' => test()->server->id]);
    $backup = Backup::factory()->create([
        'type' => BackupType::DATABASE,
        'server_id' => test()->server->id,
        'database_id' => $database->id,
        'storage_id' => ($storage ?? StorageProvider::factory()->dropbox()->create(['user_id' => test()->user->id]))->id,
        'status' => null,
    ]);

    return BackupFile::factory()->create([
        'backup_id' => $backup->id,
        'status' => BackupFileStatus::CREATED,
        ...$fileAttributes,
    ]);
}

function vitoPestFeatureBackupTestCreateTargetServer(string $engine, string $version, ?int $projectId = null): Server
{
    $server = Server::factory()->create([
        'project_id' => $projectId ?? test()->server->project_id,
        'user_id' => test()->user->id,
    ]);
    $server->services()->create([
        'type' => 'database',
        'name' => $engine,
        'version' => $version,
    ]);

    return $server;
}

function vitoPestFeatureBackupTestPostRestore(BackupFile $backupFile, Database $targetDatabase): TestResponse
{
    return test()->post(route('backup-files.restore', [
        'server' => $backupFile->backup->server_id,
        'backup' => $backupFile->backup_id,
        'backupFile' => $backupFile,
    ]), [
        'database' => $targetDatabase->id,
    ]);
}

function vitoPestFeatureBackupTestSetupDatabase(string $database, string $version): void
{
    test()->server->services()->where('type', 'database')->delete();

    test()->server->services()->create([
        'type' => 'database',
        'name' => $database,
        'version' => $version,
    ]);
}

/**
 * @return array<int, array<int, string>>
 */
dataset('data', function () {
    return [
        ['mysql', '8.4'],
        ['mariadb', '10.11'],
        ['postgresql', '16'],
    ];
});

function vitoPestFeatureBackupTestKeep(int $keep): void
{
    test()->storageProvider->update(['provider' => Local::id(), 'credentials' => ['path' => '/home/vito/backups']]);
    test()->backup->update(['keep_backups' => $keep]);
}

/**
 * @return array<int, BackupFile>
 */
function vitoPestFeatureBackupTestFiles(BackupFileStatus ...$statuses): array
{
    return array_map(fn (BackupFileStatus $status): BackupFile => BackupFile::factory()->create([
        'backup_id' => test()->backup->id,
        'status' => $status,
    ]), $statuses);
}

function vitoPestFeatureBackupTestFailedRun(): BackupFile
{
    SSH::fake()->execWillFail('mkdir -p');
    $file = app(RunBackup::class)->run(test()->backup);
    SSH::fake();

    return $file->refresh();
}

test('starting a run deletes nothing and storing it deletes the oldest backup', function () {
    Bus::fake();
    SSH::fake();
    vitoPestFeatureBackupTestKeep(1);

    $new = app(RunBackup::class)->run($this->backup);

    expect($this->backupFile->refresh()->status)->toBe(BackupFileStatus::CREATED);
    Bus::assertNotDispatched(DeleteFileJob::class);

    (new RunJob($new, $this->backup))->handle();

    expect($new->refresh()->status)->toBe(BackupFileStatus::CREATED)
        ->and($this->backupFile->refresh()->status)->toBe(BackupFileStatus::DELETING);
    Bus::assertDispatchedTimes(DeleteFileJob::class, 1);
});

test('failed runs delete nothing and a stored one also deletes older failed entries', function () {
    vitoPestFeatureBackupTestKeep(2);
    [$second] = vitoPestFeatureBackupTestFiles(BackupFileStatus::CREATED);

    $failed = array_map(fn (): BackupFile => vitoPestFeatureBackupTestFailedRun(), range(1, 4));

    expect($failed[3]->status)->toBe(BackupFileStatus::FAILED)
        ->and($this->backup->files()->pluck('id')->all())
        ->toBe([$this->backupFile->id, $second->id, ...array_column($failed, 'id')]);

    $third = app(RunBackup::class)->run($this->backup);

    expect($this->backup->files()->pluck('id')->all())->toBe([$second->id, $failed[3]->id, $third->id]);

    $fourth = app(RunBackup::class)->run($this->backup);

    expect($this->backup->files()->pluck('id')->all())->toBe([$third->id, $fourth->id]);
});

test('a lower number to keep applies after the next stored backup', function () {
    [$second, $third] = vitoPestFeatureBackupTestFiles(BackupFileStatus::CREATED, BackupFileStatus::RESTORED);
    vitoPestFeatureBackupTestKeep(1);

    $failed = vitoPestFeatureBackupTestFailedRun();

    expect($this->backup->files()->pluck('id')->all())
        ->toBe([$this->backupFile->id, $second->id, $third->id, $failed->id]);

    $new = app(RunBackup::class)->run($this->backup);

    expect($this->backup->files()->pluck('id')->all())->toBe([$new->id]);
});

test('retention uses the number to keep at the end of the run', function () {
    SSH::fake();
    vitoPestFeatureBackupTestKeep(1);
    [$new] = vitoPestFeatureBackupTestFiles(BackupFileStatus::CREATING);
    $new->load('backup');
    $job = new RunJob($new, $this->backup);
    Backup::query()->whereKey($this->backup->id)->update(['keep_backups' => 5]);

    $job->handle();

    $this->assertModelExists($this->backupFile);
});

test('runs of one backup that finish out of order keep the newest', function () {
    SSH::fake();
    vitoPestFeatureBackupTestKeep(1);
    [$first, $second] = vitoPestFeatureBackupTestFiles(BackupFileStatus::CREATING, BackupFileStatus::CREATING);

    (new RunJob($second, $this->backup))->handle();

    expect($this->backup->files()->pluck('id')->all())->toBe([$first->id, $second->id]);

    (new RunJob($first, $this->backup))->handle();

    expect($this->backup->files()->pluck('id')->all())->toBe([$second->id]);
});

test('retention skips a file being restored until a later run', function () {
    SSH::fake();
    vitoPestFeatureBackupTestKeep(1);
    $stale = $this->backupFile->fresh();
    $this->backupFile->update(['status' => BackupFileStatus::RESTORING]);

    app(ManageBackupFile::class)->delete($stale);
    app(RunBackup::class)->run($this->backup);

    expect($this->backupFile->refresh()->status)->toBe(BackupFileStatus::RESTORING);

    $this->backupFile->update(['status' => BackupFileStatus::RESTORED]);
    $new = app(RunBackup::class)->run($this->backup);

    expect($this->backup->files()->pluck('id')->all())->toBe([$new->id]);
});

test('retention neither re-dispatches nor counts files being deleted or whose deletion failed', function () {
    Bus::fake([DeleteFileJob::class]);
    SSH::fake();
    vitoPestFeatureBackupTestKeep(2);
    [$deleting, $deleteFailed] = vitoPestFeatureBackupTestFiles(BackupFileStatus::DELETING, BackupFileStatus::DELETE_FAILED);

    app(RunBackup::class)->run($this->backup);

    expect($this->backupFile->refresh()->status)->toBe(BackupFileStatus::CREATED)
        ->and($deleting->refresh()->status)->toBe(BackupFileStatus::DELETING)
        ->and($deleteFailed->refresh()->status)->toBe(BackupFileStatus::DELETE_FAILED);
    Bus::assertNotDispatched(DeleteFileJob::class);
});

test('a failed entry stays failed until storage deletes its file', function () {
    Notification::fake();
    vitoPestFeatureBackupTestKeep(1);
    $error = 'SSH command failed with an error';
    $this->backupFile->forceFill(['status' => BackupFileStatus::FAILED, 'message' => $error])->save();
    $expired = $this->backupFile;
    [$latest] = vitoPestFeatureBackupTestFiles(BackupFileStatus::CREATED);

    SSH::fake()->execWillFail();
    app(ManageBackupFile::class)->deleteExpired($latest);
    app(ManageBackupFile::class)->deleteExpired($latest);

    expect($expired->refresh())
        ->status->toBe(BackupFileStatus::FAILED)
        ->message->toStartWith($error."\nYour storage could not delete the file of this run: ")
        ->and(substr_count($expired->message, 'Your storage'))->toBe(1);
    Notification::assertSentToTimes($this->notificationChannel, FailedToDeleteBackupFileFromProvider::class, 1);

    SSH::fake();
    app(ManageBackupFile::class)->deleteExpired($latest);

    $this->assertModelMissing($expired);
    expect($this->backup->files()->pluck('id')->all())->toBe([$latest->id]);
});

test('an entry whose deletion still waits gets no second job', function () {
    Bus::fake([DeleteFileJob::class]);
    vitoPestFeatureBackupTestKeep(1);
    $this->backupFile->update(['status' => BackupFileStatus::FAILED]);
    [$latest] = vitoPestFeatureBackupTestFiles(BackupFileStatus::CREATED);

    app(ManageBackupFile::class)->deleteExpired($latest);
    app(ManageBackupFile::class)->deleteExpired($latest);

    Bus::assertDispatchedTimes(DeleteFileJob::class, 1);
});

test('a refused entry is tried again when its deletion has ended', function () {
    vitoPestFeatureBackupTestKeep(1);
    $this->backupFile->update(['status' => BackupFileStatus::FAILED]);
    [$latest] = vitoPestFeatureBackupTestFiles(BackupFileStatus::CREATED);
    SSH::fake()->execWillFail();
    app(ManageBackupFile::class)->deleteExpired($latest);

    Bus::fake([DeleteFileJob::class]);
    app(ManageBackupFile::class)->deleteExpired($latest);

    Bus::assertDispatchedTimes(DeleteFileJob::class, 1);
});

test('a database that reports no change for a repeated status does not block a deletion', function (BackupFileStatus $status) {
    SSH::fake();
    vitoPestFeatureBackupTestKeep(1);
    $this->backupFile->update(['status' => $status]);
    DB::statement('CREATE TRIGGER unchanged_rows BEFORE UPDATE ON backup_files BEGIN SELECT RAISE(IGNORE); END');

    app(ManageBackupFile::class)->deleteWithBackup($this->backupFile);

    $this->assertModelMissing($this->backupFile);
})->with([BackupFileStatus::FAILED, BackupFileStatus::DELETING]);

test('retention tries a few failed entries at a time, in turns', function () {
    Bus::fake([DeleteFileJob::class]);
    vitoPestFeatureBackupTestKeep(1);
    $this->backupFile->delete();
    $files = vitoPestFeatureBackupTestFiles(...array_fill(0, 14, BackupFileStatus::FAILED), ...[BackupFileStatus::CREATED]);
    $tried = fn (): array => Bus::dispatched(DeleteFileJob::class)
        ->map(fn (DeleteFileJob $job): int => (fn (): int => $this->file->id)->call($job))
        ->all();

    $this->travel(1)->minutes();
    app(ManageBackupFile::class)->deleteExpired(end($files));
    expect($tried())->toBe(array_map(fn (BackupFile $file): int => $file->id, array_slice($files, 0, 10)));

    $this->travel(3)->hours();
    app(ManageBackupFile::class)->deleteExpired(end($files));
    expect(array_unique($tried()))->toHaveCount(14);
});

test('a deletion of a failed run that is cut off never makes it restorable', function () {
    Bus::fake();
    Notification::fake();
    vitoPestFeatureBackupTestKeep(1);
    $this->backupFile->update(['status' => BackupFileStatus::FAILED]);

    app(ManageBackupFile::class)->delete($this->backupFile);
    $this->travel(3)->hours();
    $this->artisan('backups:reconcile');
    (new DeleteFileJob($this->backupFile->refresh()))->failed(new Exception('The worker died'));

    expect($this->backupFile->refresh()->status)->toBe(BackupFileStatus::FAILED);
    expect(fn () => app(RestoreBackup::class)->restore($this->backupFile, [
        'path' => '/home/vito/restored',
        'owner' => 'vito:vito',
        'permissions' => '755',
    ]))->toThrow(ValidationException::class);
});

test('a missing file counts as deleted for a failed run only', function (string $provider, BackupFileStatus $status, ?BackupFileStatus $expected) {
    $this->storageProvider->update(['provider' => $provider, 'credentials' => ['host' => 'h', 'port' => 21, 'username' => 'u', 'password' => 'p', 'path' => '/b', 'ssl' => false, 'passive' => true]]);
    $this->backupFile->update(['status' => $status]);
    SSH::fake('vito-storage-file-not-found')->execWillFail(' -Q ');

    app(ManageBackupFile::class)->delete($this->backupFile);

    expect($this->backupFile->fresh()?->status)->toBe($expected);
})->with(['ftp', 'sftp'])->with([
    'failed run' => [BackupFileStatus::FAILED, null],
    'stored backup' => [BackupFileStatus::CREATED, BackupFileStatus::DELETE_FAILED],
]);

test('a failed run leaves nothing in storage', function (string $failingCommand) {
    vitoPestFeatureBackupTestKeep(5);
    SSH::fake()->execWillFail($failingCommand);

    $file = app(RunBackup::class)->run($this->backup);

    expect($file->refresh()->status)->toBe(BackupFileStatus::FAILED);
    SSH::assertExecutedContains('rm -rf '.escapeshellarg($file->path()));
    SSH::assertNotExecutedContains('rm -rf '.escapeshellarg($this->backupFile->path()));
})->with(['upload' => 'mkdir -p', 'archive' => 'tar ']);

test('an uploaded backup stays usable when its temporary file cannot be deleted', function (BackupType $type) {
    vitoPestFeatureBackupTestKeep(1);
    $old = $this->backupFile;
    if ($type === BackupType::DATABASE) {
        $old = vitoPestFeatureBackupTestDatabaseBackupFile(storage: $this->storageProvider->refresh());
        $old->backup->update(['keep_backups' => 1]);
    }
    $new = BackupFile::factory()->create(['backup_id' => $old->backup_id, 'status' => BackupFileStatus::CREATING]);
    $ssh = SSH::fake('1024');
    BackupFile::updated(fn (BackupFile $file) => $file->is($new) && $ssh->execWillFail('rm -rf '.escapeshellarg($new->tempPath())));

    (new RunJob($new, $old->backup->fresh()))->handle();

    expect($new->refresh())->status->toBe(BackupFileStatus::CREATED)->size->toBe(1024);
    $this->assertModelMissing($old);
    SSH::assertNotExecutedContains('rm -rf '.escapeshellarg($new->path()));
    $this->assertDatabaseHas('server_logs', ['type' => 'cleanup-failed-backup']);
})->with([BackupType::DATABASE, BackupType::FILE]);

test('a run that waited while its backup was being deleted is running again when it uploads', function () {
    vitoPestFeatureBackupTestKeep(5);
    [$file] = vitoPestFeatureBackupTestFiles(BackupFileStatus::FAILED);
    $file->forceFill(['message' => 'An old error'])->save();
    Event::fake([SocketEvent::class]);
    SSH::fake('1024');

    (new RunJob($file, $this->backup))->handle();

    $updates = Event::dispatched(SocketEvent::class, fn (SocketEvent $event): bool => $event->data->type === 'backup-file.updated')
        ->map(fn (array $arguments): array => $arguments[0]->data->toArray()['data'])
        ->map(fn (array $data): array => [$data['status'], $data['message']])
        ->values()
        ->all();
    expect($updates)->toBe([['creating', null], ['created', null]]);
});

test('a plugin database that stores a backup by itself still ends in a usable backup', function () {
    SSH::fake();
    $file = vitoPestFeatureBackupTestDatabaseBackupFile();
    $file->update(['status' => BackupFileStatus::CREATING]);
    $handler = Mockery::mock(DatabaseHandler::class);
    $handler->shouldReceive('runBackup')->once();
    $service = Mockery::mock($file->backup->database->service)->makePartial();
    $service->shouldReceive('handler')->andReturn($handler);
    $file->backup->database->setRelation('service', $service);
    $backup = $file->backup;

    (new RunJob($file, $backup))->handle();

    expect($file->refresh()->status)->toBe(BackupFileStatus::CREATED);
});

test('a failed run is reported before its storage is cleaned up, also when reporting fails', function () {
    $order = null;
    vitoPestFeatureBackupTestKeep(1);
    $this->backupFile->update(['status' => BackupFileStatus::CREATING]);
    Notifier::shouldReceive('send')->once()->andReturnUsing(function () use (&$order): void {
        $order = SSH::getExecutedCommands();

        throw new Exception('Webhook unreachable');
    });
    SSH::fake();

    expect(fn () => (new RunJob($this->backupFile, $this->backup))->failed(new Exception('Unreachable')))
        ->toThrow('Webhook unreachable')
        ->and($order)->toBe([]);
    SSH::assertExecutedContains('rm -rf '.escapeshellarg($this->backupFile->path()));
});

test('a worker that dies after storing a backup does not keep older backups', function () {
    Bus::fake([DeleteFileJob::class]);
    Event::fake([SocketEvent::class]);
    SSH::fake();
    vitoPestFeatureBackupTestKeep(1);
    [$new] = vitoPestFeatureBackupTestFiles(BackupFileStatus::CREATED);

    (new RunJob($new, $this->backup))->failed(new Exception('The worker died'));

    Event::assertDispatched(SocketEvent::class, fn (SocketEvent $event): bool => $event->data->type === 'backup-file.updated');
    expect($new->refresh()->status)->toBe(BackupFileStatus::CREATED)
        ->and($this->backupFile->refresh()->status)->toBe(BackupFileStatus::DELETING);
});

test('a restore that cannot be queued gives the file back', function () {
    Http::fake();
    $this->backupFile->forceFill(['status' => BackupFileStatus::RESTORE_FAILED, 'message' => 'No space', 'restored_to' => '/old'])->save();
    Event::fake([SocketEvent::class]);
    $this->mock(Dispatcher::class)->shouldReceive('dispatch')->andThrow(new RuntimeException('The queue is down'));

    expect(fn () => app(RestoreBackup::class)->restore($this->backupFile, [
        'path' => '/home/vito/restored',
        'owner' => 'vito:vito',
        'permissions' => '755',
    ]))->toThrow(RuntimeException::class, 'The queue is down')
        ->and(BackupFile::query()->find($this->backupFile->id)->only(['status', 'message', 'restored_to']))
        ->toBe(['status' => BackupFileStatus::RESTORE_FAILED, 'message' => 'No space', 'restored_to' => '/old'])
        ->and(Event::dispatched(SocketEvent::class)->last()[0]->data->data['status'])->toBe('restore_failed');
});

test('a restore that cannot be queued gives back what the database held, not what was loaded', function () {
    Http::fake();
    $stale = $this->backupFile->fresh();
    $this->backupFile->forceFill(['status' => BackupFileStatus::RESTORED, 'message' => 'A note', 'restored_to' => '/newer'])->save();
    $this->mock(Dispatcher::class)->shouldReceive('dispatch')->andThrow(new RuntimeException('The queue is down'));

    expect(fn () => app(RestoreBackup::class)->restore($stale, [
        'path' => '/home/vito/restored',
        'owner' => 'vito:vito',
        'permissions' => '755',
    ]))->toThrow(RuntimeException::class)
        ->and($this->backupFile->fresh()->only(['status', 'message', 'restored_to']))
        ->toBe(['status' => BackupFileStatus::RESTORED, 'message' => 'A note', 'restored_to' => '/newer']);
});

test('a restore is refused once the deletion of its backup started', function () {
    Http::fake();
    Bus::fake();
    $this->backupFile->load('backup');
    app(ManageBackup::class)->delete($this->backup->fresh());

    expect(fn () => app(RestoreBackup::class)->restore($this->backupFile, [
        'path' => '/home/vito/restored',
        'owner' => 'vito:vito',
        'permissions' => '755',
    ]))->toThrow(ValidationException::class, 'This backup file is not available for restore.')
        ->and($this->backupFile->refresh()->status)->toBe(BackupFileStatus::CREATED);
    Bus::assertNotDispatched(RestoreFileJob::class);
});

test('deleting a backup keeps a file whose restore started meanwhile', function () {
    Http::fake();
    vitoPestFeatureBackupTestKeep(5);
    [$second, $third] = vitoPestFeatureBackupTestFiles(BackupFileStatus::CREATED, BackupFileStatus::CREATED);
    $this->backup->update(['status' => BackupStatus::DELETING]);
    SSH::fake();
    BackupFile::deleted(fn () => BackupFile::query()->whereKey($second->id)->update(['status' => BackupFileStatus::RESTORING]));

    (new DeleteJob($this->backup))->handle();

    expect($this->backup->files()->pluck('id')->all())->toBe([$second->id])
        ->and($second->refresh()->status)->toBe(BackupFileStatus::RESTORING)
        ->and($this->backup->refresh()->status)->toBeNull();
    SSH::assertExecutedContains('rm -rf '.escapeshellarg($third->path()));
    SSH::assertNotExecutedContains('rm -rf '.escapeshellarg($second->path()));
    $this->assertDatabaseHas('server_logs', ['type' => 'delete-backup-incomplete']);
});

test('deleting a backup also takes unfinished runs and deletions that were cut off', function () {
    Http::fake();
    vitoPestFeatureBackupTestKeep(5);
    SSH::fake();
    vitoPestFeatureBackupTestFiles(BackupFileStatus::CREATING, BackupFileStatus::DELETING, BackupFileStatus::DELETE_FAILED);

    app(ManageBackup::class)->delete($this->backup);

    $this->assertModelMissing($this->backup);
    $this->assertDatabaseMissing('backup_files', ['backup_id' => $this->backup->id]);
});

test('deleting a backup keeps what storage cannot delete, and an unfinished run is never restorable', function (BackupFileStatus $current, BackupFileStatus $expected) {
    Http::fake();
    vitoPestFeatureBackupTestKeep(5);
    [$file] = vitoPestFeatureBackupTestFiles(BackupFileStatus::CREATING);
    SSH::fake()->execWillFail($file->path());
    BackupFile::deleted(fn () => BackupFile::query()->whereKey($file->id)->update(['status' => $current]));

    (new DeleteJob($this->backup))->handle();

    expect($file->refresh()->status)->toBe($expected)
        ->and($this->backup->refresh()->status)->toBeNull();
})->with([
    'stored since it was loaded' => [BackupFileStatus::CREATED, BackupFileStatus::DELETE_FAILED],
    'failed since it was loaded' => [BackupFileStatus::FAILED, BackupFileStatus::FAILED],
    'never started' => [BackupFileStatus::CREATING, BackupFileStatus::FAILED],
]);

test('a failed deletion of a backup leaves a file alone that is being deleted by hand', function () {
    vitoPestFeatureBackupTestKeep(5);
    $this->backupFile->update(['status' => BackupFileStatus::DELETING]);
    $this->travel(11)->minutes();
    [$byHand] = vitoPestFeatureBackupTestFiles(BackupFileStatus::DELETING);
    $this->travel(1)->minutes();
    $this->backup->update(['status' => BackupStatus::DELETING]);
    [$ofTheJob] = vitoPestFeatureBackupTestFiles(BackupFileStatus::DELETING);

    (new DeleteJob($this->backup->fresh()))->failed(new Exception('Timed out'));

    expect($this->backupFile->refresh()->status)->toBe(BackupFileStatus::DELETE_FAILED)
        ->and($byHand->refresh()->status)->toBe(BackupFileStatus::DELETING)
        ->and($ofTheJob->refresh()->status)->toBe(BackupFileStatus::DELETE_FAILED);
});

test('a lost deletion stops blocking the backup without the reconcile command', function () {
    Bus::fake();
    Http::fake();
    app(ManageBackup::class)->delete($this->backup);
    $this->travel(121)->minutes();

    app(RunBackup::class)->run($this->backup);
    app(RestoreBackup::class)->restore($this->backupFile, ['path' => '/home/vito/restored', 'owner' => 'vito:vito', 'permissions' => '755']);
    Bus::assertDispatched(RestoreFileJob::class);

    $this->backupFile->update(['status' => BackupFileStatus::RESTORED]);
    app(ManageBackup::class)->delete($this->backup);
    Bus::assertDispatchedTimes(DeleteJob::class, 2);
});

test('an ftp folder that cannot be opened never makes a file count as missing', function () {
    $this->storageProvider->update(['provider' => 'ftp', 'credentials' => ['host' => 'h', 'port' => 21, 'username' => 'u', 'password' => 'p', 'path' => '/b', 'ssl' => false, 'passive' => true]]);
    $this->backupFile->update(['status' => BackupFileStatus::FAILED]);
    SSH::fake()->execWillFail(' -Q ');

    app(ManageBackupFile::class)->delete($this->backupFile);

    expect($this->backupFile->refresh()->status)->toBe(BackupFileStatus::FAILED);
    SSH::assertExecutedContains('look_for '.escapeshellarg(basename($this->backupFile->path())));
});

test('two restores of one file that were queued before an upgrade both run', function () {
    SSH::fake();
    vitoPestFeatureBackupTestKeep(5);
    $this->backupFile->update(['status' => BackupFileStatus::RESTORING]);
    $jobs = array_map(function (string $path): RestoreFileJob {
        $job = new RestoreFileJob($this->backupFile, $path, 'vito:vito', '755');
        (fn () => $this->claimedAt = null)->call($job);

        return $job;
    }, ['/home/vito/one', '/home/vito/two']);

    array_walk($jobs, fn (RestoreFileJob $job) => $job->handle());

    SSH::assertExecutedContains('/home/vito/one');
    SSH::assertExecutedContains('/home/vito/two');
});

test('a restore never shares its temporary file with the run that stored the backup', function () {
    SSH::fake();
    vitoPestFeatureBackupTestKeep(5);

    app(RestoreBackup::class)->restore($this->backupFile, ['path' => '/home/vito/restored', 'owner' => 'vito:vito', 'permissions' => '755']);

    expect($this->backupFile->refresh()->status)->toBe(BackupFileStatus::RESTORED);
    SSH::assertExecutedContains(escapeshellarg($this->backupFile->restoreTempPath($this->server)));
    SSH::assertNotExecutedContains($this->backupFile->tempPath());
});

test('a restore that breaks right after its claim does not keep the file', function () {
    Bus::fake();
    vitoPestFeatureBackupTestKeep(5);
    $reads = 0;
    BackupFile::retrieved(function (BackupFile $file) use (&$reads): void {
        if (BackupFile::query()->toBase()->where('id', $file->id)->value('status') === 'restoring' && $reads++ === 0) {
            throw new RuntimeException('The database went away');
        }
    });

    expect(fn () => app(RestoreBackup::class)->restore($this->backupFile, ['path' => '/home/vito/restored', 'owner' => 'vito:vito', 'permissions' => '755']))
        ->toThrow(RuntimeException::class);

    expect(BackupFile::query()->toBase()->where('id', $this->backupFile->id)->value('status'))->toBe('created');
});

test('an old restore job neither fails nor runs a newer restore', function () {
    SSH::fake();
    vitoPestFeatureBackupTestKeep(5);
    Notification::fake();
    $this->backupFile->update(['status' => BackupFileStatus::RESTORING]);
    $old = new RestoreFileJob($this->backupFile->fresh(), '/home/vito/restored', 'vito:vito', '755');
    $this->travel(3)->hours();
    $this->artisan('backups:reconcile');
    $this->backupFile->refresh()->update(['status' => BackupFileStatus::RESTORING]);
    Notification::fake();

    $old->failed(new Exception('Too late'));
    $old->handle();

    expect($this->backupFile->refresh()->status)->toBe(BackupFileStatus::RESTORING)
        ->and(SSH::getExecutedCommands())->toBe([]);
    Notification::assertNothingSent();

    (new RestoreFileJob($this->backupFile, '/home/vito/restored', 'vito:vito', '755'))->handle();

    expect($this->backupFile->refresh()->status)->toBe(BackupFileStatus::RESTORED);
});

test('a backup whose deletion cannot be queued is available again', function () {
    Http::fake();
    Event::fake([SocketEvent::class]);
    $this->mock(Dispatcher::class)->shouldReceive('dispatch')->andThrow(new RuntimeException('The queue is down'));

    expect(fn () => app(ManageBackup::class)->delete($this->backup))->toThrow(RuntimeException::class, 'The queue is down')
        ->and($this->backup->fresh()->status)->toBeNull()
        ->and(Event::dispatched(SocketEvent::class)->last()[0]->data->data['status'])->toBeNull();
});

test('a second request to delete a backup is refused', function () {
    Bus::fake();
    Http::fake();
    $stale = $this->backup->fresh();
    app(ManageBackup::class)->delete($this->backup);

    expect(fn () => app(ManageBackup::class)->delete($stale))->toThrow(ValidationException::class)
        ->and($this->backup->refresh()->status)->toBe(BackupStatus::DELETING);
    Bus::assertDispatchedTimes(DeleteJob::class, 1);
});

test('a backup being deleted starts no new run', function () {
    Http::fake();
    Bus::fake();
    SSH::fake();
    $this->actingAs($this->user);
    [$queued] = vitoPestFeatureBackupTestFiles(BackupFileStatus::CREATING);
    $this->backup->update(['status' => BackupStatus::DELETING]);

    $this->post(route('backups.run', [$this->server, $this->backup]))->assertSessionHasErrors('backup');
    (new RunJob($queued, $this->backup))->handle();

    expect($this->backup->files()->count())->toBe(2)
        ->and($queued->refresh()->status)->toBe(BackupFileStatus::CREATING)
        ->and(SSH::getExecutedCommands())->toBe([]);
});

test('a late deletion job leaves a file alone that is no longer being deleted', function () {
    Http::fake();
    SSH::fake();
    $this->backupFile->update(['status' => BackupFileStatus::RESTORING]);
    $job = new DeleteFileJob($this->backupFile);

    $job->handle();
    $job->failed(new Exception('Too late'));

    expect($this->backupFile->refresh()->status)->toBe(BackupFileStatus::RESTORING)
        ->and(SSH::getExecutedCommands())->toBe([]);
});

test('a late restore job leaves a file alone that is no longer being restored', function (BackupFileStatus $status) {
    Http::fake();
    SSH::fake();
    Notification::fake();
    $this->backupFile->update(['status' => $status]);
    $job = new RestoreFileJob($this->backupFile, '/home/vito/restored', 'vito:vito', '755');

    $job->handle();
    $job->failed(new Exception('Too late'));

    expect($this->backupFile->refresh()->status)->toBe($status)
        ->and(SSH::getExecutedCommands())->toBe([]);
    Notification::assertNothingSent();
})->with([BackupFileStatus::DELETING, BackupFileStatus::RESTORED]);

test('reconciling skips a file that changed since it was loaded', function () {
    Http::fake();
    Notification::fake();
    $this->backupFile->update(['status' => BackupFileStatus::DELETING]);
    [$second] = vitoPestFeatureBackupTestFiles(BackupFileStatus::DELETING);
    $this->travel(3)->hours();
    Event::listen(SocketEvent::class, fn () => BackupFile::query()
        ->whereKey($second->id)
        ->update(['status' => BackupFileStatus::RESTORING]));

    $this->artisan('backups:reconcile');

    expect($this->backupFile->refresh()->status)->toBe(BackupFileStatus::DELETE_FAILED)
        ->and($second->refresh()->status)->toBe(BackupFileStatus::RESTORING);
});

test('a backup whose restore failed does not take the place of a usable one', function () {
    Http::fake();
    SSH::fake();
    vitoPestFeatureBackupTestKeep(2);
    [$restoreFailed] = vitoPestFeatureBackupTestFiles(BackupFileStatus::RESTORE_FAILED);

    $third = app(RunBackup::class)->run($this->backup);

    expect($this->backup->files()->pluck('id')->all())->toBe([$this->backupFile->id, $restoreFailed->id, $third->id]);

    $fourth = app(RunBackup::class)->run($this->backup);

    expect($this->backup->files()->pluck('id')->all())->toBe([$third->id, $fourth->id]);
});

test('a number to keep of zero from an older version keeps the new backup', function () {
    Http::fake();
    SSH::fake();
    vitoPestFeatureBackupTestKeep(0);

    $new = app(RunBackup::class)->run($this->backup);

    expect($this->backup->files()->pluck('id')->all())->toBe([$new->id]);
});

test('update backup rejects an invalid schedule', function (array $input, string $field) {
    $this->actingAs($this->user);

    $this->patch(route('backups.update', [$this->server, $this->backup]), [
        'interval' => '0 0 * * *',
        'keep' => 3,
        ...$input,
    ])->assertSessionHasErrors($field);

    expect($this->backup->refresh())->interval->toBe('0 * * * *')->keep_backups->toBe(10);
})->with([
    'none to keep' => [['keep' => 0], 'keep'],
    'negative' => [['keep' => -1], 'keep'],
    'not a number' => [['keep' => 'all'], 'keep'],
    'a fraction' => [['keep' => 1.5], 'keep'],
    'empty' => [['keep' => ''], 'keep'],
    'unknown interval' => [['interval' => 'often'], 'interval'],
    'empty interval' => [['interval' => ''], 'interval'],
    'no custom interval' => [['interval' => 'custom'], 'custom_interval'],
    'custom interval that is not text' => [['interval' => 'custom', 'custom_interval' => ['x']], 'custom_interval'],
    'invalid custom interval' => [['interval' => 'custom', 'custom_interval' => 'often'], 'custom_interval'],
]);

test('update backup accepts a custom interval', function () {
    $this->actingAs($this->user);

    $this->patch(route('backups.update', [$this->server, $this->backup]), [
        'interval' => 'custom',
        'custom_interval' => '*/5 * * * *',
        'keep' => '1',
    ])->assertSessionDoesntHaveErrors();

    expect($this->backup->refresh())->interval->toBe('*/5 * * * *')->keep_backups->toBe(1);
});

test('a dropbox deletion succeeds only when dropbox confirms it', function (string $reply, bool $deleted) {
    Http::fake(['*oauth2/token' => Http::response(['access_token' => 'fresh-access'])]);
    $this->backup->update(['storage_id' => StorageProvider::factory()->dropbox()->create(['user_id' => $this->user->id])->id]);
    SSH::fake($reply);

    app(ManageBackupFile::class)->delete($this->backupFile->fresh());

    SSH::assertExecutedContains("echo 'dropbox-reply:'");
    expect($this->backupFile->fresh()?->status)->toBe($deleted ? null : BackupFileStatus::DELETE_FAILED);
})->with([
    'deleted, with text after the reply' => ["dropbox-reply:\n{\"metadata\": {}}\ndropbox-reply-end\nbye {user}", true],
    'deleted' => ["notice {\"env\": \"production\"}\ndropbox-reply:\n{\"metadata\": {\"path_lower\": \"/dropbox-reply:/x\"}}", true],
    'already gone' => ['{"error_summary": "path_lookup/not_found/..", "error": {".tag": "path_lookup"}}', true],
    'refused' => ['{"error_summary": "path_write/no_write_permission/.", "error": {".tag": "path_write"}}', false],
    'empty reply' => ['', false],
    'html page' => ['<html><body>502 Bad Gateway</body></html>', false],
]);

test('a stored backup is neither failed nor uploaded again when its job ends badly', function (BackupFileStatus $status) {
    SSH::fake();
    $this->backupFile->update(['status' => $status]);
    $job = new RunJob($this->backupFile, $this->backup);
    $deleteTempFile = 'rm -rf '.escapeshellarg($this->backupFile->tempPath());

    $job->failed(new Exception('The worker died'));
    $job->handle();

    expect($this->backupFile->refresh()->status)->toBe($status)
        ->and(array_map(trim(...), SSH::getExecutedCommands()))->toBe([$deleteTempFile, $deleteTempFile]);
})->with([BackupFileStatus::CREATED, BackupFileStatus::DELETING]);

test('an unusable backup file cannot be restored', function (BackupFileStatus $status) {
    Bus::fake();
    $this->backupFile->update(['status' => $status]);

    expect(fn () => app(RestoreBackup::class)->restore($this->backupFile, [
        'path' => '/home/vito/restored',
        'owner' => 'vito:vito',
        'permissions' => '755',
    ]))->toThrow(ValidationException::class, 'This backup file is not available for restore.');

    expect($this->backupFile->refresh()->status)->toBe($status);
    Bus::assertNotDispatched(RestoreFileJob::class);
})->with([
    BackupFileStatus::CREATING,
    BackupFileStatus::FAILED,
    BackupFileStatus::DELETING,
    BackupFileStatus::RESTORING,
]);

test('neither a file being restored nor its backup can be deleted', function () {
    Bus::fake();
    SSH::fake();
    $this->actingAs($this->user);
    $this->backupFile->update(['status' => BackupFileStatus::RESTORING]);

    $this->delete(route('backup-files.destroy', [$this->server, $this->backup, $this->backupFile]))
        ->assertSessionHasErrors('backup');
    $this->delete(route('backups.destroy', [$this->server, $this->backup]))
        ->assertSessionHasErrors('backup');

    expect($this->backupFile->refresh()->status)->toBe(BackupFileStatus::RESTORING)
        ->and($this->backup->refresh()->status)->toBeNull();
    Bus::assertNotDispatched(DeleteJob::class);
});

test('a file that came into use since the page loaded is not deleted by hand', function (BackupFileStatus $status) {
    vitoPestFeatureBackupTestKeep(5);
    $stale = $this->backupFile->fresh();
    $this->backupFile->update(['status' => $status]);
    SSH::fake();

    expect(fn () => app(ManageBackupFile::class)->deleteNow($stale))->toThrow(ValidationException::class)
        ->and($this->backupFile->refresh()->status)->toBe($status)
        ->and(SSH::getExecutedCommands())->toBe([]);
})->with([BackupFileStatus::CREATING, BackupFileStatus::DELETING, BackupFileStatus::RESTORING]);

test('a restore whose job is gone no longer blocks deletion', function (string $route) {
    vitoPestFeatureBackupTestKeep(5);
    SSH::fake();
    $this->actingAs($this->user);
    $this->backupFile->update(['status' => BackupFileStatus::RESTORING]);
    $this->travel(3600 + (int) config('core.backup_run_timeout') + 60)->seconds();

    $this->delete(route($route, ['server' => $this->server, 'backup' => $this->backup, 'backupFile' => $this->backupFile]))
        ->assertSessionDoesntHaveErrors();

    $this->assertModelMissing($this->backupFile);
})->with(['backup-files.destroy', 'backups.destroy']);

test('lowering the time limit does not end the protection of a restore early', function () {
    config()->set('core.backup_run_timeout', 300);
    $this->backupFile->update(['status' => BackupFileStatus::RESTORING]);

    $this->travel(115)->minutes();
    $this->artisan('backups:reconcile');

    expect(fn () => app(ManageBackupFile::class)->deleteNow($this->backupFile))->toThrow(ValidationException::class);
    expect($this->backupFile->refresh()->status)->toBe(BackupFileStatus::RESTORING);

    $this->travel(10)->minutes();
    $this->artisan('backups:reconcile');

    expect($this->backupFile->refresh()->status)->toBe(BackupFileStatus::RESTORE_FAILED);
});

test('a file being restored does not block deleting its database, a site or the server', function () {
    SSH::fake();
    $this->actingAs($this->user);
    $file = vitoPestFeatureBackupTestDatabaseBackupFile(['status' => BackupFileStatus::RESTORING]);

    $this->delete(route('databases.destroy', [$this->server, $file->backup->database]))->assertSessionDoesntHaveErrors();
    $this->assertSoftDeleted($file->backup->database);

    $this->delete(route('site-settings.destroy', [$this->server, $this->site]), ['domain' => $this->site->domain])
        ->assertSessionDoesntHaveErrors();
    $this->assertDatabaseMissing('sites', ['id' => $this->site->id]);

    $this->delete(route('storage-providers.destroy', $file->backup->storage))->assertSessionHasErrors('provider');

    $this->delete(route('servers.destroy', $this->server), ['name' => $this->server->name])
        ->assertSessionDoesntHaveErrors();
    $this->assertModelMissing($file);

    $this->delete(route('storage-providers.destroy', $file->backup->storage))->assertSessionDoesntHaveErrors();
    $this->assertDatabaseMissing('storage_providers', ['id' => $file->backup->storage_id]);
});

test('a dropbox upload counts as stored only when dropbox returns the file', function (string $reply, BackupFileStatus $status) {
    Bus::fake([DeleteFileJob::class]);
    Http::fake(['*oauth2/token' => Http::response(['access_token' => 'fresh-access'])]);
    vitoPestFeatureBackupTestKeep(1);
    $this->backup->update(['storage_id' => StorageProvider::factory()->dropbox()->create(['user_id' => $this->user->id])->id]);
    SSH::fake($reply);

    $file = app(RunBackup::class)->run($this->backup->refresh());

    SSH::assertExecutedContains("echo 'dropbox-reply:'");
    expect($file->refresh()->status)->toBe($status);
    Bus::assertDispatchedTimes(DeleteFileJob::class, $status === BackupFileStatus::CREATED ? 1 : 0);
})->with([
    'stored' => ["notice {\"env\": \"production\"}\ndropbox-reply:\n{\"path_lower\": \"/dropbox-reply:/x\", \"id\": \"id:a4ayc\", \"size\": 1024}", BackupFileStatus::CREATED],
    'empty reply' => ['', BackupFileStatus::FAILED],
    'html page' => ['<html><body>502 Bad Gateway</body></html>', BackupFileStatus::FAILED],
    'plain text' => ['Error in call to API function "files/upload"', BackupFileStatus::FAILED],
    'json error' => ['{"error_summary": "path/insufficient_space/", "error": {".tag": "path"}}', BackupFileStatus::FAILED],
    'empty file' => ['{"id": "id:a4ayc", "size": 0}', BackupFileStatus::FAILED],
]);

test('deleting a failed entry by hand keeps it when storage refuses', function (string $route, bool $error) {
    vitoPestFeatureBackupTestKeep(5);
    $this->actingAs($this->user);
    $this->backupFile->update(['status' => BackupFileStatus::FAILED]);
    SSH::fake()->execWillFail();

    $response = $this->delete(route($route, ['server' => $this->server, 'backup' => $this->backup, 'backupFile' => $this->backupFile]));

    $error ? $response->assertSessionHasErrors('backup') : $response->assertSessionDoesntHaveErrors();
    expect($this->backupFile->refresh()->status)->toBe(BackupFileStatus::FAILED);
    $this->assertModelExists($this->backup);
})->with([
    'the file' => ['backup-files.destroy', true],
    'the backup' => ['backups.destroy', false],
]);

test('delete backup file is claimed once when called with a stale model', function () {
    Bus::fake();

    $staleFile = $this->backupFile->fresh();

    app(ManageBackupFile::class)->delete($this->backupFile);
    app(ManageBackupFile::class)->delete($staleFile);

    expect($staleFile->status)->toBe(BackupFileStatus::CREATED);
    Bus::assertDispatchedTimes(DeleteFileJob::class, 1);
});

test('create backup with prefix adds it to the backup file name', function () {
    Bus::fake();

    $this->actingAs($this->user);

    $database = Database::factory()->create([
        'server_id' => $this->server,
        'name' => 'wordpress',
    ]);

    $storage = StorageProvider::factory()->dropbox()->create([
        'user_id' => $this->user->id,
    ]);

    $this->post(route('backups.store', ['server' => $this->server]), [
        'type' => 'database',
        'database' => $database->id,
        'storage' => $storage->id,
        'interval' => '0 * * * *',
        'keep' => '10',
        'prefix' => 'Site_A',
    ])
        ->assertSessionDoesntHaveErrors();

    /** @var Backup $backup */
    $backup = Backup::query()->where('database_id', $database->id)->firstOrFail();
    expect($backup->prefix)->toBe('site_a');

    /** @var BackupFile $file */
    $file = $backup->files()->firstOrFail();
    expect($file->name)->toMatch('/^site_a-wordpress-'.$backup->id.'-\d{14}-[a-z0-9]{6}$/')
        ->and($file->path())->toBe('/wordpress/'.$file->name.'.sql.gz');
});

test('create backup without prefix keeps the default file name', function () {
    Bus::fake();

    $this->actingAs($this->user);

    $database = Database::factory()->create([
        'server_id' => $this->server,
        'name' => 'wordpress',
    ]);

    $storage = StorageProvider::factory()->dropbox()->create([
        'user_id' => $this->user->id,
    ]);

    $this->post(route('backups.store', ['server' => $this->server]), [
        'type' => 'database',
        'database' => $database->id,
        'storage' => $storage->id,
        'interval' => '0 * * * *',
        'keep' => '10',
        'prefix' => '  ',
    ])
        ->assertSessionDoesntHaveErrors();

    /** @var Backup $backup */
    $backup = Backup::query()->where('database_id', $database->id)->firstOrFail();
    expect($backup->prefix)->toBeNull()
        ->and($backup->files()->firstOrFail()->name)->toMatch('/^wordpress-'.$backup->id.'-\d{14}-[a-z0-9]{6}$/');
});

test('backup prefix must be a safe file name segment', function (string $prefix) {
    Bus::fake();

    $this->actingAs($this->user);

    $database = Database::factory()->create([
        'server_id' => $this->server,
    ]);

    $storage = StorageProvider::factory()->dropbox()->create([
        'user_id' => $this->user->id,
    ]);

    $this->post(route('backups.store', ['server' => $this->server]), [
        'type' => 'database',
        'database' => $database->id,
        'storage' => $storage->id,
        'interval' => '0 * * * *',
        'keep' => '10',
        'prefix' => $prefix,
    ])
        ->assertSessionHasErrors('prefix');

    $this->assertDatabaseMissing('backups', ['database_id' => $database->id]);
})->with([
    'path traversal' => '../etc',
    'slash' => 'site/a',
    'space' => 'site a',
    'dot' => 'site.a',
    'non-ascii' => 'Straße',
    'non-latin' => '日本',
    'too long' => str_repeat('a', 51),
]);

test('update backup prefix only affects new backup files', function () {
    Bus::fake();

    $this->actingAs($this->user);

    $database = Database::factory()->create([
        'server_id' => $this->server,
        'name' => 'wordpress',
    ]);

    $storage = StorageProvider::factory()->dropbox()->create([
        'user_id' => $this->user->id,
    ]);

    $backup = Backup::factory()->create([
        'server_id' => $this->server->id,
        'database_id' => $database->id,
        'storage_id' => $storage->id,
    ]);

    $existing = BackupFile::factory()->create([
        'backup_id' => $backup->id,
        'name' => 'wordpress-20260101000000',
    ]);

    $this->patch(route('backups.update', ['server' => $this->server, 'backup' => $backup]), [
        'interval' => '0 * * * *',
        'keep' => 10,
        'prefix' => 'site-b',
    ])
        ->assertSessionDoesntHaveErrors();

    expect($backup->refresh()->prefix)->toBe('site-b')
        ->and($existing->refresh()->path())->toBe('/wordpress/wordpress-20260101000000.sql.gz');

    $new = app(RunBackup::class)->run($backup);
    expect($new->name)->toStartWith('site-b-wordpress-');

    $this->patch(route('backups.update', ['server' => $this->server, 'backup' => $backup]), [
        'interval' => '0 * * * *',
        'keep' => 10,
        'prefix' => '',
    ])
        ->assertSessionDoesntHaveErrors();

    expect($backup->refresh()->prefix)->toBeNull();
});

test('update backup rejects an invalid prefix', function () {
    $this->actingAs($this->user);

    $this->patch(route('backups.update', ['server' => $this->server, 'backup' => $this->backup]), [
        'interval' => '0 * * * *',
        'keep' => 10,
        'prefix' => '../x',
    ])
        ->assertSessionHasErrors('prefix');

    expect($this->backup->refresh()->prefix)->toBeNull();
});

test('backup prefix keeps zero and numeric values', function (mixed $prefix) {
    Bus::fake();

    $this->actingAs($this->user);

    $database = Database::factory()->create([
        'server_id' => $this->server,
        'name' => 'wordpress',
    ]);

    $storage = StorageProvider::factory()->dropbox()->create([
        'user_id' => $this->user->id,
    ]);

    $this->postJson(route('backups.store', ['server' => $this->server]), [
        'type' => 'database',
        'database' => $database->id,
        'storage' => $storage->id,
        'interval' => '0 * * * *',
        'keep' => 10,
        'prefix' => $prefix,
    ])
        ->assertRedirect();

    /** @var Backup $backup */
    $backup = Backup::query()->where('database_id', $database->id)->firstOrFail();
    expect($backup->prefix)->toBe((string) $prefix)
        ->and($backup->files()->firstOrFail()->name)->toMatch('/^'.$prefix.'-wordpress-'.$backup->id.'-\d{14}-[a-z0-9]{6}$/');
})->with([
    'zero string' => '0',
    'zero integer' => 0,
    'integer' => 2026,
]);

test('backup file name stays within the filesystem name limit', function (?string $prefix, BackupType $type) {
    Bus::fake();

    $storage = StorageProvider::factory()->dropbox()->create([
        'user_id' => $this->user->id,
    ]);

    $database = Database::factory()->create([
        'server_id' => $this->server,
        'name' => str_repeat('d', 64),
    ]);

    $backup = Backup::factory()->create([
        'type' => $type,
        'server_id' => $this->server->id,
        'storage_id' => $storage->id,
        'database_id' => $type === BackupType::DATABASE ? $database->id : null,
        'path' => '/home/vito/'.str_repeat('a', 250),
        'prefix' => $prefix,
    ]);

    $file = app(RunBackup::class)->run($backup);

    expect(strlen(basename($file->tempPath())))->toBeLessThanOrEqual(255)
        ->and($file->name)->toMatch('/-'.$backup->id.'-\d{14}-[a-z0-9]{6}$/')
        ->and($file->name)->not->toContain('--');

    if ($prefix !== null) {
        expect($file->name)->toStartWith($prefix.'-');
    }
})->with([
    'file backup with prefix' => [str_repeat('p', 50), BackupType::FILE],
    'file backup without prefix' => [null, BackupType::FILE],
    'database backup with prefix' => [str_repeat('p', 50), BackupType::DATABASE],
]);

test('update backup keeps a whole decimal prefix', function () {
    app(ManageBackup::class)->update($this->backup, [
        'interval' => '0 * * * *',
        'keep' => 10,
        'prefix' => 42.0,
    ]);

    expect($this->backup->refresh()->prefix)->toBe('42');
});

test('backups stay apart when long source names are shortened', function () {
    Bus::fake();
    $this->travelTo('2026-06-19 10:00:00');

    $names = collect([str_repeat('p', 48), str_repeat('p', 48).'-a'])->map(
        fn (string $prefix): string => app(RunBackup::class)->run(Backup::factory()->create([
            'type' => BackupType::FILE,
            'server_id' => $this->server->id,
            'storage_id' => $this->backup->storage_id,
            'path' => '/home/vito/'.str_repeat('a-', 92).'a',
            'prefix' => $prefix,
        ]))->name
    )->map(fn (string $name): string => substr($name, 0, -7));

    expect($names[0])->not->toBe($names[1]);
});

test('backups stay apart after S3 cleans their paths', function () {
    Bus::fake();
    $this->travelTo('2026-06-19 10:00:00');

    $storage = StorageProvider::factory()->create([
        'user_id' => $this->user->id,
        'provider' => S3::id(),
        'credentials' => ['path' => 'backups'],
    ]);

    $keys = collect(['/srv/a/my site', '/srv/b/my_site'])->map(function (string $path) use ($storage): string {
        $file = app(RunBackup::class)->run(Backup::factory()->create([
            'type' => BackupType::FILE,
            'server_id' => $this->server->id,
            'storage_id' => $storage->id,
            'path' => $path,
        ]));
        $key = (new S3Storage($this->server, $storage))->prepareS3Path($file->path());

        expect($key)->toBe("backups/my_site/{$file->name}.tar.gz");

        return $key;
    });

    expect($keys[0])->not->toBe($keys[1]);
});

test('old and new file names restore, download and delete at their stored path', function (string $name) {
    SSH::fake('archive');

    $storage = StorageProvider::factory()->create([
        'user_id' => $this->user->id,
        'provider' => Local::id(),
        'credentials' => ['path' => '/home/vito/backups'],
    ]);
    $backup = Backup::factory()->create([
        'type' => BackupType::FILE,
        'server_id' => $this->server->id,
        'storage_id' => $storage->id,
        'path' => '/home/vito/wordpress',
        'prefix' => 'changed-later',
    ]);
    $file = BackupFile::factory()->create([
        'backup_id' => $backup->id,
        'name' => $name,
        'status' => BackupFileStatus::CREATED,
    ]);
    $path = "/home/vito/backups/wordpress/{$name}.tar.gz";
    $parameters = ['server' => $this->server, 'backup' => $backup, 'backupFile' => $file];

    $this->actingAs($this->user)->get(route('backup-files.download', $parameters))
        ->assertDownload("{$name}.tar.gz")
        ->assertStreamedContent('archive');
    SSH::assertExecutedContains("sftp:stream {$path}");

    SSH::fake();
    $this->post(route('backup-files.restore', $parameters), [
        'path' => '/home/vito/restored',
        'owner' => 'vito:vito',
        'permissions' => '755',
    ])->assertSessionDoesntHaveErrors();
    expect($file->refresh()->status)->toBe(BackupFileStatus::RESTORED);
    SSH::assertExecutedContains($path);

    SSH::fake();
    $this->delete(route('backup-files.destroy', $parameters))->assertSessionDoesntHaveErrors();
    $this->assertDatabaseMissing('backup_files', ['id' => $file->id]);
    SSH::assertExecutedContains($path);
})->with([
    'old name' => 'wordpress-20260101000000',
    'new name' => 'site-a-wordpress-12-20260101000000-k3x9qa',
]);

test('retention deletes an old named file and keeps the new one', function () {
    Bus::fake([DeleteFileJob::class]);
    SSH::fake();

    vitoPestFeatureBackupTestKeep(1);
    $this->backupFile->update(['name' => 'wordpress-20260101000000']);

    $new = app(RunBackup::class)->run($this->backup);

    expect($this->backupFile->refresh()->status)->toBe(BackupFileStatus::DELETING)
        ->and($new->refresh()->status)->toBe(BackupFileStatus::CREATED);
    Bus::assertDispatchedTimes(DeleteFileJob::class, 1);
});

test('extract archive defaults owner to the server ssh user', function () {
    SSH::fake();
    $this->server->update(['ssh_user' => 'ubuntu']);

    $this->server->os()->extractArchive('/tmp/backup.tar.gz', '/home/ubuntu/restored');

    SSH::assertExecutedContains("chown -R -- 'ubuntu:ubuntu'");
    SSH::assertNotExecutedContains('vito:vito');
});

test('extract archive keeps an explicit owner', function () {
    SSH::fake();
    $this->server->update(['ssh_user' => 'ubuntu']);

    $this->server->os()->extractArchive('/tmp/backup.tar.gz', '/home/ubuntu/restored', 'ubuntu:www');

    SSH::assertExecutedContains("chown -R -- 'ubuntu:www'");
});

test('extract archive extracts once into a temporary directory beside the downloaded archive', function () {
    SSH::fake();

    $this->server->os()->extractArchive('/tmp/backup.tar.gz', '/home/vito/example.com-restore');

    $script = SSH::getExecutedCommands()[0];
    expect(substr_count($script, 'tar -xzf'))->toBe(1);
    SSH::assertExecutedContains("sudo mktemp -d \"\$(dirname '/tmp/backup.tar.gz')/.vito-restore.XXXXXX\")");
    SSH::assertExecutedContains("sudo tar -xzf '/tmp/backup.tar.gz' -C \"\$TEMP_DIR/new\"");
    SSH::assertExecutedContains('Archive must contain exactly one top-level item');
    SSH::assertNotExecutedContains('-C "$DEST_DIR"');
});

test('extract archive cleans up the temporary directory on exit unless a swap is pending', function () {
    SSH::fake();

    $this->server->os()->extractArchive('/tmp/backup.tar.gz', '/home/vito/example.com-restore');

    SSH::assertExecutedContains("trap 'if [ -z \"\$SWAP_PENDING\" ]; then sudo rm -rf --one-file-system \"\$TEMP_DIR\" || true; fi' EXIT");
});

test('extract archive swaps the restore path only after preparing the restored files', function () {
    SSH::fake();

    $this->server->os()->extractArchive('/tmp/backup.tar.gz', '/home/vito/example.com-restore');

    $script = SSH::getExecutedCommands()[0];
    $extract = strpos($script, 'sudo tar -xzf');
    $chown = strpos($script, 'sudo chown -R');
    $moveAside = strpos($script, "sudo mv -T '/home/vito/example.com-restore' \"\$TEMP_DIR/old\"");
    $moveIn = strpos($script, "sudo mv -T \"\$RESTORED\" '/home/vito/example.com-restore'");

    expect($extract)->not->toBeFalse()
        ->and($chown)->not->toBeFalse()
        ->and($moveAside)->not->toBeFalse()
        ->and($moveIn)->not->toBeFalse()
        ->and($chown)->toBeGreaterThan($extract)
        ->and($moveAside)->toBeGreaterThan($chown)
        ->and($moveIn)->toBeGreaterThan($moveAside);
    SSH::assertExecutedContains("sudo test -e '/home/vito/example.com-restore'");
    SSH::assertExecutedContains("sudo mv -T \"\$TEMP_DIR/old\" '/home/vito/example.com-restore'");
    SSH::assertExecutedContains('Failed to move existing restore path aside, the previous content may be kept at $TEMP_DIR/old');
    SSH::assertNotExecutedContains("rm -rf '/home/vito/example.com-restore'");
});

test('a mysql backup cannot be restored to a postgresql database on the same server', function () {
    Bus::fake();
    $this->actingAs($this->user);
    $postgresql = $this->server->services()->create(['type' => 'database', 'name' => 'postgresql', 'version' => '17', 'status' => ServiceStatus::READY, 'is_default' => 0]);
    $backupFile = vitoPestFeatureBackupTestDatabaseBackupFile(['database_engine' => 'mysql', 'database_version' => '8.4.0']);
    $targetDatabase = Database::factory()->create(['server_id' => $this->server->id, 'service_id' => $postgresql->id]);

    vitoPestFeatureBackupTestPostRestore($backupFile, $targetDatabase)
        ->assertSessionHasErrors(['database' => 'The backup was taken from mysql and cannot be restored to a postgresql database.']);

    Bus::assertNotDispatched(RestoreDatabaseJob::class);
});

test('a backup of a postgresql database on a mixed server runs the postgresql backup', function () {
    Http::fake();
    SSH::fake('17.2');
    $postgresql = $this->server->services()->create(['type' => 'database', 'name' => 'postgresql', 'version' => '17', 'status' => ServiceStatus::READY, 'is_default' => 0]);
    $database = Database::factory()->create(['server_id' => $this->server->id, 'service_id' => $postgresql->id]);
    $storage = StorageProvider::factory()->create([
        'user_id' => $this->user->id,
        'provider' => Local::id(),
        'credentials' => ['path' => '/home/vito/backups'],
    ]);
    $backup = Backup::factory()->create([
        'server_id' => $this->server->id,
        'database_id' => $database->id,
        'storage_id' => $storage->id,
    ]);

    $backupFile = app(RunBackup::class)->run($backup);

    SSH::assertExecutedContains('sudo -u postgres pg_dump');
    SSH::assertNotExecutedContains('mysqldump');
    expect($backupFile->refresh()->database_engine)->toBe('postgresql');
});

test('clickhouse backups are native archives with a tar gz extension', function () {
    $backupFile = vitoPestFeatureBackupTestDatabaseBackupFile();
    $this->server->database()->update(['name' => 'clickhouse', 'version' => '26.8']);
    $fresh = BackupFile::query()->findOrFail($backupFile->id);

    expect($fresh->database_engine)->toBeNull()
        ->and($fresh->tempPath())->toEndWith('.tar.gz')
        ->and($fresh->path())->toEndWith('.tar.gz');

    Http::fake(['*oauth2/token' => Http::response(['access_token' => 'fresh-access', 'expires_in' => 14400]), '*' => Http::response([])]);
    SSH::fake('{"id": "id:a4ayc", "size": 1024}');
    $run = app(RunBackup::class)->run($fresh->backup);
    $archive = '/var/lib/clickhouse/backups/vito-'.md5($run->tempPath()).'.tar.gz';

    expect($run->refresh()->database_engine)->toBe('clickhouse');
    SSH::assertExecutedContains("BACKUP DATABASE `{$fresh->backup->database->name}` AS vito TO File('{$archive}')");
    SSH::assertExecutedContains("sudo mv {$archive} '{$run->tempPath()}'");
});

test('a clickhouse restore replaces the chosen database', function () {
    Http::fake(['*oauth2/token' => Http::response(['access_token' => 'fresh-access', 'expires_in' => 14400]), '*' => Http::response([])]);
    SSH::fake('output');
    $this->actingAs($this->user);
    $backupFile = vitoPestFeatureBackupTestDatabaseBackupFile(['database_engine' => 'clickhouse', 'database_version' => '26.8.82']);
    $this->server->database()->update(['name' => 'clickhouse', 'version' => '26.8']);
    $target = Database::factory()->create(['server_id' => $this->server->id, 'name' => 'other_target']);

    vitoPestFeatureBackupTestPostRestore($backupFile, $target)->assertSessionDoesntHaveErrors();

    $tempPath = $backupFile->restoreTempPath($this->server);
    $archive = '/var/lib/clickhouse/backups/vito-'.md5($tempPath).'.tar.gz';
    SSH::assertExecutedContains("sudo mv '{$tempPath}' {$archive}");
    SSH::assertExecutedContains('DROP DATABASE IF EXISTS `other_target` SYNC SETTINGS max_table_size_to_drop=0, max_partition_size_to_drop=0');
    SSH::assertExecutedContains("RESTORE DATABASE vito AS `other_target` FROM File('{$archive}')");
    SSH::assertNotExecutedContains("DROP DATABASE IF EXISTS `{$backupFile->backup->database->name}`");
});

test('a clickhouse restore checks the archive before it drops the database', function () {
    $script = (string) view('ssh.services.database.clickhouse.restore', ['database' => 'app', 'path' => '/tmp/x.tar.gz']);
    $drop = base64_encode('DROP DATABASE IF EXISTS `app` SYNC SETTINGS max_table_size_to_drop=0, max_partition_size_to_drop=0');
    $restore = base64_encode("RESTORE DATABASE vito AS `app` FROM File('/var/lib/clickhouse/backups/vito-".md5('/tmp/x.tar.gz').".tar.gz')");

    expect($script)->toContain('|| ! sudo tar -tzf ', "|| ! echo {$drop} |", "|| ! echo {$restore} |")
        ->and(strpos($script, 'tar -tzf'))->toBeLessThan(strpos($script, $drop))
        ->and(strpos($script, $drop))->toBeLessThan(strpos($script, $restore));
});

test('a mysql backup cannot be restored to clickhouse', function () {
    Bus::fake();
    $this->actingAs($this->user);
    $backupFile = vitoPestFeatureBackupTestDatabaseBackupFile(['database_engine' => 'mysql', 'database_version' => '8.0.36']);
    $targetServer = vitoPestFeatureBackupTestCreateTargetServer('clickhouse', '26.8');

    vitoPestFeatureBackupTestPostRestore($backupFile, Database::factory()->create(['server_id' => $targetServer->id]))
        ->assertSessionHasErrors('database');

    Bus::assertNotDispatched(RestoreDatabaseJob::class);
});
