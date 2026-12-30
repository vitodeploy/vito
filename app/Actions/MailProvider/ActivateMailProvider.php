<?php

namespace App\Actions\MailProvider;

use App\MailProviders\Smtp;
use App\Models\MailProvider;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Throwable;

class ActivateMailProvider
{
    public function __construct(private readonly FormatMailError $formatMailError) {}

    /**
     * @return ?array{message: string, exception: class-string, trace: string}
     *
     * @throws ValidationException
     */
    public function activate(string $provider): ?array
    {
        if ($provider === Smtp::id()) {
            MailProvider::query()->where('is_active', true)->update(['is_active' => false]);
            Artisan::call('queue:restart');

            return null;
        }

        $mailProvider = MailProvider::query()->firstOrNew(['provider' => $provider], ['data' => []]);

        if (! $mailProvider->hasProviderHandler()) {
            throw ValidationException::withMessages(['provider' => __('This mail provider does not exist.')]);
        }

        try {
            $configured = $this->isConfigured($mailProvider);
        } catch (ValidationException $e) {
            throw $e;
        } catch (Throwable $e) {
            return $this->formatMailError->handle($e, $mailProvider);
        }

        if (! $configured) {
            throw ValidationException::withMessages(['provider' => __('Configure this mail provider before activating it.')]);
        }

        DB::transaction(function () use ($mailProvider): void {
            MailProvider::query()
                ->where('provider', '!=', $mailProvider->provider)
                ->where('is_active', true)
                ->update(['is_active' => false]);
            $mailProvider->is_active = true;
            $mailProvider->save();
        });

        Artisan::call('queue:restart');

        return null;
    }

    public function isConfigured(MailProvider $provider): bool
    {
        $data = $provider->data ?? [];

        return Validator::make($data, $provider->provider()->validationRules($data))->passes();
    }
}
