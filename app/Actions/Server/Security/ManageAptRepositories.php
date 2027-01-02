<?php

namespace App\Actions\Server\Security;

use App\Enums\SecurityControlStatus;
use App\Enums\ServerStatus;
use App\Exceptions\SSHCommandError;
use App\Jobs\Server\CheckForUpdatesJob;
use App\Jobs\Server\Security\ManageAptRepositoriesJob;
use App\Models\Server;
use App\SSH\OS\AptRepositories;
use App\SSH\OS\AptSources;
use Closure;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * @phpstan-import-type AptSource from AptSources
 */
class ManageAptRepositories
{
    private const STALE = 'The repositories have changed. Refresh the page and try again.';

    private const URI = '/\Ahttps?:\/\/[A-Za-z0-9.-]+(:\d{1,5})?(\/[A-Za-z0-9._~%+\/-]*)?\z/';

    /**
     * @return array<string, mixed>
     */
    public function state(Server $server): array
    {
        $stored = $server->feature_data['apt_repositories'] ?? [];
        $status = SecurityControlStatus::tryFrom((string) ($stored['status'] ?? '')) ?? SecurityControlStatus::DISABLED;

        $keys = $stored['keys'] ?? [];

        return [
            'repositories' => array_map(fn (array $repository): array => [
                ...$repository,
                'key_error' => $repository['key_error'] ?? null,
                ...AptSources::describe($repository, $keys, $server->os, $stored['codename'] ?? null),
                'installed_packages' => AptRepositories::installedPackages($repository, $stored['package_counts'] ?? null),
            ], $stored['repositories'] ?? []),
            'status' => $status->getText(),
            'status_color' => $status->getColor(),
            'updating' => $this->running($stored),
            'error' => $stored['error'] ?? null,
            'general_errors' => $stored['general_errors'] ?? [],
            'checked_at' => $stored['checked_at'] ?? null,
            'health_checked' => (bool) ($stored['health_checked'] ?? false),
            'files' => $stored['files'] ?? [],
            'ppa_supported' => ! $server->os->isDebian(),
            'migration' => $stored['migration'] ?? null,
        ];
    }

    /**
     * @return list<array{label: string, uri: string, status: string, days: ?int, expires_at: ?string}>
     */
    public function keyWarnings(Server $server): array
    {
        $stored = $server->feature_data['apt_repositories'] ?? [];

        return collect($stored['repositories'] ?? [])
            ->where('enabled', true)
            ->map(fn (array $repository): array => [$repository, AptSources::describe($repository, $stored['keys'] ?? [], $server->os, $stored['codename'] ?? null)])
            ->filter(fn (array $pair): bool => $pair[1]['managed'] !== null && in_array($pair[1]['key']['status'], ['expired', 'expiring'], true))
            ->map(fn (array $pair): array => [
                'label' => AptSources::SOURCES[$pair[1]['managed']]['label'],
                'uri' => $pair[0]['uris'][0],
                'status' => $pair[1]['key']['status'],
                'days' => $pair[1]['key']['days'],
                'expires_at' => $pair[1]['key']['expires_at'],
            ])
            ->unique(fn (array $warning): string => $warning['label'].'|'.$warning['uri'])
            ->values()
            ->all();
    }

    /**
     * @return list<string>
     */
    public function errors(Server $server): array
    {
        $stored = $server->feature_data['apt_repositories'] ?? [];

        return collect($stored['repositories'] ?? [])
            ->where('enabled', true)
            ->flatMap(fn (array $repository): array => array_map(fn (string $error): string => "{$repository['uris'][0]}: {$error}", $repository['errors']))
            ->merge(array_filter($stored['general_errors'] ?? [], fn (string $line): bool => preg_match('/^(E|Error): |^(W|Warning): .*(Failed to fetch|GPG error|signature verification|is not signed)/', $line) === 1))
            ->unique()
            ->values()
            ->all();
    }

    /**
     * @param  array<string, mixed>  $input
     *
     * @throws ValidationException
     */
    public function toggle(Server $server, array $input): void
    {
        $this->begin($server, 'toggle', function (array $stored) use ($input): array {
            $repository = $this->identify($stored, $input, ['enabled' => ['required', 'boolean']]);

            if ($repository['enabled'] === (bool) $input['enabled']) {
                throw ValidationException::withMessages(['enabled' => $repository['enabled'] ? 'The repository is already enabled.' : 'The repository is already disabled.']);
            }

            return [
                'repository' => $repository,
                'hash' => $stored['files'][$repository['file']],
                'enabled' => (bool) $input['enabled'],
            ];
        });
    }

    /**
     * @param  array<string, mixed>  $input
     *
     * @throws ValidationException
     */
    public function add(Server $server, array $input): void
    {
        $ppa = ($input['type'] ?? null) === 'ppa';

        $this->begin($server, $ppa ? 'addPpa' : 'add', fn (array $stored): array => $ppa
            ? $this->validatePpa($server, $input)
            : $this->validateRepository($stored, $input));
    }

    /**
     * @param  array<string, mixed>  $input
     *
     * @throws ValidationException
     */
    public function remove(Server $server, array $input): void
    {
        $this->begin($server, 'remove', function (array $stored) use ($input): array {
            $repository = $this->identify($stored, $input);

            return [
                'repository' => $repository,
                'hash' => $stored['files'][$repository['file']],
            ];
        });
    }

    /**
     * @param  array<string, mixed>  $input
     *
     * @throws ValidationException
     */
    public function refreshKey(Server $server, array $input): void
    {
        $this->begin($server, 'refreshKey', function (array $stored) use ($server, $input): array {
            $repository = $this->identify($stored, $input);
            $description = AptSources::describe($repository, $stored['keys'] ?? [], $server->os, $stored['codename'] ?? null);

            if (! $description['refreshable'] || $description['managed'] === null) {
                throw ValidationException::withMessages(['repository' => 'Only keys of sources Vito manages can be refreshed.']);
            }

            return ['source' => AptSources::current($description['managed'], $repository)];
        });
    }

    /**
     * @param  array<string, mixed>  $input
     *
     * @throws ValidationException
     */
    public function checkMigration(Server $server, array $input): void
    {
        $this->begin($server, 'checkMigration', function (array $stored) use ($server, $input): array {
            $repository = $this->identify($stored, $input);
            $target = $this->migrationTarget($server, $stored, $repository);

            return [
                'repository' => $repository,
                'hash' => $stored['files'][$repository['file']],
                'target' => $target,
                'target_hash' => $stored['files'][$target['file']] ?? null,
            ];
        });
    }

    /**
     * @param  array<string, mixed>  $input
     *
     * @throws ValidationException
     */
    public function migrate(Server $server, array $input): void
    {
        $this->begin($server, 'migrate', function (array $stored) use ($server, $input): array {
            $repository = $this->identify($stored, $input);
            $migration = $stored['migration'] ?? null;

            if (
                ! is_array($migration)
                || ($migration['result'] ?? null) !== 'ready'
                || collect(['file', 'line', 'uri', 'hash'])->contains(fn (string $key): bool => ($migration[$key] ?? null) !== ($key === 'line' ? (int) $input['line'] : $input[$key]))
            ) {
                throw ValidationException::withMessages(['repository' => 'Run the check again.']);
            }

            $target = $this->migrationTarget($server, $stored, $repository);

            if (! array_key_exists('target_hash', $migration) || ! is_array($migration['target'] ?? null) || Arr::sortRecursive($migration['target']) !== Arr::sortRecursive($target)) {
                throw ValidationException::withMessages(['repository' => 'Run the check again.']);
            }

            return [
                'repository' => $repository,
                'hash' => $stored['files'][$repository['file']],
                'target' => $target,
                'target_hash' => $migration['target_hash'],
                'packages' => $migration['packages'] ?? [],
            ];
        });
    }

    /**
     * @throws ValidationException
     */
    public function dismissMigration(Server $server): void
    {
        try {
            $restored = $server->withPackageUpdatesLock(function () use ($server): bool {
                $stored = $server->feature_data['apt_repositories'] ?? [];

                if ($this->running($stored)) {
                    throw ValidationException::withMessages(['repository' => 'A repository operation is already running. Try again when it finishes.']);
                }

                $restored = ($stored['migration']['outcome'] ?? null) === 'restore_failed';
                unset($stored['migration']);
                $server->jsonUpdate('feature_data', 'apt_repositories', $restored ? [...$stored, 'status' => SecurityControlStatus::READY->value, 'error' => null] : $stored);

                return $restored;
            });
        } catch (LockTimeoutException) {
            throw ValidationException::withMessages(['repository' => 'Repositories are being refreshed. Try again in a moment.']);
        }

        if ($restored) {
            CheckForUpdatesJob::dispatch($server)->onQueue('ssh');
        }
    }

    /**
     * @param  array<string, mixed>  $stored
     * @param  array<string, mixed>  $repository
     * @return AptSource
     *
     * @throws ValidationException
     */
    private function migrationTarget(Server $server, array $stored, array $repository): array
    {
        $keys = $stored['keys'] ?? [];
        $description = AptSources::describe($repository, $keys, $server->os, $stored['codename'] ?? null);

        if ($description['managed'] === null || $description['outdated'] === []) {
            throw ValidationException::withMessages(['repository' => 'This source is already up to date.']);
        }

        if ($repository['format'] === 'sources' && ! isset($repository['uri_count'])) {
            throw ValidationException::withMessages(['repository' => 'The repository list is out of date. Run Check for updates, then try again.']);
        }

        if (($repository['uri_count'] ?? count($repository['uris'] ?? [])) > 1) {
            throw ValidationException::withMessages(['repository' => 'This entry lists more than one address. Split it into one entry per address, then update the source.']);
        }

        $entry = AptSources::SOURCES[$description['managed']];
        $id = AptSources::target($entry['service']);
        $rekey = $id === $description['managed'] && AptSources::drift($id, $repository, $server->os, $stored['codename'] ?? null) === [];

        if (! $rekey && in_array('deb-src', $repository['types'] ?? [], true)) {
            throw ValidationException::withMessages(['repository' => 'This entry also provides source packages (deb-src), which Vito would remove. Move deb-src to its own entry, then update the source.']);
        }

        $target = match (true) {
            $rekey => $this->rekeyTarget($stored, $id, $repository),
            $id === $description['managed'] => $this->render($server, $id, $repository, $stored['codename'] ?? null),
            default => AptSources::render($id, $server->os, null, $stored['codename'] ?? null),
        };
        $uri = AptRepositories::normalizeUri($target['uri']);

        $present = collect($stored['repositories'] ?? [])->contains(function (array $row) use ($keys, $server, $stored, $id, $uri, $target, $rekey, $repository): bool {
            $current = AptSources::describe($row, $keys, $server->os, $stored['codename'] ?? null);

            return $row['enabled']
                && in_array('deb', $row['types'], true)
                && $current['managed'] === $id
                && $current['outdated'] === []
                && in_array($target['suite'], $row['suites'], true)
                && (! $rekey || array_diff($repository['components'], $row['components']) === [])
                && collect($row['uris'])->contains(fn (string $rowUri): bool => AptRepositories::normalizeUri($rowUri) === $uri);
        });

        if ($present) {
            throw ValidationException::withMessages(['repository' => "This server already uses {$target['uri']}; remove the {$repository['uris'][0]} entry instead."]);
        }

        return $target;
    }

    /**
     * @param  array<string, mixed>  $stored
     * @param  array<string, mixed>  $repository
     * @return AptSource
     *
     * @throws ValidationException
     */
    private function rekeyTarget(array $stored, string $id, array $repository): array
    {
        $rekey = [];

        foreach ($this->sharing($stored, $repository['uris'][0], $repository['suites']) as $row) {
            $file = $row['file'];

            if (($row['uri_count'] ?? count($row['uris'])) > 1) {
                throw ValidationException::withMessages(['repository' => "Another entry for this address, in {$file}, lists more than one address. Split it into one entry per address, then update the source."]);
            }

            if (in_array($file, $stored['truncated'] ?? [], true)) {
                throw ValidationException::withMessages(['repository' => "{$file} also lists this address and is too large for Vito to read in full, so Vito does not change it. Edit it on the server instead."]);
            }

            $lines = "{$row['line']}:{$row['end_line']}";
            $rekey[$file] = [
                'file' => $file,
                'hash' => $stored['files'][$file],
                'lines' => isset($rekey[$file]) ? "{$rekey[$file]['lines']} {$lines}" : $lines,
            ];
        }

        return [...AptSources::current($id, $repository), 'rekey' => array_values($rekey)];
    }

    /**
     * @param  array<string, mixed>  $repository
     * @return AptSource
     *
     * @throws ValidationException
     */
    private function render(Server $server, string $id, array $repository, ?string $codename): array
    {
        $entry = AptSources::SOURCES[$id];
        $version = null;

        if (str_contains($entry['uri'].$entry['components'], '{version}')) {
            $version = AptSources::version($id, $repository, $server->os);
            if ($version === null) {
                throw ValidationException::withMessages(['repository' => "Vito can't tell which version this source is for."]);
            }
        }

        try {
            return AptSources::render($id, $server->os, $version, $codename);
        } catch (SSHCommandError $e) {
            throw ValidationException::withMessages(['repository' => $e->getMessage()]);
        }
    }

    /**
     * @param  Closure(array<string, mixed>): array<string, mixed>  $payload
     *
     * @throws ValidationException
     */
    private function begin(Server $server, string $operation, Closure $payload): void
    {
        try {
            $reservation = $server->withPackageUpdatesLock(function () use ($server, $payload): array {
                $stored = $server->feature_data['apt_repositories'] ?? [];

                if ($server->status === ServerStatus::UPDATING) {
                    throw ValidationException::withMessages(['repository' => 'Updates are being applied. Try again once the update run finishes.']);
                }

                if ($this->running($stored)) {
                    throw ValidationException::withMessages(['repository' => 'A repository operation is already running. Try again when it finishes.']);
                }

                if (($stored['migration']['outcome'] ?? null) === 'restore_failed') {
                    throw ValidationException::withMessages(['repository' => 'Restore the files from the backup, then dismiss the failed update before changing repositories.']);
                }

                $data = $payload($stored);
                $startedAt = now()->toIso8601String();

                $server->jsonUpdate('feature_data', 'apt_repositories', [
                    ...$stored,
                    'status' => SecurityControlStatus::UPDATING->value,
                    'started_at' => $startedAt,
                    'error' => null,
                    'keep_error' => false,
                ]);

                return [$data, $stored, $startedAt];
            });
        } catch (LockTimeoutException) {
            throw ValidationException::withMessages(['repository' => 'Repositories are being refreshed. Try again in a moment.']);
        }

        [$data, $previous, $startedAt] = $reservation;

        try {
            dispatch(new ManageAptRepositoriesJob($server, $operation, $data))->onQueue('ssh');
        } catch (Throwable $e) {
            rescue(fn () => $server->withPackageUpdatesLock(function () use ($server, $previous, $startedAt): void {
                $stored = $server->feature_data['apt_repositories'] ?? [];
                if (($stored['status'] ?? null) === SecurityControlStatus::UPDATING->value && ($stored['started_at'] ?? null) === $startedAt) {
                    $server->jsonUpdate('feature_data', 'apt_repositories', [
                        ...$stored,
                        'status' => $previous['status'] ?? SecurityControlStatus::READY->value,
                        'started_at' => $previous['started_at'] ?? null,
                        'error' => $previous['error'] ?? null,
                    ]);
                }
            }));

            throw $e;
        }
    }

    /**
     * @param  array<string, mixed>  $stored
     */
    private function running(array $stored): bool
    {
        return ($stored['status'] ?? null) === SecurityControlStatus::UPDATING->value
            && is_string($stored['started_at'] ?? null)
            && Carbon::parse($stored['started_at'])->gt(now()->subMinutes(70));
    }

    /**
     * @param  array<string, mixed>  $stored
     * @param  array<string, mixed>  $input
     * @param  array<string, mixed>  $rules
     * @return array<string, mixed>
     *
     * @throws ValidationException
     */
    private function identify(array $stored, array $input, array $rules = []): array
    {
        Validator::make($input, [
            'file' => ['bail', 'required', 'string', 'regex:'.AptRepositories::FILE_PATH],
            'line' => ['bail', 'required', 'integer', 'min:1'],
            'hash' => ['bail', 'required', 'string', 'regex:'.AptRepositories::HASH],
            'uri' => ['bail', 'required', 'string'],
            ...$rules,
        ])->validate();

        $repository = collect($stored['repositories'] ?? [])->first(
            fn (array $repository): bool => $repository['file'] === $input['file']
                && $repository['line'] === (int) $input['line']
                && in_array($input['uri'], $repository['uris'], true)
        );

        if (($stored['files'][$input['file']] ?? null) !== $input['hash'] || $repository === null) {
            throw ValidationException::withMessages(['repository' => self::STALE]);
        }

        if (in_array($input['file'], $stored['truncated'] ?? [], true)) {
            throw ValidationException::withMessages(['repository' => "{$input['file']} is too large for Vito to read in full, so Vito does not change it. Edit it on the server instead."]);
        }

        return $repository;
    }

    /**
     * @param  array<string, mixed>  $stored
     * @param  array<string, mixed>  $input
     * @return array{name: string, content: string, key_url: ?string}
     *
     * @throws ValidationException
     */
    private function validateRepository(array $stored, array $input): array
    {
        $suites = $input['suites'] ?? null;
        $flat = is_array($suites) && collect($suites)->contains(fn (mixed $suite): bool => is_string($suite) && str_ends_with($suite, '/'));

        Validator::make($input, [
            'type' => ['required', Rule::in(['repository', 'ppa'])],
            'name' => [
                'bail',
                'required',
                'string',
                'regex:'.AptRepositories::NAME,
                function (string $attribute, mixed $value, Closure $fail) use ($stored): void {
                    if (isset($stored['files']["/etc/apt/sources.list.d/vito-{$value}.sources"])) {
                        $fail('A repository with this name already exists.');
                    }
                },
            ],
            'uri' => [
                'bail',
                'required',
                'string',
                'max:255',
                'regex:'.self::URI,
                function (string $attribute, mixed $value, Closure $fail) use ($stored, $suites): void {
                    if ($this->duplicate($stored, $value, is_array($suites) ? array_values(array_filter($suites, is_string(...))) : [])) {
                        $fail('This repository is already configured on the server.');
                    }
                },
            ],
            'suites' => ['required', 'array', 'min:1', $flat ? 'max:1' : 'max:10'],
            'suites.*' => ['string', 'regex:/\A[A-Za-z0-9.][A-Za-z0-9._~+\/-]{0,63}\z/'],
            'components' => $flat ? ['prohibited'] : ['required', 'array', 'max:10'],
            'components.*' => ['string', 'regex:/\A[A-Za-z0-9][A-Za-z0-9._+-]{0,63}\z/'],
            'architectures' => ['nullable', 'array', 'max:8'],
            'architectures.*' => ['string', 'regex:/\A[a-z0-9][a-z0-9-]{0,15}\z/'],
            'key_url' => ['nullable', 'string', 'max:255', 'url', 'starts_with:https://', 'regex:'.self::URI],
        ])->validate();

        $name = $input['name'];
        $keyUrl = is_string($input['key_url'] ?? null) && $input['key_url'] !== '' ? $input['key_url'] : null;
        $lines = [
            'Types: deb',
            'URIs: '.$input['uri'],
            'Suites: '.implode(' ', $suites),
            ...($input['components'] ?? []) !== [] ? ['Components: '.implode(' ', $input['components'])] : [],
            ...($input['architectures'] ?? []) !== [] ? ['Architectures: '.implode(' ', $input['architectures'])] : [],
            ...$keyUrl !== null ? ["Signed-By: /etc/apt/keyrings/vito-{$name}.gpg"] : [],
        ];

        return [
            'name' => $name,
            'content' => implode("\n", $lines),
            'key_url' => $keyUrl,
        ];
    }

    /**
     * @param  array<string, mixed>  $stored
     * @param  list<string>  $suites
     */
    private function duplicate(array $stored, string $uri, array $suites): bool
    {
        return $this->sharing($stored, $uri, $suites) !== [];
    }

    /**
     * @param  array<string, mixed>  $stored
     * @param  list<string>  $suites
     * @return list<array<string, mixed>>
     */
    private function sharing(array $stored, string $uri, array $suites): array
    {
        $uri = AptRepositories::normalizeUri($uri);

        return array_values(array_filter(
            $stored['repositories'] ?? [],
            fn (array $repository): bool => array_intersect($repository['suites'], $suites) !== []
                && collect($repository['uris'])->contains(fn (string $existing): bool => AptRepositories::normalizeUri($existing) === $uri)
        ));
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array{ppa: string}
     *
     * @throws ValidationException
     */
    private function validatePpa(Server $server, array $input): array
    {
        Validator::make($input, [
            'ppa' => [
                'bail',
                'required',
                'string',
                'regex:'.AptRepositories::PPA,
                function (string $attribute, mixed $value, Closure $fail) use ($server): void {
                    if ($server->os->isDebian()) {
                        $fail('PPAs are only available on Ubuntu servers.');
                    }
                },
            ],
        ])->validate();

        return ['ppa' => $input['ppa']];
    }
}
