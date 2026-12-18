<?php

namespace Modules\Flight\Services\Notification\Channels;

use Modules\Flight\Models\FlightBooking;
use Modules\Flight\Services\Notification\Templates\FlightNotificationTemplateManager;
use Modules\Notification\Services\Channels\WhatsAppChannel;
use Modules\Saas\Support\TenantContext;
use Modules\Setting\Services\Setting\SettingServiceInterface;
use Modules\WhatsAppCenter\Models\WhatsAppTenantAssignment;
use Throwable;

/**
 * Customer booking messages over the agency's own WhatsApp provider (the
 * NexMsg account in Settings → WhatsApp, the same one that sends login OTPs).
 *
 * WhatsApp only delivers messages built from a template the provider has
 * approved, so a booking event is sent only when its flight template
 * (flight_booking_confirmed, flight_ticket_issued, …) is approved and active.
 * Events without such a template are not queued at all: see
 * FlightNotificationService, which asks approvedTemplate() first.
 */
class FlightWhatsAppChannel implements FlightNotificationChannelInterface
{
    /** Flight notification template => WhatsApp template event. */
    public const TEMPLATE_EVENTS = [
        'payment_success'           => 'flight_booking_confirmed',
        'ticket_issued'             => 'flight_ticket_issued',
        'eticket_available'         => 'flight_ticket_issued',
        'cancellation_confirmation' => 'flight_booking_cancelled',
        'booking_sold_out'          => 'flight_booking_cancelled',
        'refund_initiated'          => 'flight_refund_update',
        'refund_completed'          => 'flight_refund_update',
    ];

    public function __construct(
        protected FlightNotificationTemplateManager $templateManager
    ) {}

    /**
     * The approved, active WhatsApp template for this flight message, or null
     * when WhatsApp is off for the agency or the provider has not approved one.
     */
    public function approvedTemplate(string $template, ?int $tenantId): ?array
    {
        $event = self::TEMPLATE_EVENTS[$template] ?? null;
        if ($event === null || ! $tenantId) {
            return null;
        }

        return $this->forTenant($tenantId, function () use ($event, $tenantId): ?array {
            if (! filter_var(setting('whatsapp_enabled', false), FILTER_VALIDATE_BOOL)) {
                return null;
            }
            $provider = $this->managedProvider($tenantId) ?: (setting('whatsapp_provider') ?: 'msg91');

            $match = collect(setting('whatsapp_templates') ?: [])->first(function ($item) use ($event, $provider) {
                if (! is_array($item) || ($item['event'] ?? null) !== $event || ! ($item['is_active'] ?? true)) {
                    return false;
                }
                $status = $item['approval_status'] ?? null;

                // NexMsg templates carry the provider's approval after a sync;
                // other providers' templates are entered by the agency itself.
                return $status === 'approved' || ($provider !== 'nexmsg' && $status === null);
            });

            return is_array($match) ? $match : null;
        });
    }

    public function send(string $recipient, string $template, array $data, ?FlightBooking $booking = null): array
    {
        $cleanPhone = preg_replace('/\D+/', '', $recipient);
        if (strlen($cleanPhone) < 10 || strlen($cleanPhone) > 15) {
            return $this->result('FAILED', "Invalid phone recipient for WhatsApp: {$recipient}", $recipient);
        }
        // A 10-digit Indian mobile number is sent with its country code.
        if (strlen($cleanPhone) === 10) {
            $cleanPhone = '91' . $cleanPhone;
        }

        $tenantId = (int) ($booking?->tenant_id ?? $data['tenant_id'] ?? 0);
        $approved = $this->approvedTemplate($template, $tenantId);
        if ($approved === null) {
            return $this->result('NOT_SENT', 'Not sent: no approved WhatsApp template for this message.', $recipient);
        }

        $templateId = (string) ($approved['template_id'] ?? $approved['id'] ?? self::TEMPLATE_EVENTS[$template]);

        try {
            $response = app(WhatsAppChannel::class)->send($cleanPhone, [
                'tenant_id'   => $tenantId,
                'audience'    => 'flight_customer',
                'campaign_id' => 'flight-' . $template . ':' . ($booking?->id ?? md5((string) json_encode($data))),
                'template'    => $templateId,
                'parameters'  => $this->parameters($template, $data),
            ]);
        } catch (Throwable $e) {
            // Provider or network trouble: worth retrying.
            return [...$this->result('FAILED', $e->getMessage(), $recipient), 'retryable' => true];
        }

        return [
            'success'            => true,
            'retryable'          => false,
            'provider'           => 'whatsapp',
            'provider_reference' => (string) (data_get($response, 'message_id') ?? data_get($response, 'id') ?? data_get($response, 'messages.0.id') ?? ''),
            'status'             => 'SENT',
            'error'              => null,
            'metadata'           => ['channel' => 'whatsapp', 'recipient' => $recipient, 'template' => $templateId],
        ];
    }

    /** Every variable a flight template may ask for, from the notification data. */
    protected function parameters(string $template, array $data): array
    {
        $currency = (string) ($data['currency'] ?? 'INR');
        $money = fn ($value) => ($currency === 'INR' ? '₹' : $currency . ' ') . number_format((float) $value, 2);
        $route = trim(($data['origin'] ?? '') . ' - ' . ($data['destination'] ?? ''), ' -');

        return [
            'customer_name'     => (string) ($data['passenger_name'] ?? $data['contact_name'] ?? 'Customer'),
            'booking_reference' => (string) ($data['booking_reference'] ?? $data['booking_ref'] ?? ''),
            'pnr'               => (string) ($data['pnr'] ?? 'Pending'),
            'flight'            => trim(($data['flight_number'] ?? '') . ' ' . $route) ?: 'As per itinerary',
            'travel_date'       => (string) (($data['departure'] ?? $data['departure_time'] ?? '') ?: 'As per itinerary'),
            'amount'            => $money($data['amount'] ?? 0),
            'refund_amount'     => $money($data['refund_amount'] ?? 0),
            'refund_status'     => $template === 'refund_completed' ? 'completed' : 'initiated',
        ];
    }

    protected function result(string $status, ?string $error, string $recipient): array
    {
        return [
            'success'            => false,
            'retryable'          => false,
            'provider'           => null,
            'provider_reference' => null,
            'status'             => $status,
            'error'              => $error,
            'metadata'           => ['channel' => 'whatsapp', 'recipient' => $recipient],
        ];
    }

    private function managedProvider(int $tenantId): ?string
    {
        return WhatsAppTenantAssignment::query()->withoutGlobalTenant()->with('profile')
            ->where('tenant_id', $tenantId)->where('is_active', true)
            ->whereNull('suspended_at')->latest('id')->first()?->profile?->provider;
    }

    private function forTenant(int $tenantId, callable $callback): mixed
    {
        $context = app(TenantContext::class);
        $settings = app(SettingServiceInterface::class);
        $previous = $context->id();
        $context->setId($tenantId);
        $settings->refreshSettingBinding();
        try {
            return $callback();
        } catch (Throwable $e) {
            report($e);

            return null;
        } finally {
            $context->setId($previous);
            $settings->refreshSettingBinding();
        }
    }
}
