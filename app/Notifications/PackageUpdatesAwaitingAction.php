<?php

namespace App\Notifications;

use App\Models\Server;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Queue\SerializesModels;

class PackageUpdatesAwaitingAction extends Notification implements ShouldQueue
{
    use Queueable;
    use SerializesModels;

    /**
     * @param  list<string>  $packages
     */
    public function __construct(
        public Server $server,
        public readonly array $packages,
    ) {}

    /**
     * @return list<string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject(__('Updates need your attention'))
            ->line(__('New package updates on your server [:server] need your approval or action.', [
                'server' => $this->server->name,
            ]))
            ->line(implode(', ', $this->packages))
            ->action(__('Review updates'), url('/servers/'.$this->server->id.'/security/updates'));
    }
}
