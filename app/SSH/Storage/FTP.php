<?php

namespace App\SSH\Storage;

use App\Exceptions\SSHError;

class FTP extends AbstractStorage
{
    /**
     * @throws SSHError
     */
    public function upload(string $src, string $dest): array
    {
        $this->server->ssh()->exec(
            view('ssh.storage.ftp.upload', $this->data($dest, ['src' => $src])),
            'upload-to-ftp'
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
            view('ssh.storage.ftp.download', $this->data($src, ['dest' => $dest])),
            'download-from-ftp'
        );
    }

    /**
     * @throws SSHError
     */
    public function delete(string $src): void
    {
        try {
            $this->server->ssh()->exec(
                view('ssh.storage.ftp.delete-file', $this->data('', ['src' => $src])),
                'delete-from-ftp'
            );
        } catch (SSHError $e) {
            throw $this->deletionError($e, view('ssh.storage.ftp.check-file', $this->data($src, ['folders' => $this->folders($src)])));
        }
    }

    /**
     * The folder of the file and all folders above it, each with the name to
     * look for in it. An FTP server answers the same for a folder that doesn't
     * exist and one that it doesn't open, but the folder above tells them apart.
     *
     * @return array<int, array{string, string}>
     */
    private function folders(string $path): array
    {
        $parts = explode('/', $path);
        $folders = [];

        while (($name = (string) array_pop($parts)) !== '') {
            $folders[] = [rawurldecode($name), $this->url('ftp', $parts === [] ? '' : implode('/', $parts).'/')];
        }

        return $folders;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function data(string $remotePath, array $data): array
    {
        $credentials = $this->storageProvider->credentials;

        return [
            ...$data,
            'url' => $this->url('ftp', $remotePath),
            'auth' => $credentials['username'].':'.$credentials['password'],
            'flags' => ($credentials['ssl'] ? '--ssl-reqd ' : '').($credentials['passive'] ? '' : '--ftp-port - '),
        ];
    }
}
