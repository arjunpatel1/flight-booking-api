<?php

namespace Modules\Flight\Services\Notification\Channels;

use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Modules\Flight\Models\FlightBooking;
use Modules\Flight\Services\Notification\Templates\FlightNotificationTemplateManager;
use Modules\Flight\Services\Ticketing\FlightEticketPdfService;
use Modules\Notification\Services\TenantMailerService;
use Throwable;

class FlightEmailChannel implements FlightNotificationChannelInterface
{
    public function __construct(
        protected FlightNotificationTemplateManager $templateManager
    ) {}

    public function send(string $recipient, string $template, array $data, ?FlightBooking $booking = null): array
    {
        if (! filter_var($recipient, FILTER_VALIDATE_EMAIL)) {
            return [
                'success'            => false,
                'provider'           => 'email',
                'provider_reference' => null,
                'status'             => 'FAILED',
                'error'              => "Invalid email address: {$recipient}",
                'metadata'           => ['channel' => 'email', 'recipient' => $recipient],
            ];
        }

        $tenantId = $booking?->tenant_id ? (int) $booking->tenant_id : null;
        // An agent who switched "Agency details" off gets plain emails for their
        // bookings: no agency name, logo, link or contact, matching the ticket.
        $hidden = $this->agentHiddenSections($booking);
        $unbranded = in_array('agency_contact', $hidden, true);
        $rendered = $this->templateManager->render($template, $data, $tenantId, $unbranded);
        $subject = $rendered['subject'];
        $html = $rendered['html'];
        $messageId = 'EMAIL-' . strtoupper(Str::random(12));
        $brand = $this->templateManager->brand($tenantId);
        $fromName = $unbranded ? 'Flight Booking' : $brand['name'];
        $ticket = $this->eticketAttachment($template, $booking, $hidden);

        try {
            // The booking agency's own mail server when connected, else the platform mailer.
            $own = $booking?->tenant_id ? app(TenantMailerService::class)->resolve((int) $booking->tenant_id) : null;

            ($own['mailer'] ?? Mail::mailer())->html($html, function ($message) use ($recipient, $subject, $fromName, $ticket, $own, $html, $brand, $unbranded) {
                $message->to($recipient)->subject($subject);
                // The agency's uploaded logo travels inside the email (CID), so
                // it shows without a public https URL.
                if (str_contains($html, FlightNotificationTemplateManager::LOGO_PLACEHOLDER)) {
                    $message->html(str_replace(FlightNotificationTemplateManager::LOGO_PLACEHOLDER, $message->embed($brand['logo_path']), $html));
                }
                // MAIL_FROM_NAME may be unset or a placeholder; show the brand.
                if ($own) {
                    $message->from($own['from_address'], $unbranded ? $fromName : ($own['from_name'] ?: $fromName));
                } elseif (filled(config('mail.from.address'))) {
                    $message->from((string) config('mail.from.address'), $fromName);
                }
                if ($ticket) {
                    $message->attachData($ticket['data'], $ticket['name'], ['mime' => 'application/pdf']);
                }
            });

            return [
                'success'            => true,
                'provider'           => config('mail.default', 'smtp'),
                'provider_reference' => $messageId,
                'status'             => 'SENT',
                'error'              => null,
                'metadata'           => [
                    'channel'    => 'email',
                    'recipient'  => $recipient,
                    'subject'    => $subject,
                    'message_id' => $messageId,
                    'attachment' => $ticket['name'] ?? null,
                ],
            ];
        } catch (Throwable $e) {
            Log::warning("FlightEmailChannel: Failed to deliver email to {$recipient}", [
                'error'    => $e->getMessage(),
                'template' => $template,
            ]);

            return [
                'success'            => false,
                'provider'           => config('mail.default', 'smtp'),
                'provider_reference' => $messageId,
                'status'             => 'FAILED',
                'error'              => $e->getMessage(),
                'metadata'           => [
                    'channel'    => 'email',
                    'recipient'  => $recipient,
                    'subject'    => $subject,
                    'message_id' => $messageId,
                ],
            ];
        }
    }

    /**
     * The e-ticket sections the booking's B2B agent switched off ([] for any
     * other booking, or when the agent can't be found in the booking's agency).
     *
     * @return list<string>
     */
    protected function agentHiddenSections(?FlightBooking $booking): array
    {
        $agentId = (int) data_get($booking?->meta, 'agent_id', 0);
        if (! $booking || $agentId <= 0) {
            return [];
        }

        $saved = \Modules\Flight\Models\FlightAgent::withoutGlobalScopes()
            ->where('tenant_id', $booking->tenant_id)
            ->find($agentId)?->ticket_hidden_sections;

        return app(FlightEticketPdfService::class)->hideableSections((array) ($saved ?? []));
    }

    /**
     * The e-ticket PDF for ticket emails. A PDF failure is logged and the
     * email still goes out without the attachment.
     *
     * @return array{data: string, name: string}|null
     */
    protected function eticketAttachment(string $template, ?FlightBooking $booking, ?array $hidden = null): ?array
    {
        if (! $booking || ! in_array($template, ['ticket_issued', 'eticket_available'], true)) {
            return null;
        }

        try {
            // An agent's booking goes to their traveller as the agent set it up:
            // the same sections left off as on the ticket they download.
            $pdf = app(FlightEticketPdfService::class)->generate($booking, $hidden ?? $this->agentHiddenSections($booking));
            if (! str_starts_with($pdf, '%PDF-')) {
                return null;
            }

            $reference = preg_replace('/[^A-Za-z0-9-]/', '', (string) $booking->booking_reference) ?: 'booking';

            return ['data' => $pdf, 'name' => "E-Ticket-{$reference}.pdf"];
        } catch (Throwable $e) {
            Log::warning('FlightEmailChannel: e-ticket PDF could not be attached', [
                'booking' => $booking->booking_reference,
                'error'   => $e->getMessage(),
            ]);

            return null;
        }
    }
}
