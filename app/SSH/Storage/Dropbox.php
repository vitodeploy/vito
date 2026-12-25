<?php

namespace App\SSH\Storage;

use App\Exceptions\SSHCommandError;
use App\Exceptions\SSHError;
use App\StorageProviders\Dropbox as DropboxProvider;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use RuntimeException;

class Dropbox extends AbstractStorage
{
    private function accessToken(): string
    {
        $provider = $this->storageProvider->provider();

        if (! $provider instanceof DropboxProvider) {
            throw new RuntimeException('Storage provider is not Dropbox.');
        }

        return $provider->accessToken();
    }

    /**
     * @throws SSHError
     */
    public function upload(string $src, string $dest): array
    {
        $upload = $this->server->ssh()->exec(
            view('ssh.storage.dropbox.upload', [
                'src' => $src,
                'dest' => $dest,
                'token' => $this->accessToken(),
            ]),
            'upload-to-dropbox'
        );

        $data = $this->decode($upload);

        if (! isset($data['id']) || (int) ($data['size'] ?? 0) === 0) {
            Log::error('Failed to upload to Dropbox', ['output' => $upload]);
            throw new SSHCommandError('Failed to upload to Dropbox');
        }

        return [
            'size' => $data['size'],
        ];
    }

    /**
     * @throws SSHError
     */
    public function download(string $src, string $dest): void
    {
        $this->server->ssh()->exec(
            view('ssh.storage.dropbox.download', [
                'src' => $src,
                'dest' => $dest,
                'token' => $this->accessToken(),
            ]),
            'download-from-dropbox'
        );
    }

    /**
     * @throws SSHError
     */
    public function delete(string $src): void
    {
        $output = $this->server->ssh()->exec(
            view('ssh.storage.dropbox.delete-file', [
                'src' => $src,
                'token' => $this->accessToken(),
            ]),
            'delete-from-dropbox'
        );

        $data = $this->decode($output);

        if (! isset($data['metadata']) && ! str_starts_with($data['error_summary'] ?? '', 'path_lookup/not_found')) {
            Log::error('Failed to delete from Dropbox', ['output' => $output]);
            throw new SSHCommandError('Failed to delete from Dropbox');
        }
    }

    /**
     * Finds the reply of Dropbox between its two markers, because the shell of
     * the server may print more.
     *
     * @return array<string, mixed>
     */
    private function decode(string $output): array
    {
        $reply = Str::beforeLast(Str::after($output, 'dropbox-reply:'), 'dropbox-reply-end');

        return json_decode(Str::match('/\{.*\}/s', $reply), true) ?? [];
    }
}
