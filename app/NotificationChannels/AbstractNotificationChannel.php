<?php

namespace App\NotificationChannels;

use App\Exceptions\AddressNotAllowed;
use App\Models\NotificationChannel;
use App\NotificationChannels\NotificationChannel as NotificationChannelInterface;
use App\Support\OutboundAddress;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

abstract class AbstractNotificationChannel implements NotificationChannelInterface
{
    public function __construct(protected NotificationChannel $notificationChannel) {}

    /**
     * @param  array<string, mixed>  $payload
     *
     * @throws AddressNotAllowed
     */
    protected function postToWebhook(array $payload): Response
    {
        $url = (string) $this->notificationChannel->data['webhook_url'];

        try {
            $response = Http::withOptions((new OutboundAddress($this->notificationChannel->user, publicOnly: true))->httpOptions($url))
                ->post($url, $payload);
        } catch (AddressNotAllowed $e) {
            $this->notificationChannel->jsonUpdate('data', 'error', $e->getMessage());

            throw $e;
        }

        if (isset($this->notificationChannel->data['error'])) {
            $this->notificationChannel->jsonForget('data', 'error');
        }

        return $response;
    }
}
