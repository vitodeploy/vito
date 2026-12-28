<?php

namespace App\StorageProviders;

use App\DTOs\DynamicField;
use App\Exceptions\AddressNotAllowed;
use App\Models\BackupFile;
use App\Models\Server;
use App\Models\StorageProvider;
use App\SSH\Storage\S3 as S3Storage;
use App\SSH\Storage\Storage;
use Aws\Middleware;
use Aws\S3\Exception\S3Exception;
use Aws\S3\S3Client;
use GuzzleHttp\Psr7\Uri;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use RuntimeException;

class S3 extends AbstractStorageProvider
{
    protected StorageProvider $storageProvider;

    protected ?S3Client $client = null;

    /**
     * @var array<string, mixed>
     */
    protected array $clientConfig = [];

    public static function id(): string
    {
        return 's3';
    }

    /**
     * @param  array<string, mixed>|null  $credentials
     */
    public function getApiUrl(?array $credentials = null): string
    {
        $credentials ??= $this->storageProvider->credentials;

        if (isset($credentials['api_url']) && $credentials['api_url']) {
            return $credentials['api_url'];
        }

        $region = $credentials['region'];

        return "https://s3.{$region}.amazonaws.com";
    }

    public function getClient(): S3Client
    {
        $client = new S3Client($this->clientConfig);
        $client->getHandlerList()->appendSign(Middleware::mapRequest($this->refuseOtherHost(...)), 'vito.host');

        return $client;
    }

    /**
     * @param  array<string, mixed>|null  $credentials
     * @return array<string, mixed>
     */
    public function buildClientConfig(?array $credentials = null): array
    {
        $credentials ??= $this->storageProvider->credentials;

        $this->clientConfig = [
            'credentials' => [
                'key' => $credentials['key'],
                'secret' => $credentials['secret'],
            ],
            'region' => $credentials['region'],
            'version' => 'latest',
            'endpoint' => $this->getApiUrl($credentials),
            'disable_express_session_auth' => true,
        ];

        if (empty($credentials['api_url']) && preg_match('/\A[a-z0-9-]+\z/i', $credentials['region']) !== 1) {
            throw AddressNotAllowed::because(__('The region is not valid.'));
        }

        if (! empty($credentials['api_url'])) {
            $this->clientConfig['http'] = $this->outboundAddress()->httpOptions($credentials['api_url']);
        }

        return $this->clientConfig;
    }

    /**
     * @return array<string, mixed>
     */
    public function validationRules(): array
    {
        return [
            'api_url' => ['nullable', 'url:http,https'],
            'key' => 'required',
            'secret' => 'required',
            'region' => ['required', 'regex:/^[a-z0-9-]+$/i'],
            'bucket' => 'required',
            'path' => 'nullable',
        ];
    }

    public function credentialData(array $input): array
    {
        return [
            'api_url' => $input['api_url'] ?? '',
            'key' => $input['key'],
            'secret' => $input['secret'],
            'region' => $input['region'],
            'bucket' => $input['bucket'],
            'path' => $input['path'] ?? '',
        ];
    }

    public static function editFields(): array
    {
        return [
            DynamicField::make('api_url')
                ->text()
                ->label('API URL'),
            DynamicField::make('key')
                ->text()
                ->label('Access Key'),
            DynamicField::make('secret')
                ->passwordWithToggle()
                ->label('Secret Key')
                ->description('Leave empty to keep the current secret key. Required when changing the API URL or region.'),
            DynamicField::make('region')
                ->text()
                ->label('Region'),
            DynamicField::make('bucket')
                ->text()
                ->label('Bucket Name'),
            DynamicField::make('path')
                ->text()
                ->label('Path'),
        ];
    }

    protected function editableFields(): array
    {
        return ['api_url', 'key', 'region', 'bucket', 'path'];
    }

    protected function secretFields(): array
    {
        return ['secret'];
    }

    protected function secretDestinationFields(): array
    {
        return ['api_url', 'region'];
    }

    public function connect(array $credentials): bool
    {
        try {
            $this->buildClientConfig($credentials);
            $this->getClient()->listBuckets();

            return true;
        } catch (S3Exception $e) {
            $this->throwIfNotAllowed($e);
            Log::error('Failed to connect to the provider', ['exception' => $e]);

            return false;
        }
    }

    public function download(BackupFile $backupFile): array
    {
        $this->buildClientConfig();
        $this->clientConfig['response_checksum_validation'] = 'when_required';
        $this->clientConfig['use_path_style_endpoint'] = ! empty($this->storageProvider->credentials['api_url']);
        $storage = new S3Storage($backupFile->backup->server, $this->storageProvider);

        try {
            $client = $this->getClient();
            $object = [
                'Bucket' => $this->storageProvider->credentials['bucket'],
                'Key' => $storage->prepareS3Path($backupFile->path()),
            ];
            $size = $this->objectSize($client, $object);
        } catch (S3Exception $e) {
            $this->throwIfNotAllowed($e);
            abort_if($e->getStatusCode() === 404, 404, 'The backup file does not exist.');
            throw $e;
        }

        return [
            'size' => $size,
            'stream' => static function () use ($client, $object): void {
                $client->getObject([...$object, '@retries' => 0, '@http' => [
                    'sink' => fopen('php://output', 'wb'),
                    'on_headers' => static function (ResponseInterface $response): void {
                        throw_if($response->getStatusCode() !== 200, RuntimeException::class, 'The storage provider refused the download.');
                    },
                ]]);
            },
        ];
    }

    /**
     * Some storage refuses HEAD but allows GET, so the size then comes from a request for the first byte.
     *
     * @param  array{Bucket: string, Key: string}  $object
     */
    private function objectSize(S3Client $client, array $object): int
    {
        try {
            return (int) $client->headObject($object)['ContentLength'];
        } catch (S3Exception $e) {
            if (! in_array($e->getStatusCode(), [403, 405, 501], true)) {
                throw $e;
            }
        }

        $size = null;

        try {
            $first = $client->getObject([...$object, 'Range' => 'bytes=0-0', '@retries' => 0, '@http' => [
                'on_headers' => static function (ResponseInterface $response) use (&$size): void {
                    if ($response->getStatusCode() === 200) {
                        $size = $response->getHeaderLine('Content-Length');

                        throw new RuntimeException('The storage provider ignored the range.');
                    }
                },
            ]]);
            $size = Str::afterLast((string) $first['ContentRange'], '/');
        } catch (S3Exception $e) {
            $size ?? throw $e;
        }

        throw_unless(ctype_digit($size), RuntimeException::class, 'The storage provider did not report the size of the backup file.');

        return (int) $size;
    }

    /**
     * Some bucket names become a part of the host, and only the host of the API URL was checked.
     */
    private function refuseOtherHost(RequestInterface $request): RequestInterface
    {
        if (isset($this->clientConfig['http']) && $request->getUri()->getHost() !== (new Uri($this->clientConfig['endpoint']))->getHost()) {
            throw AddressNotAllowed::because(__('This bucket name cannot be used with an API URL.'));
        }

        return $request;
    }

    private function throwIfNotAllowed(S3Exception $e): void
    {
        for ($previous = $e->getPrevious(); $previous !== null; $previous = $previous->getPrevious()) {
            if ($previous instanceof AddressNotAllowed) {
                throw $previous;
            }
        }
    }

    public function ssh(Server $server): Storage
    {
        return new S3Storage($server, $this->storageProvider);
    }
}
