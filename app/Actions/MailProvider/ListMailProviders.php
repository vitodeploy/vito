<?php

namespace App\Actions\MailProvider;

use App\Models\MailProvider;
use Throwable;

class ListMailProviders
{
    public function __construct(
        private readonly ActivateMailProvider $activateMailProvider,
        private readonly FormatMailError $formatMailError,
    ) {}

    /**
     * @return array<int, array{id: string, label: string, form: array<int, array<string, mixed>>, configured: bool, data: array<string, mixed>, error: ?array{message: string, exception: class-string, trace: string}}>
     */
    public function handle(): array
    {
        $stored = MailProvider::query()->get()->keyBy('provider');
        $providers = [];

        foreach (config('mail-provider.providers') as $id => $registration) {
            $id = (string) $id;
            $provider = $stored->get($id) ?? new MailProvider(['provider' => $id, 'data' => []]);
            $configured = false;
            $data = [];
            $error = null;

            try {
                $configured = $this->activateMailProvider->isConfigured($provider);
                $data = $provider->publicData();
            } catch (Throwable $e) {
                $configured = false;
                $error = $this->formatMailError->handle($e, $provider);
            }

            $providers[] = [
                'id' => $id,
                'label' => $registration['label'],
                'form' => $registration['form'],
                'configured' => $configured,
                'data' => $data,
                'error' => $error,
            ];
        }

        return $providers;
    }
}
