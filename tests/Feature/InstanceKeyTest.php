<?php

use App\Actions\Bootstrap\GetBootstrap;
use App\Actions\Server\GenerateInstanceKey;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->originalStoragePath = storage_path();
    $this->root = sys_get_temp_dir().'/vito-instance-key-'.Str::random(8);
    File::makeDirectory($this->root.'/app', 0755, true);
    app()->useStoragePath($this->root);
    app()->useEnvironmentPath($this->root);
    config(['core.ssh_private_key_name' => 'ssh-private.pem', 'core.ssh_public_key_name' => 'ssh-public.key']);
});

afterEach(function () {
    app()->useStoragePath($this->originalStoragePath);
    app()->useEnvironmentPath(base_path());
    File::deleteDirectory($this->root);
});

function oldInstanceKey(string $directory): string
{
    exec('openssl genpkey -algorithm RSA -out '.escapeshellarg($directory.'/ssh-private.pem').' 2>/dev/null');
    generate_public_key($directory.'/ssh-private.pem', $directory.'/ssh-public.key');

    return File::get($directory.'/ssh-public.key');
}

test('an older key is replaced once', function () {
    $old = oldInstanceKey($this->root);
    $oldPrivate = File::get($this->root.'/ssh-private.pem');

    $this->artisan('ssh-key:generate', ['--upgrade' => true])->assertSuccessful();
    $new = File::get($this->root.'/ssh-public.key');
    $this->artisan('ssh-key:generate', ['--upgrade' => true])->assertSuccessful();

    expect($new)->toStartWith('ssh-ed25519 ')->toEndWith(" vito-instance\n")->not->toBe($old)
        ->and(File::get($this->root.'/ssh-public.key'))->toBe($new)
        ->and(fileperms($this->root.'/ssh-private.pem') & 0777)->toBe(0600);
    expect(File::get($this->root.'/previous-ssh-private.pem'))->toBe($oldPrivate)
        ->and(fileperms($this->root.'/previous-ssh-private.pem') & 0777)->toBe(0600)
        ->and(File::glob($this->root.'/new-*'))->toBe([]);
});

test('a key that an admin puts back stays', function (string $files) {
    $old = oldInstanceKey($this->root);
    $this->artisan('ssh-key:generate', ['--upgrade' => true])->assertSuccessful();
    chmod($this->root.'/previous-ssh-private.pem', 0755);

    File::copy($this->root.'/previous-ssh-private.pem', $this->root.'/ssh-private.pem');
    if ($files === 'both files') {
        File::put($this->root.'/ssh-public.key', $old);
    } elseif ($files === 'without a public key') {
        File::delete($this->root.'/ssh-public.key');
    }
    $private = File::get($this->root.'/ssh-private.pem');
    $this->artisan('ssh-key:generate', ['--upgrade' => true])->assertSuccessful();
    $this->artisan('ssh-key:generate', ['--upgrade' => true])->assertSuccessful();

    expect(File::get($this->root.'/ssh-private.pem'))->toBe($private)
        ->and(trim(explode(' ', File::get($this->root.'/ssh-public.key'))[1]))->toBe(trim(explode(' ', $old)[1]))
        ->and(fileperms($this->root.'/ssh-private.pem') & 0777)->toBe(0600)
        ->and(fileperms($this->root.'/previous-ssh-private.pem') & 0777)->toBe(0600);
})->with(['both files', 'the private key only', 'without a public key']);

test('a stopped replacement keeps the key that was in use', function () {
    oldInstanceKey($this->root);
    $oldPrivate = File::get($this->root.'/ssh-private.pem');
    $oldPublic = File::get($this->root.'/ssh-public.key');
    app(GenerateInstanceKey::class)->ensure();
    File::put($this->root.'/ssh-public.key', $oldPublic);
    File::delete($this->root.'/'.GenerateInstanceKey::MARKER);

    expect(app(GenerateInstanceKey::class)->ensure())->toBeTrue()
        ->and(File::get($this->root.'/previous-ssh-private.pem'))->toBe($oldPrivate)
        ->and(app(GenerateInstanceKey::class)->ensure())->toBeFalse();
});

test('a run that stopped before it was recorded does not replace the new key', function () {
    oldInstanceKey($this->root);
    app(GenerateInstanceKey::class)->ensure();
    $new = File::get($this->root.'/ssh-private.pem');
    File::delete($this->root.'/'.GenerateInstanceKey::MARKER);

    expect(app(GenerateInstanceKey::class)->ensure())->toBeFalse()
        ->and(File::get($this->root.'/ssh-private.pem'))->toBe($new)
        ->and(File::exists($this->root.'/'.GenerateInstanceKey::MARKER))->toBeTrue();
});

test('a new installation creates its key once', function () {
    $this->artisan('ssh-key:generate')->assertSuccessful();
    $key = File::get($this->root.'/ssh-public.key');
    $this->artisan('ssh-key:generate', ['--upgrade' => true])->assertSuccessful();
    $this->artisan('ssh-key:generate')->expectsOutputToContain('already exist');

    expect(File::get($this->root.'/ssh-public.key'))->toBe($key);
});

test('an interrupted replacement ends with a matching pair', function (string $moment) {
    oldInstanceKey($this->root);
    if ($moment === 'between the files of a second replacement') {
        app(GenerateInstanceKey::class)->ensure();
    }
    generate_key_pair($this->root.'/new-ssh-private.pem');
    if ($moment !== 'before the files are moved') {
        rename($this->root.'/new-ssh-private.pem', $this->root.'/ssh-private.pem');
    }

    expect(app(GenerateInstanceKey::class)->ensure())->toBeTrue();
    $public = File::get($this->root.'/ssh-public.key');
    generate_public_key($this->root.'/ssh-private.pem', $this->root.'/check');

    expect(explode(' ', File::get($this->root.'/check'))[1])->toBe(explode(' ', $public)[1])
        ->and(app(GenerateInstanceKey::class)->ensure())->toBeFalse();
})->with(['before the files are moved', 'between the files', 'between the files of a second replacement']);

test('the panel shows a new key at once', function () {
    app()->detectEnvironment(fn (): string => 'production');
    oldInstanceKey($this->root);
    $before = $this->actingAs($this->user)->getJson('/bootstrap')->assertSuccessful();
    app(GenerateInstanceKey::class)->ensure();
    app()->forgetInstance(GetBootstrap::class);

    $after = $this->getJson('/bootstrap')->assertSuccessful();

    expect($after->json('public_key_text'))->toContain(trim(File::get($this->root.'/ssh-public.key')))
        ->and($after->json('version'))->not->toBe($before->json('version'));
});

test('importing keeps a key of this version and replaces an older one', function (bool $older, bool $marked) {
    $source = $this->root.'/source';
    File::makeDirectory($source.'/app', 0755, true);
    if ($older || $marked) {
        oldInstanceKey($source);
    } else {
        app()->useStoragePath($source);
        app(GenerateInstanceKey::class)->ensure();
        app()->useStoragePath($this->root);
    }
    $exported = File::get($source.'/ssh-public.key');
    $zip = new ZipArchive;
    $zip->open($this->root.'/backup.zip', ZipArchive::CREATE);
    $zip->addFromString('database.sqlite', 'db');
    $zip->addFile($source.'/ssh-public.key', 'ssh-public.key');
    $zip->addFile($source.'/ssh-private.pem', 'ssh-private.pem');
    if ($marked) {
        $zip->addFromString(basename(GenerateInstanceKey::MARKER), '');
    }
    $zip->close();
    File::deleteDirectory($source);
    app(GenerateInstanceKey::class)->ensure();
    Artisan::shouldReceive('call')->once()->with('optimize', ['--except' => 'config']);
    Artisan::shouldReceive('call')->once()->with('queue:restart');

    $this->actingAs($this->user)->post(route('vito-settings.import'), [
        'backup_file' => new UploadedFile($this->root.'/backup.zip', 'backup.zip', 'application/zip', null, true),
    ])->assertRedirect(route('vito-settings'));

    $imported = File::get($this->root.'/ssh-public.key');
    expect($imported === $exported)->toBe(! $older)
        ->and(File::exists($this->root.'/'.GenerateInstanceKey::MARKER))->toBeTrue();
})->with(['older export' => [true, false], 'export of this version' => [false, false], 'export with a key of an admin' => [false, true]]);
