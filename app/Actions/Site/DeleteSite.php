<?php

namespace App\Actions\Site;

use App\Events\SiteDeletedEvent;
use App\Exceptions\SSHError;
use App\Models\Service;
use App\Models\Site;
use App\Services\PHP\PHP;
use Exception;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Throwable;

class DeleteSite
{
    /**
     * @param  array<string, mixed>  $input
     *
     * @throws SSHError
     */
    public function delete(Site $site, array $input): bool
    {
        $this->validate($site, $input);

        if (! ($input['cleanup'] ?? true)) {
            $this->deleteRow($site);

            return true;
        }

        $deployKeyRemoved = true;
        if ($site->sourceControl && isset($site->type_data['deploy_key_id'])) {
            $deployKeyId = (string) $site->type_data['deploy_key_id'];
            $site->jsonUpdate('type_data', 'deploy_key_id', null);
            try {
                app(SyncSiteDeployKey::class)->remove(
                    $site->sourceControl,
                    $site->repository,
                    $deployKeyId,
                );
            } catch (Exception $e) {
                $deployKeyRemoved = false;
                Log::warning('Site deploy key cleanup failed; continuing site deletion.', [
                    'site_id' => $site->id,
                    'source_control_id' => $site->source_control_id,
                    'deploy_key_id' => $deployKeyId,
                    'exception' => $e::class,
                ]);
            }
        }

        $this->deleteSshKey($site);

        if (! $site->isIsolated()) {
            $site->webserver()->deleteSite($site);
            $this->deleteRow($site);

            return $deployKeyRemoved;
        }

        $iuser = $site->isolatedUser;
        $lock = $iuser?->lock() ?? $site->server->isolatedUserLock($site->user);

        try {
            $lock->block(30);
        } catch (LockTimeoutException) {
            throw ValidationException::withMessages([
                'domain' => "Another operation on isolated user '{$site->user}' is in progress, please retry.",
            ]);
        }

        try {
            $site->webserver()->deleteSite($site);

            if ($site->type()->language() === 'php' && ! $site->fpmPoolSharedWithSiblings()) {
                /** @var Service $phpService */
                $phpService = $site->server->php();
                /** @var PHP $php */
                $php = $phpService->handler();
                $php->removeFpmPool($site->user, $site->php_version, $site->id);
            }

            $isLastSibling = ! $site->userSharedWithSiblings();

            if ($isLastSibling) {
                $site->server->os()->deleteIsolatedUser($site->user);
            }

            $this->deleteRow($site);

            if ($isLastSibling) {
                $iuser?->delete();
            }
        } finally {
            $lock->release();
        }

        return $deployKeyRemoved;
    }

    private function deleteSshKey(Site $site): void
    {
        try {
            $site->server->ssh()->exec(
                view('ssh.components.delete-key', [
                    'key' => 'site_'.$site->id,
                    'user' => $site->user ?? $site->server->getSshUser(),
                ]),
                'delete-site-ssh-key',
                $site->id
            );
        } catch (Exception $e) {
            Log::warning('Site SSH key cleanup failed; continuing site deletion.', [
                'site_id' => $site->id,
                'exception' => $e::class,
            ]);
        }
    }

    private function deleteRow(Site $site): void
    {
        $server = $site->server;
        $siteId = $site->id;
        $domain = $site->domain;

        try {
            $site->delete();
        } catch (Throwable $e) {
            Log::error('Site row deletion failed', [
                'site_id' => $site->id,
                'server_id' => $site->server_id,
                'user' => $site->user,
                'exception' => $e->getMessage(),
            ]);

            throw $e;
        }

        SiteDeletedEvent::dispatch($server, $siteId, $domain);
    }

    /**
     * @param  array<string, mixed>  $input
     */
    private function validate(Site $site, array $input): void
    {
        Validator::make($input, [
            'domain' => [
                'required',
                Rule::in($site->domain),
            ],
            'cleanup' => ['sometimes', 'boolean'],
        ])->validate();
    }
}
