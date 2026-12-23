<?php

namespace App\SSH\Storage;

use App\Exceptions\SSHError;

class SFTP extends AbstractStorage
{
    /**
     * @throws SSHError
     */
    public function upload(string $src, string $dest): array
    {
        $this->server->ssh()->exec(
            view('ssh.storage.sftp.upload', $this->data($dest, ['src' => $src])),
            'upload-to-sftp'
        );

        return [
            'size' => null,
        ];
    }

    /**
     * @throws SSHError
     */
    public function download(string $src, string $dest): void
    {
        $this->server->ssh()->exec(
            view('ssh.storage.sftp.download', $this->data($src, ['dest' => $dest])),
            'download-from-sftp'
        );
    }

    /**
     * @throws SSHError
     */
    public function delete(string $src): void
    {
        try {
            $this->server->ssh()->exec(
                view('ssh.storage.sftp.delete-file', $this->data('', ['src' => $src])),
                'delete-from-sftp'
            );
        } catch (SSHError $e) {
            throw $this->deletionError($e, view('ssh.storage.sftp.check-file', $this->data($src, [])));
        }
    }

    /**
     * @param  array<string, string>  $data
     * @return array<string, string>
     */
    private function data(string $remotePath, array $data): array
    {
        $credentials = $this->storageProvider->credentials;

        return [
            ...$data,
            'url' => $this->url('sftp', $remotePath),
            'auth' => $credentials['username'].':'.$credentials['password'],
        ];
    }
}
