<?php

use App\Enums\BackupType;
use App\Facades\SSH;
use App\Models\Backup;
use App\Models\BackupFile;
use App\Models\StorageProvider as StorageProviderModel;
use App\StorageProviders\S3;
use Aws\Command;
use Aws\Handler\Guzzle\GuzzleHandler;
use Aws\Result;
use Aws\S3\Exception\S3Exception;
use Aws\S3\S3Client;
use GuzzleHttp\Client;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Promise\FulfilledPromise;
use GuzzleHttp\Psr7\Response;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Arr;
use Psr\Http\Message\RequestInterface;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

uses(RefreshDatabase::class);

test('s3 ssh upload normalizes its destination and reports an unknown size', function (): void {
    SSH::fake('upload: /tmp/backup.tar.gz to s3://fake-bucket/backups/nightly_backup.tar.gz');
    $storageProvider = StorageProviderModel::factory()->create([
        'provider' => S3::id(),
        'credentials' => [
            'key' => 'fake-key',
            'secret' => 'fake-secret',
            'region' => 'us-east-1',
            'bucket' => 'fake-bucket',
        ],
    ]);

    $result = (new S3($storageProvider))->ssh($this->server)->upload('/tmp/backup.tar.gz', '/backups//nightly backup.tar.gz');

    expect($result)->toBe(['size' => null]);
    SSH::assertExecutedContains('s3://fake-bucket/backups/nightly_backup.tar.gz');
});

test('s3 ssh commands quote credentials and paths', function (): void {
    SSH::fake('upload: Download successful Delete successful');

    $probe = <<<'TXT'
    p&b"c'd$e`f\g!h@i#j%k l
    TXT;

    $storageProvider = StorageProviderModel::factory()->create([
        'provider' => S3::id(),
        'credentials' => [
            'key' => $probe,
            'secret' => $probe,
            'region' => 'us-east-1',
            'bucket' => 'fake-bucket',
        ],
    ]);
    $storage = (new S3($storageProvider))->ssh($this->server);

    $storage->upload('/tmp/backup.tar.gz', 'backups/it\'s here.tar.gz');
    $storage->download('backups/it\'s here.tar.gz', '/tmp/'.$probe);
    $storage->delete('backups/it\'s here.tar.gz');

    SSH::assertExecutedContains('export AWS_ACCESS_KEY_ID='.escapeshellarg($probe));
    SSH::assertExecutedContains('export AWS_SECRET_ACCESS_KEY='.escapeshellarg($probe));
    SSH::assertExecutedContains("'s3://fake-bucket/backups/it_s_here.tar.gz' ".escapeshellarg('/tmp/'.$probe));
    SSH::assertExecutedContains("aws s3 rm 's3://fake-bucket/backups/it_s_here.tar.gz' --cli-connect-timeout ");
    SSH::assertNotExecutedContains('&amp;');
});

test('s3 connect successful', function () {
    $storageProvider = StorageProviderModel::factory()->create([
        'provider' => S3::id(),
        'credentials' => [
            'api_url' => 'https://fake-bucket.s3.us-east-1.s3-compatible.com',
            'key' => 'fake-key',
            'secret' => 'fake-secret',
            'region' => 'us-east-1',
            'bucket' => 'fake-bucket',
            'path' => '/',
        ],
    ]);

    $s3ClientMock = $this->getMockBuilder(S3Client::class)
        ->disableOriginalConstructor()
        ->onlyMethods(['getCommand', 'execute'])
        ->getMock();

    $s3ClientMock->expects($this->once())
        ->method('getCommand')
        ->with('listBuckets')
        ->willReturn(new Command('listBuckets'));

    $s3ClientMock->expects($this->once())
        ->method('execute')
        ->willReturn(['Buckets' => []]);

    $s3 = $this->getMockBuilder(S3::class)
        ->setConstructorArgs([$storageProvider])
        ->onlyMethods(['getClient'])
        ->getMock();

    $s3->expects($this->once())
        ->method('getClient')
        ->willReturn($s3ClientMock);

    expect($s3->connect($storageProvider->credentials))->toBeTrue();
});

test('s3 connect failure', function () {
    $storageProvider = StorageProviderModel::factory()->create([
        'provider' => S3::id(),
        'credentials' => [
            'key' => 'fake-key',
            'secret' => 'fake-secret',
            'region' => 'us-east-1',
            'bucket' => 'fake-bucket',
            'path' => '/',
        ],
    ]);

    $s3ClientMock = $this->getMockBuilder(S3Client::class)
        ->disableOriginalConstructor()
        ->onlyMethods(['getCommand', 'execute'])
        ->getMock();

    $s3ClientMock->expects($this->once())
        ->method('getCommand')
        ->with('listBuckets')
        ->willReturn(new Command('listBuckets'));

    $s3ClientMock->expects($this->once())
        ->method('execute')
        ->willThrowException(new S3Exception('Error', new Command('ListBuckets')));

    $s3 = $this->getMockBuilder(S3::class)
        ->setConstructorArgs([$storageProvider])
        ->onlyMethods(['getClient'])
        ->getMock();

    $s3->expects($this->once())
        ->method('getClient')
        ->willReturn($s3ClientMock);

    expect($s3->connect($storageProvider->credentials))->toBeFalse();
});

test('S3 downloads use streaming and the same normalized key as uploads', function () {
    $storage = StorageProviderModel::factory()->create([
        'provider' => S3::id(),
        'credentials' => ['key' => 'key', 'secret' => 'secret', 'region' => 'us-east-1', 'bucket' => 'bucket', 'path' => '/back ups//'],
    ]);
    $backup = Backup::factory()->create([
        'server_id' => $this->server->id,
        'storage_id' => $storage->id,
        'type' => BackupType::FILE,
        'path' => '/home/vito/example.com',
    ]);
    $file = BackupFile::factory()->create(['backup_id' => $backup->id, 'name' => 'archive']);
    $object = ['Bucket' => 'bucket', 'Key' => 'back_ups/example.com/archive.tar.gz'];
    $client = Mockery::mock(S3Client::class);
    $client->shouldReceive('headObject')->once()->with($object)->andReturn(new Result(['ContentLength' => 10]));
    $client->shouldReceive('getObject')->once()->withArgs(function (array $arguments) use ($object): bool {
        fwrite($arguments['@http']['sink'], 's3 archive');

        return Arr::except($arguments, ['@http', '@retries']) === $object;
    });
    $provider = Mockery::mock(S3::class, [$storage])->makePartial();
    $provider->shouldReceive('getClient')->once()->andReturn($client);

    $download = $provider->download($file);
    expect($download['size'])->toBe(10);
    ob_start();
    try {
        ($download['stream'])();
        expect(ob_get_contents())->toBe('s3 archive');
    } finally {
        ob_end_clean();
    }
});

test('S3 download failures distinguish missing archives from provider errors', function (int $status) {
    $storage = StorageProviderModel::factory()->create([
        'provider' => S3::id(),
        'credentials' => ['key' => 'key', 'secret' => 'secret', 'region' => 'us-east-1', 'bucket' => 'bucket', 'path' => '/backups'],
    ]);
    $backup = Backup::factory()->create([
        'server_id' => $this->server->id, 'storage_id' => $storage->id, 'type' => BackupType::FILE, 'path' => '/home/vito/example.com',
    ]);
    $file = BackupFile::factory()->create(['backup_id' => $backup->id]);
    $client = Mockery::mock(S3Client::class);
    $exception = new S3Exception('Failed', new Command('HeadObject'), ['response' => new Response($status)]);
    $client->shouldReceive('headObject')->once()->andThrow($exception);
    $client->shouldReceive('getObject')->times($status === 403 ? 1 : 0)->andThrow($exception);
    $provider = Mockery::mock(S3::class, [$storage])->makePartial();
    $provider->shouldReceive('getClient')->once()->andReturn($client);

    expect(fn () => $provider->download($file))->toThrow($status === 404 ? NotFoundHttpException::class : S3Exception::class);
})->with([404, 403, 503]);

test('S3 downloads work on storage that refuses HEAD', function (int $status, int $rangeStatus, array $headers) {
    $storage = StorageProviderModel::factory()->create([
        'provider' => S3::id(),
        'credentials' => ['key' => 'key', 'secret' => 'secret', 'region' => 'us-east-1', 'bucket' => 'bucket', 'path' => '/backups'],
    ]);
    $backup = Backup::factory()->create([
        'server_id' => $this->server->id, 'storage_id' => $storage->id, 'type' => BackupType::FILE, 'path' => '/home/vito/example.com',
    ]);
    $file = BackupFile::factory()->create(['backup_id' => $backup->id]);
    $provider = new class($storage) extends S3
    {
        public Closure $httpHandler;

        public function getClient(): S3Client
        {
            return new S3Client([...$this->clientConfig, 'http_handler' => $this->httpHandler]);
        }
    };
    $requests = [];
    $probes = [];
    $provider->httpHandler = Closure::fromCallable(new GuzzleHandler(new Client(['handler' => HandlerStack::create(
        static function (RequestInterface $request, array $options) use (&$requests, &$probes, $status, $rangeStatus, $headers): FulfilledPromise {
            $range = $request->getHeaderLine('Range');
            $requests[] = trim($request->getMethod().' '.$range);

            if ($request->getMethod() === 'HEAD') {
                return new FulfilledPromise(new Response($status));
            }

            if ($range !== '') {
                $response = new Response($rangeStatus, $headers, 'a');
                $options['on_headers']($response);
                $probes[] = $response->getStatusCode();

                return new FulfilledPromise($response);
            }

            fwrite($options['sink'], 'archive');

            return new FulfilledPromise(new Response(200, ['Content-Length' => '7']));
        }
    )])));

    $download = $provider->download($file);
    expect($download['size'])->toBe(7);
    ob_start();
    try {
        ($download['stream'])();
        expect(ob_get_contents())->toBe('archive');
    } finally {
        ob_end_clean();
    }

    expect($requests)->toBe(['HEAD', 'GET bytes=0-0', 'GET'])
        ->and($probes)->toBe($rangeStatus === 206 ? [206] : []);
})->with([403, 405, 501])->with([
    'range' => [206, ['Content-Range' => 'bytes 0-0/7', 'Content-Length' => '1']],
    'range ignored' => [200, ['Content-Length' => '7']],
]);

test('S3 downloads fail when storage that refuses HEAD does not report the size', function (int $rangeStatus, array $headers) {
    $storage = StorageProviderModel::factory()->create([
        'provider' => S3::id(),
        'credentials' => ['key' => 'key', 'secret' => 'secret', 'region' => 'us-east-1', 'bucket' => 'bucket', 'path' => '/backups'],
    ]);
    $backup = Backup::factory()->create([
        'server_id' => $this->server->id, 'storage_id' => $storage->id, 'type' => BackupType::FILE, 'path' => '/home/vito/example.com',
    ]);
    $file = BackupFile::factory()->create(['backup_id' => $backup->id]);
    $client = Mockery::mock(S3Client::class);
    $client->shouldReceive('headObject')->once()->andThrow(new S3Exception('Failed', new Command('HeadObject'), ['response' => new Response(403)]));
    $client->shouldReceive('getObject')->once()->andReturnUsing(function (array $arguments) use ($rangeStatus, $headers): Result {
        $response = new Response($rangeStatus, $headers);

        try {
            $arguments['@http']['on_headers']($response);
        } catch (RuntimeException $e) {
            throw new S3Exception('Failed', new Command('GetObject'), ['response' => $response], $e);
        }

        return new Result(['ContentRange' => $response->getHeaderLine('Content-Range')]);
    });
    $provider = Mockery::mock(S3::class, [$storage])->makePartial();
    $provider->shouldReceive('getClient')->once()->andReturn($client);

    expect(fn () => $provider->download($file))->toThrow(RuntimeException::class, 'The storage provider did not report the size of the backup file.');
})->with([
    'unknown range size' => [206, ['Content-Range' => 'bytes 0-0/*']],
    'no range header' => [206, []],
    'range ignored without a length' => [200, []],
]);

test('S3 downloads stream to the output and preserve endpoint addressing', function (string $endpoint, string $authority, string $path) {
    $storage = StorageProviderModel::factory()->create([
        'provider' => S3::id(),
        'credentials' => ['key' => 'key', 'secret' => 'secret', 'region' => 'us-east-1', 'bucket' => 'bucket', 'path' => '/backups', 'api_url' => $endpoint],
    ]);
    $backup = Backup::factory()->create([
        'server_id' => $this->server->id, 'storage_id' => $storage->id, 'type' => BackupType::FILE, 'path' => '/home/vito/example.com',
    ]);
    $file = BackupFile::factory()->create(['backup_id' => $backup->id, 'name' => 'archive']);
    $provider = new class($storage) extends S3
    {
        public Closure $httpHandler;

        public function getClient(): S3Client
        {
            return new S3Client([
                ...$this->clientConfig,
                'http_handler' => $this->httpHandler,
            ]);
        }
    };
    $provider->httpHandler = static function (RequestInterface $request, array $options) use ($authority, $path): FulfilledPromise {
        expect($options['stream'] ?? false)->toBeFalse()
            ->and($request->getUri()->getAuthority())->toBe($authority)
            ->and($request->getUri()->getPath())->toBe($path);

        if (isset($options['sink'])) {
            fwrite($options['sink'], 'archive');
        }

        return new FulfilledPromise(new Response(200, ['Content-Length' => '7']));
    };

    $download = $provider->download($file);
    expect($download['size'])->toBe(7);
    ob_start();
    try {
        ($download['stream'])();
        expect(ob_get_contents())->toBe('archive');
    } finally {
        ob_end_clean();
    }
})->with([
    ['', 'bucket.s3.us-east-1.amazonaws.com', '/backups/example.com/archive.tar.gz'],
    ['https://objects.example.test:9000', 'objects.example.test:9000', '/bucket/backups/example.com/archive.tar.gz'],
]);
