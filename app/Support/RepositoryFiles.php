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
        if (! preg_match('/^\h*'.preg_quote($key, '/').'\h*=\h*(["\'])([^"\'\r\n]*)\1\h*(?:#[^\r\n]*)?\r?$/m', $this->tomlSection($path, $table), $value)) {
            return null;
        }

        return $value[2];
    }

    public function tomlDependencyVersion(string $path, string $dependency): ?string
    {
        $version = $this->tomlString($path, 'dependencies', $dependency)
            ?? $this->tomlString($path, 'dependencies.'.$dependency, 'version');
        if ($version !== null) {
            return $version !== '' ? $version : null;
        }

        if (! preg_match('/^\h*'.preg_quote($dependency, '/').'\h*=\h*\{([^\r\n{}]*)\}\h*(?:#[^\r\n]*)?\r?$/m', $this->tomlSection($path, 'dependencies'), $table)) {
            return null;
        }

        $string = '(?:"[^"\\\\\r\n]*"|\'[^\'\r\n]*\')';
        $value = '(?:'.$string.'|true|false|\[\h*(?:'.$string.'(?:\h*,\h*'.$string.')*\h*,?)?\h*\])';
        if (! preg_match('/\A\h*[\w-]+\h*=\h*'.$value.'(?:\h*,\h*[\w-]+\h*=\h*'.$value.')*\h*\z/', $table[1])
            || ! preg_match('/(?:\A|,)\h*version\h*=\h*(["\'])([^"\']+)\1(?:\h*,|\h*\z)/', $table[1], $match)) {
            return null;
        }

        return $match[2];
    }

    private function tomlSection(string $path, string $table): string
    {
        $contents = preg_replace(
            <<<'REGEX'
            /"""(?:\\.|(?!""").)*"""|'''.*?'''|(?:"(?:\\.|[^"\\\r\n])*"|'[^'\r\n]*'|#[^\r\n]*)(*SKIP)(*F)/s
            REGEX,
            '',
            $this->get($path) ?? '',
        ) ?? '';
        if (! preg_match('/^\h*\[\h*'.preg_quote($table, '/').'\h*\]\h*(?:#[^\r\n]*)?\r?$(.*?)(?=^\h*\[|\z)/ms', $contents, $section)) {
            return '';
        }

        return $section[1];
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
