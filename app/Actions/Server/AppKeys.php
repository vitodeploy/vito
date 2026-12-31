<?php

namespace App\Actions\Server;

use Dotenv\Dotenv;
use Dotenv\Exception\InvalidFileException;
use Illuminate\Encryption\Encrypter;
use Illuminate\Support\Facades\File;
use Illuminate\Validation\ValidationException;

/**
 * Keeps imported data readable on an instance with another APP_KEY. New data is encrypted with the key of the instance,
 * and the keys of the imported data stay accepted for decryption.
 */
class AppKeys
{
    /**
     * The name of the keys in a backup.
     */
    public const BACKUP_NAME = 'app-keys';

    /**
     * The imported keys are kept in the storage directory, because a Docker install keeps nothing else.
     */
    private const FILE = 'app/previous-app-keys';

    public function load(): void
    {
        if (! File::exists(storage_path(self::FILE))) {
            return;
        }

        @chmod(storage_path(self::FILE), 0600);

        config(['app.previous_keys' => $this->usable([
            ...config('app.previous_keys', []),
            ...explode("\n", File::get(storage_path(self::FILE))),
        ])]);
    }

    /**
     * @return array<int, string>
     */
    public function all(): array
    {
        return $this->usable([(string) config('app.key'), ...config('app.previous_keys', [])]);
    }

    /**
     * Exports before version 4.5.0 only have the keys in their `.env`.
     *
     * @return array<int, string>
     *
     * @throws ValidationException
     */
    public function fromBackup(string $directory): array
    {
        try {
            $environment = File::exists($directory.'/.env') ? Dotenv::parse(File::get($directory.'/.env')) : [];
        } catch (InvalidFileException) {
            throw ValidationException::withMessages(['backup_file' => 'The .env file in the backup is not valid.']);
        }

        $keys = File::exists($directory.'/'.self::BACKUP_NAME) ? explode("\n", File::get($directory.'/'.self::BACKUP_NAME)) : [];

        return $this->usable([
            (string) ($environment['APP_KEY'] ?? ''),
            ...explode(',', (string) ($environment['APP_PREVIOUS_KEYS'] ?? '')),
            ...$keys,
        ]);
    }

    /**
     * @param  array<int, string>  $keys
     */
    public function store(array $keys): void
    {
        File::put(storage_path(self::FILE), implode("\n", $keys));
        chmod(storage_path(self::FILE), 0600);
        $this->load();
    }

    /**
     * Drops what is not a key: one invalid previous key stops the encrypter of the whole application.
     *
     * @param  array<int, string>  $keys
     * @return array<int, string>
     */
    private function usable(array $keys): array
    {
        return array_values(array_unique(array_filter(
            array_map(trim(...), $keys),
            fn (string $key): bool => Encrypter::supported(
                str_starts_with($key, 'base64:') ? (string) base64_decode(substr($key, 7)) : $key,
                (string) config('app.cipher'),
            ),
        )));
    }
}
