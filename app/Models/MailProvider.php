<?php

namespace App\Models;

use App\MailProviders\MailProvider as MailProviderContract;
use App\MailProviders\Smtp;
use Database\Factories\MailProviderFactory;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Throwable;

/**
 * @property string $provider
 * @property ?array<string, mixed> $data
 * @property bool $is_active
 */
class MailProvider extends AbstractModel
{
    /** @use HasFactory<MailProviderFactory> */
    use HasFactory;

    private const array SECRET_TYPES = ['password', 'password-with-toggle'];

    protected $fillable = [
        'provider',
        'data',
        'is_active',
    ];

    protected $casts = [
        'data' => 'encrypted:json',
        'is_active' => 'boolean',
    ];

    public static function active(): ?self
    {
        return self::query()->where('is_active', true)->first();
    }

    public static function current(): self
    {
        $active = self::active();

        return $active?->hasProviderHandler() ? $active : new self(['provider' => Smtp::id(), 'data' => []]);
    }

    public static function isSecret(string $type): bool
    {
        return in_array($type, self::SECRET_TYPES, true);
    }

    public function provider(): MailProviderContract
    {
        $providerClass = $this->registration()['handler'] ?? null;

        /** @var MailProviderContract $provider */
        $provider = new $providerClass($this);

        return $provider;
    }

    public function hasProviderHandler(): bool
    {
        $providerClass = $this->registration()['handler'] ?? null;

        try {
            return is_string($providerClass) && is_a($providerClass, MailProviderContract::class, true);
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function fields(): array
    {
        return array_values(array_filter(
            $this->registration()['form'] ?? [],
            fn (array $field): bool => ! in_array($field['type'], ['alert', 'guide'], true),
        ));
    }

    /**
     * @return array<string, mixed>
     */
    public function publicData(): array
    {
        $names = array_column(
            array_filter($this->fields(), fn (array $field): bool => ! self::isSecret($field['type'])),
            'name',
        );

        return array_intersect_key($this->data ?? [], array_flip($names));
    }

    public function redact(string $message): string
    {
        try {
            $data = $this->getAttribute('data') ?? [];
        } catch (DecryptException) {
            return $message;
        }

        $secrets = [];
        foreach ($this->fields() as $field) {
            $value = $data[$field['name']] ?? null;

            if (self::isSecret($field['type']) && is_scalar($value) && (string) $value !== '') {
                $secrets[(string) $value] = '[redacted]';
            }
        }

        return strtr($message, $secrets);
    }

    /**
     * @return array{label?: string, handler?: string, form?: array<int, array<string, mixed>>}
     */
    private function registration(): array
    {
        return config('mail-provider.providers')[$this->provider] ?? [];
    }
}
