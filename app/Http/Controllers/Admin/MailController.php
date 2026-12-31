<?php

namespace App\Http\Controllers\Admin;

use App\Actions\MailProvider\ActivateMailProvider;
use App\Actions\MailProvider\ListMailProviders;
use App\Actions\MailProvider\SendTestMail;
use App\Actions\MailProvider\UpdateMailProvider;
use App\Http\Controllers\Controller;
use App\Http\Resources\MailProviderResource;
use App\MailProviders\Smtp;
use App\Models\MailProvider;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Spatie\RouteAttributes\Attributes\Get;
use Spatie\RouteAttributes\Attributes\Middleware;
use Spatie\RouteAttributes\Attributes\Post;
use Spatie\RouteAttributes\Attributes\Prefix;
use Spatie\RouteAttributes\Attributes\Put;

#[Prefix('admin/mail')]
#[Middleware(['auth', 'must-be-admin'])]
class MailController extends Controller
{
    #[Get('/', name: 'mail')]
    public function index(): Response
    {
        $this->authorize('manageMail', User::class);

        $active = MailProvider::active();
        $available = $active?->hasProviderHandler() ?? false;
        $mailer = config('mail.environment');

        return Inertia::render('mail/index', [
            'providers' => MailProviderResource::collection(app(ListMailProviders::class)->handle()),
            'active' => $active && $available ? $active->provider : Smtp::id(),
            'unavailable' => $active && ! $available ? $active->provider : null,
            'environment' => [
                'mailer' => $mailer,
                'mailer_usable' => Smtp::hasUsableMailer(),
                'host' => config('mail.mailers')[$mailer]['host'] ?? null,
                'port' => config('mail.mailers')[$mailer]['port'] ?? null,
                'from' => config('mail.from.address'),
                'from_name' => config('mail.from.name'),
            ],
        ]);
    }

    #[Put('/{provider}', name: 'mail.update')]
    public function update(Request $request, string $provider): RedirectResponse
    {
        $this->authorize('manageMail', User::class);

        return $this->respond(
            app(UpdateMailProvider::class)->update($provider, $request->all()),
            'Mail provider settings saved.',
        );
    }

    #[Post('/{provider}/activate', name: 'mail.activate')]
    public function activate(string $provider): RedirectResponse
    {
        $this->authorize('manageMail', User::class);

        return $this->respond(
            app(ActivateMailProvider::class)->activate($provider),
            'Mail provider activated.',
        );
    }

    #[Post('/test', name: 'mail.test')]
    public function test(Request $request): RedirectResponse
    {
        $this->authorize('manageMail', User::class);

        if (config('app.demo')) {
            return back()->with('error', 'Test emails are disabled in demo mode.');
        }

        /** @var User $user */
        $user = $request->user();

        return $this->respond(
            app(SendTestMail::class)->send($user),
            'Test email sent to '.$user->email.'.',
        );
    }

    /**
     * @param  ?array{message: string, exception: class-string, trace: string}  $error
     */
    private function respond(?array $error, string $success): RedirectResponse
    {
        return $error ? back()->with('data', ['mail_error' => $error]) : back()->with('success', $success);
    }
}
