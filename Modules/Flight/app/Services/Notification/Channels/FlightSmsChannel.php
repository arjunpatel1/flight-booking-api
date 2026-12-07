<?php

namespace Modules\Flight\Services\Notification\Channels;

use Illuminate\Support\Facades\Log;
use Modules\Flight\Models\FlightBooking;
use Modules\Flight\Services\Notification\Templates\FlightNotificationTemplateManager;

/**
 * SMS booking messages. No SMS provider is connected yet, so a message
 * is never reported as sent: it is recorded as not sent, with its text, and is
 * not retried. Connecting a provider means calling it in send() and returning
 * success only when the provider accepts the message.
 */
class FlightSmsChannel implements FlightNotificationChannelInterface
{
    public function __construct(
        protected FlightNotificationTemplateManager $templateManager
    ) {}

    public function send(string $recipient, string $template, array $data, ?FlightBooking $booking = null): array
    {
        $cleanPhone = preg_replace('/[^\d\+]/', '', $recipient);
        if (strlen($cleanPhone) < 7) {
            return [
                'success'            => false,
                'retryable'          => false,
                'provider'           => null,
                'provider_reference' => null,
                'status'             => 'FAILED',
                'error'              => "Invalid phone recipient for SMS: {$recipient}",
                'metadata'           => ['channel' => 'sms', 'recipient' => $recipient],
            ];
        }

        $messageText = $this->templateManager->render($template, $data)['text'];

        Log::info("FlightSmsChannel: not sent to {$recipient}, no SMS provider is connected", [
            'template' => $template,
        ]);

        return [
            'success'            => false,
            // Retrying can't help until a provider is connected.
            'retryable'          => false,
            'provider'           => null,
            'provider_reference' => null,
            'status'             => 'NOT_SENT',
            'error'              => 'Not sent: no SMS provider is connected.',
            'metadata'           => [
                'channel'   => 'sms',
                'recipient' => $recipient,
                'text'      => $messageText,
            ],
        ];
    }
}
