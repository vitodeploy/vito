<?php

namespace App\Traits;

use App\DTOs\DynamicField;
use App\DTOs\DynamicForm;
use App\Models\Environment;
use Closure;

trait HasLaravelAppKey
{
    public function creationForm(): DynamicForm
    {
        return DynamicForm::make([
            DynamicField::make('app_key')
                ->passwordWithToggle()
                ->label('APP_KEY')
                ->description("Leave empty to generate one. Moving an existing app? Paste its key, or it can't read data encrypted with the old one."),
        ]);
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function creationRules(): array
    {
        return ['app_key' => ['nullable', 'string', function (string $attribute, mixed $value, Closure $fail): void {
            $key = is_string($value) && str_starts_with($value, 'base64:') ? base64_decode(substr($value, 7), true) : $value;
            if (! is_string($key) || ! in_array(strlen($key), $this->appKeyLengths(), true) || (is_string($value) && preg_match('/[^\x21-\x7e]/', $value))) {
                $fail('Enter a valid key of '.implode(' or ', $this->appKeyLengths()).' bytes, as plain text or as base64: followed by its base64 form.');
            }
        }]];
    }

    /**
     * @return list<int>
     */
    protected function appKeyLengths(): array
    {
        return [16, 32];
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, array{value: string, is_secret: bool}>
     */
    public function defaultVariables(Environment $environment, array $input): array
    {
        return [
            'APP_KEY' => ['value' => ($input['app_key'] ?? null) ?: 'base64:'.base64_encode(random_bytes(32)), 'is_secret' => true],
            'APP_ENV' => ['value' => $environment->slug, 'is_secret' => false],
            'APP_DEBUG' => ['value' => 'false', 'is_secret' => false],
        ];
    }
}
