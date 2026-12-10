<?php

namespace App\Actions\Site;

use App\Exceptions\SSHConnectionError;
use App\Exceptions\SSHError;
use App\Models\Site;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\ValidationException;
use Throwable;

class UpdateVhostTemplate
{
    /**
     * @param  array<string, mixed>  $input
     */
    public function update(Site $site, array $input): void
    {
        $validated = validator($input, [
            'template' => ['required', 'string', 'max:65535'],
        ])->validate();

        $template = $this->matchesDefault($site, $validated['template']) ? null : $validated['template'];

        if ($template !== null) {
            try {
                $site->webserver()->generateVhost($site, $template);
            } catch (Throwable $e) {
                throw ValidationException::withMessages(['template' => 'The template could not be rendered: '.$e->getMessage()]);
            }
        }

        try {
            Cache::lock('site-vhost-template:'.$site->id, 600)->block(30, fn () => $this->apply($site, $template));
        } catch (LockTimeoutException) {
            throw ValidationException::withMessages(['template' => 'Another template update on this site is in progress. Please retry.']);
        }
    }

    /**
     * @throws ValidationException
     * @throws SSHError
     */
    private function apply(Site $site, ?string $template): void
    {
        $site->refresh();
        $previous = $site->vhost_template;
        $site->vhost_template = $template;
        $site->save();

        try {
            $site->webserver()->updateVHost($site);
        } catch (SSHError $e) {
            $site->vhost_template = $previous;
            $site->save();
            rescue(fn () => $site->webserver()->updateVHost($site));

            if ($e instanceof SSHConnectionError) {
                throw $e;
            }

            throw ValidationException::withMessages(['template' => 'The webserver rejected this template: '.($e->getLog()?->getContent(30) ?? $e->getMessage())]);
        }
    }

    private function matchesDefault(Site $site, string $template): bool
    {
        return rtrim($template) === rtrim($site->webserver()->configGenerator()->defaultTemplate());
    }
}
