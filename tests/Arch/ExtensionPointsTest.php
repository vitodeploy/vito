<?php

use App\ComponentCapabilities\AbstractComponentCapability;
use App\DNSProviders\AbstractDNSProvider;
use App\Models\DNSProvider;
use App\Models\NotificationChannel;
use App\Models\Server;
use App\Models\ServerProvider;
use App\Models\SourceControl;
use App\Models\StorageProvider;
use App\NotificationChannels\AbstractNotificationChannel;
use App\NotificationChannels\Discord;
use App\NotificationChannels\Slack;
use App\RuntimePresets\AbstractRuntimePreset;
use App\ServerProviders\AbstractProvider;
use App\ServerProviders\Proxmox;
use App\Services\AbstractService;
use App\SiteTypes\AbstractSiteType;
use App\SourceControlProviders\AbstractSourceControlProvider;
use App\SourceControlProviders\Gitea;
use App\SourceControlProviders\Gitlab;
use App\StorageProviders\AbstractStorageProvider;
use App\StorageProviders\FTP;
use App\StorageProviders\S3;
use App\StorageProviders\SFTP;
use App\Tooling\AbstractTooling;
use App\WorkflowActions\AbstractWorkflowAction;
use Forjed\InertiaTable\Table;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Str;
use Tests\ArchTestCase;

const PRESENTATION_LAYER = ['App\Http\Controllers', 'Inertia\Inertia'];

arch('server providers extend the abstract server provider')
    ->expect('App\ServerProviders')
    ->classes()
    ->toExtend(AbstractProvider::class);

arch('dns providers extend the abstract dns provider')
    ->expect('App\DNSProviders')
    ->classes()
    ->toExtend(AbstractDNSProvider::class);

arch('source control providers extend the abstract source control provider')
    ->expect('App\SourceControlProviders')
    ->classes()
    ->toExtend(AbstractSourceControlProvider::class);

arch('storage providers extend the abstract storage provider')
    ->expect('App\StorageProviders')
    ->classes()
    ->toExtend(AbstractStorageProvider::class);

arch('services extend the abstract service')
    ->expect('App\Services')
    ->classes()
    ->toExtend(AbstractService::class);

arch('site types extend the abstract site type')
    ->expect('App\SiteTypes')
    ->classes()
    ->toExtend(AbstractSiteType::class);

arch('runtime presets extend the abstract runtime preset')
    ->expect('App\RuntimePresets')
    ->classes()
    ->toExtend(AbstractRuntimePreset::class);

arch('component capabilities extend the abstract component capability')
    ->expect('App\ComponentCapabilities')
    ->classes()
    ->toExtend(AbstractComponentCapability::class);

arch('workflow actions extend the abstract workflow action')
    ->expect('App\WorkflowActions')
    ->classes()
    ->toExtend(AbstractWorkflowAction::class);

arch('tooling extends the abstract tooling')
    ->expect('App\Tooling')
    ->classes()
    ->toExtend(AbstractTooling::class)
    ->ignoring(ArchTestCase::except('extension-points.non-tooling-classes'));

arch('notification channels extend the abstract notification channel')
    ->expect('App\NotificationChannels')
    ->classes()
    ->toExtend(AbstractNotificationChannel::class)
    ->ignoring(ArchTestCase::except('extension-points.non-channel-classes'));

arch('notifications extend the framework notification')
    ->expect('App\Notifications')
    ->classes()
    ->toExtend(Notification::class);

arch('validation rules implement the validation rule contract')
    ->expect('App\ValidationRules')
    ->classes()
    ->toImplement(ValidationRule::class);

arch('tables extend the inertia table')
    ->expect('App\Tables')
    ->classes()
    ->toExtend(Table::class);

arch('tables are suffixed with Table')
    ->expect('App\Tables')
    ->classes()
    ->toHaveSuffix('Table');

arch('console commands extend the framework command')
    ->expect('App\Console\Commands')
    ->classes()
    ->toExtend('Illuminate\Console\Command');

arch('console commands expose a handle method')
    ->expect('App\Console\Commands')
    ->classes()
    ->toHaveMethod('handle');

arch('service providers are suffixed with ServiceProvider')
    ->expect('App\Providers')
    ->toHaveSuffix('ServiceProvider');

arch('dns providers do not reach into the http layer')
    ->expect('App\DNSProviders')
    ->not->toUse(PRESENTATION_LAYER);

arch('server providers do not reach into the http layer')
    ->expect('App\ServerProviders')
    ->not->toUse(PRESENTATION_LAYER);

arch('source control providers do not reach into the http layer')
    ->expect('App\SourceControlProviders')
    ->not->toUse(PRESENTATION_LAYER);

arch('storage providers do not reach into the http layer')
    ->expect('App\StorageProviders')
    ->not->toUse(PRESENTATION_LAYER);

arch('tooling does not reach into the http layer')
    ->expect('App\Tooling')
    ->not->toUse(PRESENTATION_LAYER);

it('checks every address a user can choose before a provider contacts it', function (): void {
    $providers = [
        ...array_map(fn (array $config): array => [$config['handler'], (new SourceControl)->forceFill(['provider' => 'x']), 'createRules', [[]]], array_values(config('source-control.providers'))),
        ...array_map(fn (array $config): array => [$config['handler'], new StorageProvider, 'validationRules', []], array_values(config('storage-provider.providers'))),
        ...array_map(fn (array $config): array => [$config['handler'], new NotificationChannel, 'createRules', [[]]], array_values(config('notification-channel.providers'))),
        ...array_map(fn (array $config): array => [$config['handler'], new ServerProvider, 'credentialValidationRules', [[]]], array_values(config('server-provider.providers'))),
        ...array_map(fn (array $config): array => [$config['handler'], new DNSProvider, 'validationRules', [[]]], array_values(config('dns-provider.providers'))),
    ];
    $offenders = [];
    $checked = [];

    foreach ($providers as [$class, $model, $method, $arguments]) {
        $provider = $model instanceof ServerProvider ? new $class($model, new Server) : new $class($model);
        $fields = preg_grep('/(url|host|endpoint|address)$/', array_keys($provider->{$method}(...$arguments)));

        if ($fields === []) {
            continue;
        }

        $source = (string) file_get_contents((string) (new ReflectionClass($class))->getFileName());
        $checked[] = $class;

        if (! Str::contains($source, ['new OutboundAddress(', 'outboundAddress()', 'selfHostedClient(', 'postToWebhook('])
            || (Str::contains($source, 'Http::') && ! Str::contains($source, 'new OutboundAddress('))) {
            $offenders[] = $class;
        }
    }

    expect($offenders)->toBe([])
        ->and($checked)->toContain(Gitea::class, Gitlab::class, S3::class, FTP::class, SFTP::class, Slack::class, Discord::class, Proxmox::class);
});
