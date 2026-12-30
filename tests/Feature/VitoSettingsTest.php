<?php

use App\Actions\Server\GenerateInstanceKey;
use App\Providers\AppServiceProvider;
use Illuminate\Encryption\Encrypter;
use Illuminate\Foundation\Http\Events\RequestHandled;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->originalStoragePath = storage_path();
});

test('export settings', function () {
    $this->actingAs($this->user);

    $response = $this->get(route('vito-settings.export'))
        ->assertDownload('vito-backup-'.date('Y-m-d').'.zip');

    expect(is_dir(dirname($response->baseResponse->getFile()->getPathname())))->toBeFalse();
});

test('export archives the active environment file as .env', function () {
    $root = sys_get_temp_dir().'/vito-export-test-'.Str::random(8);
    File::makeDirectory($root);
    File::put($root.'/.env', 'APP_KEY=default');
    File::put($root.'/.env.production', 'APP_KEY=active');
    app()->useEnvironmentPath($root);
    app()->loadEnvironmentFrom('.env.production');
    $this->actingAs($this->user);
    $marker = storage_path(GenerateInstanceKey::MARKER);
    $marked = File::exists($marker);
    touch($marker);

    $download = tempnam(sys_get_temp_dir(), 'vito-export-');
    $archive = null;
    Event::listen(RequestHandled::class, function (RequestHandled $event) use (&$archive, $download): void {
        $archive = $event->response->getFile()->getPathname();
        File::copy($archive, $download);
    });

    try {
        $this->get(route('vito-settings.export'))->assertDownload();

        $zip = new ZipArchive;
        $zip->open($download);
        expect($zip->getFromName('.env'))->toBe('APP_KEY=active')
            ->and($zip->locateName(basename(GenerateInstanceKey::MARKER)))->not->toBeFalse();
        $zip->close();
        expect(File::exists($archive))->toBeFalse();
    } finally {
        app()->useEnvironmentPath(base_path());
        app()->loadEnvironmentFrom('.env');
        File::deleteDirectory($root);
        File::delete($download);
        if (! $marked) {
            File::delete($marker);
        }
    }
});

test('export is disabled in demo mode', function () {
    config(['app.demo' => true]);
    $this->actingAs($this->user);

    $this->get(route('vito-settings.export'))->assertForbidden();
});

test('import installs secrets with owner-only permissions', function () {
    $originalStoragePath = storage_path();
    $root = sys_get_temp_dir().'/vito-import-test-'.Str::random(8);
    File::makeDirectory($root.'/storage/app', 0755, true);
    File::copy(storage_path(config('core.ssh_public_key_name')), $root.'/storage/'.config('core.ssh_public_key_name'));
    app()->useStoragePath($root.'/storage');
    app()->useEnvironmentPath($root);
    File::put($root.'/.env', 'APP_KEY=before');
    Artisan::shouldReceive('call')->once()->with('optimize', []);
    Artisan::shouldReceive('call')->once()->with('queue:restart');

    $zipPath = $root.'/backup.zip';
    $zip = new ZipArchive;
    $zip->open($zipPath, ZipArchive::CREATE);
    foreach ([
        'database.sqlite' => 'db',
        '.env' => 'APP_KEY=test',
        'ssh-public.key' => 'public',
        'ssh-private.pem' => 'private',
        'key-pairs/1' => 'key',
        'key-pairs/1.pub' => 'key.pub',
        'server-logs/1-test.log' => 'log',
    ] as $name => $content) {
        $zip->addFromString($name, $content);
    }
    $zip->close();

    try {
        $this->actingAs($this->user)
            ->post(route('vito-settings.import'), [
                'backup_file' => new UploadedFile($zipPath, 'backup.zip', 'application/zip', null, true),
            ])
            ->assertRedirect(route('vito-settings'));

        $mode = fn (string $path): int => fileperms($path) & 0777;

        expect(file_get_contents($root.'/.env'))->toBe('APP_KEY=test');
        foreach (['.env', 'storage/database.sqlite', 'storage/ssh-private.pem', 'storage/app/key-pairs/1', 'storage/app/key-pairs/1.pub', 'storage/app/server-logs/1-test.log'] as $file) {
            expect($mode($root.'/'.$file))->toBe(0600, $file);
        }
        foreach (['storage/app/key-pairs', 'storage/app/server-logs'] as $directory) {
            expect($mode($root.'/'.$directory))->toBe(0700, $directory);
        }
    } finally {
        app()->useStoragePath($originalStoragePath);
        app()->useEnvironmentPath(base_path());
        File::deleteDirectory($root);
    }
});

function vitoImportRoot(): string
{
    $root = sys_get_temp_dir().'/vito-import-test-'.Str::random(8);
    File::makeDirectory($root.'/storage/app', 0755, true);
    File::copy(storage_path(config('core.ssh_public_key_name')), $root.'/storage/'.config('core.ssh_public_key_name'));
    app()->useStoragePath($root.'/storage');
    app()->useEnvironmentPath($root);

    return $root;
}

/**
 * @param  array<string, string>  $files
 */
function vitoBackup(string $root, array $files): UploadedFile
{
    $zip = new ZipArchive;
    $zip->open($root.'/backup.zip', ZipArchive::CREATE);
    foreach ($files as $name => $content) {
        $zip->addFromString($name, $content);
    }
    $zip->close();

    return new UploadedFile($root.'/backup.zip', 'backup.zip', 'application/zip', null, true);
}

function restartedVitoDecrypts(string $encrypted): string
{
    (new AppServiceProvider(app()))->register();
    app()->forgetInstance('encrypter');
    Crypt::clearResolvedInstance('encrypter');

    return Crypt::decryptString($encrypted);
}

afterEach(function () {
    app()->useStoragePath($this->originalStoragePath);
    app()->useEnvironmentPath(base_path());
    if (isset($this->root)) {
        File::deleteDirectory($this->root);
    }
});

test('an instance configured by environment variables reads the data of a backup with another key', function (string $keyFile) {
    $sourceKey = 'base64:'.base64_encode(str_repeat('s', 32));
    $encrypted = (new Encrypter(str_repeat('s', 32), 'AES-256-CBC'))->encryptString('secret');
    $this->root = vitoImportRoot();
    Artisan::shouldReceive('call')->once()->with('optimize', ['--except' => 'config']);
    Artisan::shouldReceive('call')->once()->with('queue:restart');

    $this->actingAs($this->user)->post(route('vito-settings.import'), [
        'backup_file' => vitoBackup($this->root, [
            'database.sqlite' => 'db',
            $keyFile => $keyFile === '.env' ? "APP_KEY={$sourceKey}\nAPP_URL=http://vps.test" : $sourceKey,
            'ssh-public.key' => 'public',
            'ssh-private.pem' => 'private',
        ]),
    ])->assertRedirect(route('vito-settings'));

    expect(File::exists($this->root.'/.env'))->toBeFalse()
        ->and(fileperms($this->root.'/storage/app/previous-app-keys') & 0777)->toBe(0600);

    chmod($this->root.'/storage/app/previous-app-keys', 0755);
    expect(restartedVitoDecrypts($encrypted))->toBe('secret');
    clearstatcache();
    expect(fileperms($this->root.'/storage/app/previous-app-keys') & 0777)->toBe(0600);
})->with(['an export of a VPS' => '.env', 'an export without an environment file' => 'app-keys']);

test('export includes every key that decrypts the data', function () {
    $previous = 'base64:'.base64_encode(str_repeat('p', 32));
    config(['app.previous_keys' => [$previous]]);
    $download = tempnam(sys_get_temp_dir(), 'vito-export-');
    Event::listen(RequestHandled::class, function (RequestHandled $event) use ($download): void {
        File::copy($event->response->getFile()->getPathname(), $download);
    });

    $this->actingAs($this->user)->get(route('vito-settings.export'))->assertDownload();

    $zip = new ZipArchive;
    $zip->open($download);
    expect(explode("\n", (string) $zip->getFromName('app-keys')))->toBe([config('app.key'), $previous]);
    $zip->close();
    File::delete($download);
});

test('import refuses a backup that is not complete and changes nothing', function (string $missing) {
    $this->root = vitoImportRoot();
    File::put($this->root.'/storage/database.sqlite', 'current');
    $files = ['database.sqlite' => 'db', 'ssh-public.key' => 'public', 'ssh-private.pem' => 'private'];
    unset($files[$missing]);
    Artisan::shouldReceive('call')->never();

    $this->actingAs($this->user)->post(route('vito-settings.import'), [
        'backup_file' => vitoBackup($this->root, $files),
    ])->assertSessionHasErrors(['backup_file' => "The backup has no {$missing}. Upload a file made with Export, without unpacking it."]);

    expect(File::get($this->root.'/storage/database.sqlite'))->toBe('current');
})->with(['database.sqlite', 'ssh-public.key', 'ssh-private.pem']);

test('import refuses a backup with an invalid environment file and changes nothing', function () {
    $this->root = vitoImportRoot();
    File::put($this->root.'/storage/database.sqlite', 'current');
    Artisan::shouldReceive('call')->never();

    $this->actingAs($this->user)->post(route('vito-settings.import'), [
        'backup_file' => vitoBackup($this->root, [
            'database.sqlite' => 'db',
            '.env' => 'APP_NAME=My Vito',
            'ssh-public.key' => 'public',
            'ssh-private.pem' => 'private',
        ]),
    ])->assertSessionHasErrors(['backup_file' => 'The .env file in the backup is not valid.']);

    expect(File::get($this->root.'/storage/database.sqlite'))->toBe('current');
});

test('import refuses a backup with a folder in place of a required file and changes nothing', function () {
    $this->root = vitoImportRoot();
    File::put($this->root.'/storage/database.sqlite', 'current');
    Artisan::shouldReceive('call')->never();

    $this->actingAs($this->user)->post(route('vito-settings.import'), [
        'backup_file' => vitoBackup($this->root, [
            'database.sqlite' => 'db',
            'ssh-public.key/file' => 'public',
            'ssh-private.pem' => 'private',
        ]),
    ])->assertSessionHasErrors('backup_file');

    expect(File::get($this->root.'/storage/database.sqlite'))->toBe('current');
});

test('an import that stops halfway keeps the keys of the database it replaced', function () {
    $encrypted = (new Encrypter(str_repeat('s', 32), 'AES-256-CBC'))->encryptString('secret');
    $this->root = vitoImportRoot();
    File::makeDirectory($this->root.'/storage/ssh-private.pem');

    $this->actingAs($this->user)->post(route('vito-settings.import'), [
        'backup_file' => vitoBackup($this->root, [
            'database.sqlite' => 'db',
            'app-keys' => 'base64:'.base64_encode(str_repeat('s', 32)),
            'ssh-public.key' => 'public',
            'ssh-private.pem' => 'private',
        ]),
    ])->assertServerError();

    expect(File::get($this->root.'/storage/database.sqlite'))->toBe('db')
        ->and(restartedVitoDecrypts($encrypted))->toBe('secret');
});
