<?php

namespace App\Support;

use Closure;

final class RepositoryFiles
{
    private const int MAX_BYTES = 1024 * 1024;

    /** @var array<string, ?string> */
    private array $contents = [];

    /**
     * @param  Closure(string): ?string  $read
     */
    public function __construct(private readonly Closure $read) {}

    public function has(string $path): bool
    {
        return $this->get($path) !== null;
    }

    public function get(string $path): ?string
    {
        if (! array_key_exists($path, $this->contents)) {
            $contents = ($this->read)($path);
            $this->contents[$path] = $contents !== null && strlen($contents) <= self::MAX_BYTES ? trim($contents) : null;
        }

        return $this->contents[$path];
    }

    public function tomlString(string $path, string $table, string $key): ?string
    {
        if (! preg_match('/^\h*'.preg_quote($key, '/').'\h*=\h*(["\'])([^"\'\r\n]*)\1\h*(?:#[^\r\n]*)?\r?$/m', $this->tomlTable($path, $table), $value)) {
            return null;
        }

        return $value[2];
    }

    public function tomlHasKey(string $path, string $table, string $key): bool
    {
        $key = '(["\']?)'.preg_quote($key, '/').'\1\h*';

        return preg_match('/^\h*'.$key.'[.=]/m', $this->tomlTable($path, $table)) === 1
            || preg_match('/^\h*\[\h*'.preg_quote($table, '/').'\h*\.\h*'.$key.'[.\]]/m', $this->toml($path)) === 1;
    }

    private function toml(string $path): string
    {
        return preg_replace(
            <<<'REGEX'
            /"""(?:\\.|(?!""").)*"""|'''.*?'''|(?:"(?:\\.|[^"\\\r\n])*"|'[^'\r\n]*'|#[^\r\n]*)(*SKIP)(*F)/s
            REGEX,
            '',
            $this->get($path) ?? '',
        ) ?? '';
    }

    private function tomlTable(string $path, string $table): string
    {
        preg_match('/^\h*\[\h*'.preg_quote($table, '/').'\h*\]\h*(?:#[^\r\n]*)?\r?$(.*?)(?=^\h*\[|\z)/ms', $this->toml($path), $section);

        return $section[1] ?? '';
    }

    /**
     * @return array<string, mixed>
     */
    public function json(string $path): array
    {
        $decoded = json_decode($this->get($path) ?? '', true);

        return is_array($decoded) ? $decoded : [];
    }
}
