<?php

namespace App\Actions\MailProvider;

use App\MailProviders\Smtp;
use App\Models\MailProvider;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Throwable;

class UpdateMailProvider
{
    public function __construct(private readonly FormatMailError $formatMailError) {}

    /**
     * @param  array<string, mixed>  $input
     * @return ?array{message: string, exception: class-string, trace: string}
     *
     * @throws ValidationException
     */
    public function update(string $provider, array $input): ?array
    {
        $mailProvider = MailProvider::query()->firstOrNew(['provider' => $provider], ['data' => []]);

        if ($provider === Smtp::id() || ! $mailProvider->hasProviderHandler()) {
            throw ValidationException::withMessages(['provider' => __('This mail provider cannot be configured.')]);
        }

        try {
            $data = $this->mergeData($mailProvider, $input);
            $mailProvider->data = $data;
            Validator::make($data, $mailProvider->provider()->validationRules($data))->validate();
        } catch (ValidationException $e) {
            throw $e;
        } catch (Throwable $e) {
            return $this->formatMailError->handle($e, $mailProvider);
        }

        $mailProvider->save();

        if ($mailProvider->refresh()->is_active) {
            Artisan::call('queue:restart');
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    private function mergeData(MailProvider $mailProvider, array $input): array
    {
        $stored = $mailProvider->data ?? [];
        $data = [];

        foreach ($mailProvider->fields() as $field) {
            $name = $field['name'];
            $value = $input[$name] ?? null;
            $data[$name] = MailProvider::isSecret($field['type']) && blank($value) ? $stored[$name] ?? null : $value;
        }

        return $data;
    }
}
