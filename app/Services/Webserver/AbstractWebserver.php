<?php

namespace App\Services\Webserver;

use App\Actions\Webserver\AbstractGenerateConfig;
use App\Enums\LoadBalancerMethod;
use App\Enums\SslMethod;
use App\Exceptions\SSHError;
use App\Exceptions\SSLCreationException;
use App\Models\Site;
use App\Models\Ssl;
use App\Services\AbstractService;
use Closure;
use Illuminate\Contracts\View\View;
use Illuminate\Validation\ValidationException;

abstract class AbstractWebserver extends AbstractService implements Webserver
{
    public static function type(): string
    {
        return 'webserver';
    }

    public function creationRules(array $input): array
    {
        return [
            'name' => [
                'required',
                function (string $attribute, mixed $value, Closure $fail): void {
                    $webserverExists = $this->service->server->webserver();
                    if ($webserverExists) {
                        $fail('You already have a webserver service on the server.');
                    }
                },
            ],
        ];
    }

    public function deletionRules(): array
    {
        return [
            'service' => [
                function (string $attribute, mixed $value, Closure $fail): void {
                    $hasSite = $this->service->server->sites()
                        ->exists();
                    if ($hasSite) {
                        $fail('Cannot uninstall webserver while you have websites using it.');
                    }
                    if ($this->service->server->componentsUsing($this->service)->isNotEmpty()) {
                        $fail('Cannot uninstall webserver while you have components using it.');
                    }
                },
            ],
        ];
    }

    public function createsSiteSSLs(): bool
    {
        $name = static::id();

        return (bool) data_get(config("service.services.{$name}.data"), 'creates_site_ssls', true);
    }

    public function siteDefaults(): array
    {
        return [
            'ssl_enabled' => true,
        ];
    }

    public function canConfigureSSL(): bool
    {
        return true;
    }

    public function allowedSslMethods(): ?array
    {
        return null;
    }

    public function defaultSslMethod(): SslMethod
    {
        return SslMethod::NONE;
    }

    public function basicAuthDir(): ?string
    {
        return null;
    }

    /**
     * @throws ValidationException
     */
    public function configGenerator(): AbstractGenerateConfig
    {
        throw ValidationException::withMessages(['template' => 'The '.static::id().' webserver does not support vhost templates.']);
    }

    public function resolvesReleaseSymlinks(): bool
    {
        return false;
    }

    /**
     * @return list<string>
     */
    public function loadBalancerMethods(): array
    {
        return array_values(LoadBalancerMethod::all());
    }

    public function supportsBasicAuth(): bool
    {
        return false;
    }

    public function supportsComponents(): bool
    {
        return false;
    }

    public function supportsWeightedBackends(): bool
    {
        return false;
    }

    public function configTestCommand(): ?string
    {
        return null;
    }

    public function siteAccessLog(string $domain): ?array
    {
        return null;
    }

    /**
     * @throws SSHError
     */
    public function deleteSite(Site $site): void
    {
        if (($htpasswdPath = $site->htpasswdPath()) !== null) {
            $this->service->server->ssh()->exec(
                view('ssh.services.webserver.shared.remove-basic-auth-file', [
                    'path' => $htpasswdPath,
                ]),
                'remove-basic-auth-file',
                $site->id
            );
        }
        $this->service->server->ssh()->exec(
            view($this->viewPath('delete-site'), [
                'domain' => $site->domain,
                'path' => $site->basePath(),
            ]),
            'delete-vhost',
            $site->id
        );
        $this->service->reload();
    }

    /**
     * @throws SSHError
     * @throws SSLCreationException
     */
    public function setupSSL(Ssl $ssl): void
    {
        $command = $ssl->type == 'custom' ? $this->customSslCommand($ssl) : $this->letsEncryptCommand($ssl);
        if ($command === null) {
            return;
        }

        $result = $this->service->server->ssh()->setLog($ssl->log)->exec(
            $command,
            'create-ssl',
            $ssl->site_id
        );
        if (! $ssl->validateSetup($result)) {
            throw new SSLCreationException;
        }
    }

    /**
     * @throws SSHError
     */
    public function removeSSL(Ssl $ssl): void
    {
        if ($ssl->certificate_path) {
            $this->service->server->ssh()->exec(
                'sudo rm -rf '.escapeshellarg(dirname($ssl->certificate_path)),
                'remove-ssl',
                $ssl->site_id
            );
        }

        $this->updateVHost($ssl->site);
    }

    protected function letsEncryptCommand(Ssl $ssl): ?View
    {
        return view($this->viewPath('create-letsencrypt-ssl'), [
            'email' => $ssl->email,
            'name' => $ssl->id,
            'domains' => $ssl->getDomains(),
        ]);
    }

    protected function viewPath(string $view): string
    {
        return 'ssh.services.webserver.'.static::id().'.'.$view;
    }

    private function customSslCommand(Ssl $ssl): View
    {
        $ssl->certificate_path = '/etc/ssl/'.$ssl->id.'/cert.pem';
        $ssl->pk_path = '/etc/ssl/'.$ssl->id.'/privkey.pem';
        $ssl->save();

        return view('ssh.services.webserver.shared.create-custom-ssl', [
            'path' => dirname($ssl->certificate_path),
            'certificate' => $ssl->certificate,
            'pk' => $ssl->pk,
            'certificatePath' => $ssl->certificate_path,
            'pkPath' => $ssl->pk_path,
        ]);
    }

    abstract public function generateVhost(Site $site, ?string $template = null): string;

    abstract public function deploySplash(): void;
}
