<?php

namespace App\Actions\MailProvider;

use App\Models\MailProvider;
use App\Models\User;
use App\NotificationChannels\Email\NotificationMail;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Support\Facades\Mail;
use Throwable;

class SendTestMail
{
    public function __construct(private readonly FormatMailError $formatMailError) {}

    /**
     * @return ?array{message: string, exception: class-string, trace: string}
     */
    public function send(User $user): ?array
    {
        $provider = null;

        try {
            config(['mail.mailers.smtp.timeout' => 10]);
            $provider = MailProvider::current();

            $message = (new MailMessage)
                ->success()
                ->subject(__('Vito test email'))
                ->line(__('This confirms that your Vito instance can send emails.'));

            Mail::to($user)->sendNow(new NotificationMail($message->subject, $message->render()));
        } catch (Throwable $e) {
            return $this->formatMailError->handle($e, $provider);
        }

        return null;
    }
}
