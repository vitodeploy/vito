<?php

namespace App\Actions\SourceControl;

use App\Models\SourceControl;
use App\Models\User;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class ConnectSourceControl
{
    /**
     * @param  array<string, mixed>  $input
     *
     * @throws ValidationException
     */
    public function connect(User $user, array $input, ?int $projectId): SourceControl
    {
        $this->validate($input);

        $sourceControl = new SourceControl([
            'provider' => $input['provider'],
            'profile' => $input['name'],
            'url' => isset($input['url']) && $input['url'] ? $input['url'] : null,
            'project_id' => $projectId,
            'user_id' => $user->id,
        ]);

        $sourceControl->provider_data = $sourceControl->provider()->createData($input);

        try {
            if (! $sourceControl->provider()->connect()) {
                throw ValidationException::withMessages([
                    'provider' => __('Cannot connect to :provider or invalid credentials!', ['provider' => $sourceControl->provider]),
                ]);
            }
        } catch (\Exception $e) {
            if ($e instanceof ValidationException) {
                throw $e;
            }

            Log::error('Failed to connect the source control', ['provider' => $sourceControl->provider, 'error' => $e->getMessage()]);

            throw ValidationException::withMessages([
                'provider' => __('Cannot connect to :provider or invalid credentials!', ['provider' => $sourceControl->provider]),
            ]);
        }

        $sourceControl->save();

        return $sourceControl;
    }

    private function validate(array $input): void
    {
        $connectableProviders = collect(config('source-control.providers'))
            ->filter(fn (array $config): bool => (bool) ($config['connectable'] ?? true))
            ->keys()
            ->all();

        $rules = [
            'name' => [
                'required',
            ],
            'provider' => [
                'required',
                Rule::in($connectableProviders),
            ],
        ];

        Validator::make($input, array_merge($rules, $this->providerRules($input)))->validate();
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, array<string>>
     *
     * @throws ValidationException
     */
    private function providerRules(array $input): array
    {
        if (! isset($input['provider'])) {
            return [];
        }

        $sourceControl = new SourceControl([
            'provider' => $input['provider'],
        ]);

        return $sourceControl->provider()->createRules($input);
    }
}
