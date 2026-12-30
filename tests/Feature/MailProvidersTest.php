<?php

use App\DTOs\DynamicField;
use App\DTOs\DynamicForm;
use App\Mail\ProjectInvitation;
use App\MailProviders\AbstractMailProvider;
use App\MailProviders\Smtp;
use App\Models\MailProvider;
use App\Models\User;
use App\Plugins\RegisterMailProvider;
use App\Providers\MailProviderServiceProvider;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Mail\Transport\ArrayTransport;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Symfony\Component\Mime\RawMessage;

uses(RefreshDatabase::class);

const MAIL_TEST_SECRET = 'super-secret-mail-api-key-value';

class MailTestProvider extends AbstractMailProvider
{
    public static function id(): string
    {
        return 'test.mail';
    }

    public function validationRules(array $input): array
    {
        return [
            'api_key' => ['required', 'string'],
            'region' => ['required', 'string'],
        ];
    }

    public function transport(): TransportInterface
    {
        return app('mail-test-transport');
    }
}

class MailTestFormlessProvider extends AbstractMailProvider
{
    public static function id(): string
    {
        return 'formless';
    }

    public function transport(): TransportInterface
    {
        return app('mail-test-transport');
    }
}

class MailTestBrokenRulesProvider extends MailTestProvider
{
    public function validationRules(array $input): array
    {
        throw new LogicException('Rules are broken');
    }
}

class MailTestBrokenTransportProvider extends MailTestProvider
{
    public function transport(): TransportInterface
    {
        return $this->connect($this->mailProvider->data['api_key']);
    }

    private function connect(string $key): TransportInterface
    {
        throw new RuntimeException("Cannot connect with {$key}");
    }
}

class MailTestBrokenSendProvider extends MailTestProvider
{
    public function transport(): TransportInterface
    {
        return new class($this->mailProvider->data['api_key']) implements TransportInterface
        {
            public function __construct(private readonly string $key) {}

            public function __toString(): string
            {
                return 'broken';
            }

            public function send(RawMessage $message, ?Envelope $envelope = null): ?SentMessage
            {
                return $this->deliver($this->key);
            }

            private function deliver(string $key): ?SentMessage
            {
                throw new RuntimeException("Rejected \xff {$key}");
            }
        };
    }
}

beforeEach(function (): void {
    app()->instance('mail-test-transport', new ArrayTransport);
});

/**
 * @param  class-string<AbstractMailProvider>  $handler
 */
function registerTestMailProvider(string $handler = MailTestProvider::class): void
{
    RegisterMailProvider::make('test.mail')
        ->label('Test mail')
        ->handler($handler)
        ->form(DynamicForm::make([
            DynamicField::make('notice')->alert()->description('Read this'),
            DynamicField::make('api_key')->password()->label('API key'),
            DynamicField::make('region')->text()->label('Region'),
        ]))
        ->register();
}

function storeTestMailProvider(bool $active = false): MailProvider
{
    return MailProvider::factory()->create([
        'provider' => 'test.mail',
        'data' => ['api_key' => MAIL_TEST_SECRET, 'region' => 'eu'],
        'is_active' => $active,
    ]);
}

function corruptTestMailProvider(): void
{
    MailProvider::query()->where('provider', 'test.mail')->toBase()->update(['data' => 'not-encrypted']);
}

function pluginMailCount(): int
{
    return app('mail-test-transport')->messages()->count();
}

function environmentMailCount(): int
{
    return Mail::mailer('array')->getSymfonyTransport()->messages()->count();
}

test('mail uses the environment mailer when no provider is active', function (): void {
    $this->user->sendPasswordResetNotification('token');

    expect(environmentMailCount())->toBe(1);
});

test('mail is sent through the active provider', function (): void {
    registerTestMailProvider();
    storeTestMailProvider(active: true);

    Mail::to('guest@example.com')->send(new ProjectInvitation($this->user->currentProject, 'token'));
    $this->user->sendPasswordResetNotification('token');

    expect(pluginMailCount())->toBe(2)
        ->and(environmentMailCount())->toBe(0);
});

test('mail falls back to the environment mailer when the active provider is not registered', function (): void {
    storeTestMailProvider(active: true);
    Log::spy();

    $this->user->sendPasswordResetNotification('token');

    expect(environmentMailCount())->toBe(1);
    Log::shouldHaveReceived('warning')->once()->withArgs(fn (string $message): bool => str_contains($message, 'test.mail'));
});

test('mail falls back to the environment mailer when the active handler cannot be loaded', function (): void {
    $autoload = function (string $class): void {
        if ($class === 'MailTestUnloadableProvider') {
            throw new ParseError('Unexpected token');
        }
    };
    spl_autoload_register($autoload);

    try {
        registerTestMailProvider('MailTestUnloadableProvider');
        storeTestMailProvider(active: true);

        $this->actingAs($this->user)
            ->get(route('mail'))
            ->assertSuccessful()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('active', 'smtp')
                ->where('unavailable', 'test.mail')
                ->where('providers.1.error.message', 'Unexpected token'));

        $this->user->sendPasswordResetNotification('token');

        expect(environmentMailCount())->toBe(1);
    } finally {
        spl_autoload_unregister($autoload);
    }
});

test('smtp refuses to resolve the vito mailer', function (string|false|null $mailer): void {
    config(['mail.environment' => $mailer, 'mail.mailers.alias' => ['transport' => 'vito']]);

    (new Smtp(new MailProvider))->transport();
})->with(['vito', 'alias', '', '0', false, null])->throws(InvalidArgumentException::class, 'MAIL_MAILER');

test('booting the service provider drops stale registrations', function (): void {
    registerTestMailProvider();

    (new MailProviderServiceProvider(app()))->boot();

    expect(array_keys(config('mail-provider.providers')))->toBe(['smtp']);
});

test('a provider name can only be registered once', function (): void {
    RegisterMailProvider::make('smtp')->label('Other')->handler(MailTestProvider::class)->register();
})->throws(RuntimeException::class);

test('provider data is encrypted', function (): void {
    expect((new MailProvider)->getCasts()['data'])->toBe('encrypted:json');
});

test('only admins can reach the mail routes', function (string $method, string $uri): void {
    $this->{$method}($uri)->assertRedirect('/');

    $this->actingAs(User::factory()->create(['is_admin' => false]));

    $this->{$method}($uri)->assertNotFound();
})->with([
    ['get', '/admin/mail'],
    ['put', '/admin/mail/test.mail'],
    ['post', '/admin/mail/test.mail/activate'],
    ['post', '/admin/mail/test'],
]);

test('only admins may manage mail', function (): void {
    expect($this->user->can('manageMail', User::class))->toBeTrue()
        ->and(User::factory()->create(['is_admin' => false])->can('manageMail', User::class))->toBeFalse();
});

test('the page lists providers without secrets', function (): void {
    registerTestMailProvider();
    storeTestMailProvider();
    config([
        'mail.environment' => 'smtp',
        'mail.mailers.smtp.host' => 'smtp.example.com',
        'mail.mailers.smtp.password' => 'smtp-password-value',
    ]);

    $this->actingAs($this->user)
        ->get(route('mail'))
        ->assertSuccessful()
        ->assertDontSee(MAIL_TEST_SECRET)
        ->assertDontSee('smtp-password-value')
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('mail/index')
            ->where('active', 'smtp')
            ->where('unavailable', null)
            ->where('environment.host', 'smtp.example.com')
            ->where('environment.mailer_usable', true)
            ->has('providers', 2)
            ->where('providers.0.id', 'smtp')
            ->where('providers.0.configured', true)
            ->where('providers.1.id', 'test.mail')
            ->where('providers.1.configured', true)
            ->where('providers.1.data', ['region' => 'eu'])
            ->where('providers.1.error', null));
});

test('the mail page reports an environment mailer that cannot send', function (?string $mailer): void {
    config(['mail.environment' => $mailer]);

    $this->actingAs($this->user)
        ->get(route('mail'))
        ->assertSuccessful()
        ->assertInertia(fn (AssertableInertia $page) => $page->where('environment.mailer_usable', false));
})->with(['vito', 'missing', '', null]);

test('a provider without stored settings is listed as not configured', function (): void {
    registerTestMailProvider();

    $this->actingAs($this->user)
        ->get(route('mail'))
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('providers.1.configured', false)
            ->where('providers.1.error', null));
});

test('saving stores the settings and a blank secret keeps the stored one', function (): void {
    registerTestMailProvider();
    $this->actingAs($this->user);

    $this->put(route('mail.update', 'test.mail'), ['api_key' => MAIL_TEST_SECRET, 'region' => 'eu', 'other' => 'x'])
        ->assertSessionHasNoErrors()
        ->assertSessionHas('success');

    expect(MailProvider::query()->sole()->data)->toBe(['api_key' => MAIL_TEST_SECRET, 'region' => 'eu']);

    $this->put(route('mail.update', 'test.mail'), ['api_key' => '', 'region' => 'us'])
        ->assertSessionHasNoErrors();

    expect(MailProvider::query()->sole()->data)->toBe(['api_key' => MAIL_TEST_SECRET, 'region' => 'us']);

    $this->put(route('mail.update', 'test.mail'), ['api_key' => '', 'region' => ''])
        ->assertSessionHasErrors('region');

    expect(MailProvider::query()->sole()->data['region'])->toBe('us');
});

test('invalid providers cannot be saved or activated', function (): void {
    registerTestMailProvider();
    $this->actingAs($this->user);

    $this->put(route('mail.update', 'smtp'), [])->assertSessionHasErrors('provider');
    $this->put(route('mail.update', 'unknown'), [])->assertSessionHasErrors('provider');
    $this->post(route('mail.activate', 'unknown'))->assertSessionHasErrors('provider');
    $this->post(route('mail.activate', 'test.mail'))->assertSessionHasErrors('provider');

    expect(MailProvider::query()->count())->toBe(0);
});

test('a provider without a form can be activated without saving settings', function (): void {
    RegisterMailProvider::make('formless')->label('Formless')->handler(MailTestFormlessProvider::class)->register();

    $this->actingAs($this->user)
        ->post(route('mail.activate', 'formless'))
        ->assertSessionHasNoErrors();

    $this->user->sendPasswordResetNotification('token');

    expect(MailProvider::active()->provider)->toBe('formless')
        ->and(pluginMailCount())->toBe(1);
});

test('switching providers changes where mail is sent', function (): void {
    registerTestMailProvider();
    storeTestMailProvider();
    MailProvider::factory()->create(['provider' => 'other', 'is_active' => true]);
    $this->actingAs($this->user);

    $this->post(route('mail.activate', 'test.mail'))->assertSessionHasNoErrors();
    $this->post(route('mail.activate', 'test.mail'))->assertSessionHasNoErrors();
    expect(MailProvider::query()->where('is_active', true)->pluck('provider')->all())->toBe(['test.mail']);

    $this->user->sendPasswordResetNotification('token');
    expect(pluginMailCount())->toBe(1);

    $this->post(route('mail.activate', 'smtp'))->assertSessionHasNoErrors();
    Mail::forgetMailers();
    $this->user->sendPasswordResetNotification('token');

    expect(MailProvider::active())->toBeNull()
        ->and(pluginMailCount())->toBe(1)
        ->and(environmentMailCount())->toBe(1);
});

test('keeping smtp clears an unavailable provider', function (): void {
    storeTestMailProvider(active: true);
    $this->actingAs($this->user);

    $this->get(route('mail'))->assertInertia(fn (AssertableInertia $page) => $page
        ->where('active', 'smtp')
        ->where('unavailable', 'test.mail'));

    $this->post(route('mail.activate', 'smtp'))->assertSessionHasNoErrors();

    $this->assertDatabaseHas('mail_providers', ['provider' => 'test.mail', 'is_active' => false]);
    $this->get(route('mail'))->assertInertia(fn (AssertableInertia $page) => $page->where('unavailable', null));
});

test('workers restart when the active provider changes', function (): void {
    registerTestMailProvider();
    storeTestMailProvider();
    $this->actingAs($this->user);
    $settings = ['api_key' => '', 'region' => 'us'];

    $this->put(route('mail.update', 'test.mail'), $settings);
    expect(Cache::has('illuminate:queue:restart'))->toBeFalse();

    $this->post(route('mail.activate', 'test.mail'));
    expect(Cache::has('illuminate:queue:restart'))->toBeTrue();

    Cache::forget('illuminate:queue:restart');
    $this->put(route('mail.update', 'test.mail'), $settings);
    expect(Cache::has('illuminate:queue:restart'))->toBeTrue();
});

test('the test email is sent within the request', function (): void {
    registerTestMailProvider();
    storeTestMailProvider(active: true);
    Queue::fake();

    $this->actingAs($this->user)
        ->post(route('mail.test'))
        ->assertSessionHas('success')
        ->assertSessionMissing('data');

    Queue::assertNothingPushed();
    $recipients = app('mail-test-transport')->messages()->sole()->getEnvelope()->getRecipients();
    expect($recipients[0]->getAddress())->toBe($this->user->email);
});

test('the test email is disabled in demo mode', function (): void {
    config(['app.demo' => true]);

    $this->actingAs($this->user)->post(route('mail.test'))->assertSessionHas('error');

    expect(environmentMailCount())->toBe(0);
});

test('a failing test email reports the error without secrets', function (string $handler, string $message): void {
    registerTestMailProvider($handler);
    storeTestMailProvider(active: true);
    $ignoreArgs = ini_set('zend.exception_ignore_args', '0');

    try {
        $this->actingAs($this->user)
            ->post(route('mail.test'))
            ->assertSessionMissing('success')
            ->assertSessionHas('data');

        $error = session('data')['mail_error'];

        expect($error['message'])->toBe($message)
            ->and($error['exception'])->toBe(RuntimeException::class)
            ->and($error['trace'])->toStartWith('tests/Feature/MailProvidersTest.php:')
            ->and($error['trace'])->toContain('SendTestMail')
            ->and($error['trace'])->not->toContain(base_path())
            ->and(json_encode($error, JSON_THROW_ON_ERROR))->not->toContain(substr(MAIL_TEST_SECRET, 0, 15));
    } finally {
        ini_set('zend.exception_ignore_args', (string) $ignoreArgs);
    }
})->with([
    'building the transport' => [MailTestBrokenTransportProvider::class, 'Cannot connect with [redacted]'],
    'sending' => [MailTestBrokenSendProvider::class, 'Rejected ? [redacted]'],
]);

test('the page survives settings that cannot be decrypted', function (): void {
    registerTestMailProvider(MailTestBrokenTransportProvider::class);
    storeTestMailProvider(active: true);
    corruptTestMailProvider();
    $this->actingAs($this->user);

    $this->get(route('mail'))
        ->assertSuccessful()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('providers.0.error', null)
            ->where('providers.1.configured', false)
            ->has('providers.1.error.message')
            ->has('providers.1.error.trace'));

    $this->post(route('mail.test'));
    expect(session('data')['mail_error']['exception'])->toBe(DecryptException::class);

    $this->put(route('mail.update', 'test.mail'), ['api_key' => 'x', 'region' => 'us'])->assertSessionMissing('success');
    expect(session('data')['mail_error']['exception'])->toBe(DecryptException::class);

    $this->post(route('mail.activate', 'smtp'))->assertSessionHasNoErrors();
    expect(MailProvider::active())->toBeNull();
});

test('a provider with broken rules reports the error and changes nothing', function (): void {
    registerTestMailProvider(MailTestBrokenRulesProvider::class);
    storeTestMailProvider();
    MailProvider::factory()->create(['provider' => 'other', 'is_active' => true]);
    $this->actingAs($this->user);

    $this->get(route('mail'))
        ->assertSuccessful()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('providers.0.id', 'smtp')
            ->where('providers.1.configured', false)
            ->where('providers.1.error.message', 'Rules are broken')
            ->where('providers.1.error.exception', LogicException::class));

    $this->put(route('mail.update', 'test.mail'), ['api_key' => 'x', 'region' => 'us'])->assertSessionMissing('success');
    expect(session('data')['mail_error']['message'])->toBe('Rules are broken');

    $this->post(route('mail.activate', 'test.mail'))->assertSessionMissing('success');
    expect(session('data')['mail_error']['message'])->toBe('Rules are broken')
        ->and(MailProvider::active()->provider)->toBe('other')
        ->and(MailProvider::query()->where('provider', 'test.mail')->sole()->data['region'])->toBe('eu');

    $this->post(route('mail.activate', 'smtp'))->assertSessionHasNoErrors();
    expect(MailProvider::active())->toBeNull();
});
