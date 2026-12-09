<?php

namespace Modules\Flight\Listeners;

use Illuminate\Events\Dispatcher;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Modules\Flight\Enums\FlightNotificationEvent;
use Modules\Flight\Events\FlightBookingCancelled;
use Modules\Flight\Events\FlightBookingCreated;
use Modules\Flight\Events\FlightBookingRescheduled;
use Modules\Flight\Events\FlightHoldCreated;
use Modules\Flight\Events\FlightHoldExpired;
use Modules\Flight\Events\FlightPaymentConfirmed;
use Modules\Flight\Events\FlightPaymentFailed;
use Modules\Flight\Events\FlightPaymentInitiated;
use Modules\Flight\Events\FlightPnrGenerated;
use Modules\Flight\Events\FlightRefundCompleted;
use Modules\Flight\Events\FlightRefundInitiated;
use Modules\Flight\Events\FlightTicketFailed;
use Modules\Flight\Events\FlightTicketIssued;
use Modules\Flight\Events\FlightWalletDebited;
use Modules\Flight\Events\FlightWalletRefunded;
use Modules\Flight\Models\FlightBooking;
use Modules\Flight\Services\Notification\FlightAlertRecipients;
use Modules\Flight\Services\Notification\FlightNotificationService;
use Throwable;

class FlightNotificationSubscriber
{
    public function __construct(
        protected FlightNotificationService $notificationService
    ) {}

    public function handleBookingCreated(FlightBookingCreated $event): void
    {
        try {
            $booking = $event->booking;
            $this->notificationService->dispatchNotification(
                event:      FlightNotificationEvent::BOOKING_CREATED,
                recipients: [
                    'email'    => $booking->contact_email,
                    'phone'    => $booking->contact_phone,
                    'whatsapp' => $booking->contact_phone,
                ],
                template:   'booking_confirmation',
                data:       $this->extractBookingPayload($booking),
                booking:    $booking,
                channels:   ['email', 'sms', 'whatsapp']
            );
        } catch (Throwable $e) {
            Log::warning('Subscriber error on booking created notification', ['error' => $e->getMessage()]);
        }
    }

    public function handlePaymentInitiated(FlightPaymentInitiated $event): void
    {
        try {
            $booking = $event->booking;
            $payment = $event->payment;
            $this->notificationService->dispatchNotification(
                event:      FlightNotificationEvent::PAYMENT_INITIATED,
                recipients: ['email' => $booking->contact_email, 'phone' => $booking->contact_phone],
                template:   'payment_initiated',
                data:       array_merge($this->extractBookingPayload($booking), [
                    'amount'            => $payment->amount,
                    'payment_reference' => $payment->payment_reference,
                ]),
                booking:    $booking,
                channels:   ['email']
            );
        } catch (Throwable $e) {
            Log::warning('Subscriber error on payment initiated notification', ['error' => $e->getMessage()]);
        }
    }

    public function handlePaymentConfirmed(FlightPaymentConfirmed $event): void
    {
        try {
            $booking = $event->booking;
            $payment = $event->payment;
            $this->notificationService->dispatchNotification(
                event:      FlightNotificationEvent::PAYMENT_SUCCESS,
                recipients: [
                    'email'    => $booking->contact_email,
                    'phone'    => $booking->contact_phone,
                    'whatsapp' => $booking->contact_phone,
                ],
                template:   'payment_success',
                data:       array_merge($this->extractBookingPayload($booking), [
                    'amount'            => $payment->amount,
                    'payment_reference' => $payment->payment_reference,
                ]),
                booking:    $booking,
                channels:   ['email', 'sms', 'whatsapp']
            );
        } catch (Throwable $e) {
            Log::warning('Subscriber error on payment confirmed notification', ['error' => $e->getMessage()]);
        }

        $this->notifyOwnerOfBooking($event->booking, (float) $event->payment->amount);
    }

    /** Tell the business that a customer has just booked and paid. */
    protected function notifyOwnerOfBooking(FlightBooking $booking, float $amount): void
    {
        try {
            $payload = array_merge($this->extractBookingPayload($booking), [
                'amount'          => $amount,
                'customer_name'   => $booking->contact_name,
                'customer_email'  => $booking->contact_email,
                'customer_phone'  => $booking->contact_phone,
                'passenger_count' => max(1, (int) $booking->pax_count_adult + (int) $booking->pax_count_child + (int) $booking->pax_count_infant),
                'status'          => $booking->booking_status?->label() ?? '',
            ]);
            // A B2B booking: the agency sees which agent made it.
            $agent = FlightAlertRecipients::bookingAgent($booking);
            if ($agent) {
                $payload['agent_name'] = $agent['name'];
            }

            $agencyEmails = $this->ownerAlertEmails($booking);
            foreach ($agencyEmails as $email) {
                $this->notificationService->dispatchNotification(
                    event:      FlightNotificationEvent::OWNER_BOOKING_ALERT,
                    recipients: ['email' => $email],
                    template:   'owner_booking_alert',
                    data:       $payload,
                    booking:    $booking,
                    channels:   ['email']
                );
            }

            // The agent who made it: their own booking only (the customer's
            // confirmation goes to the contact on the booking, not to them).
            if ($agent && $agent['email'] && ! in_array($agent['email'], $agencyEmails, true)) {
                $this->notificationService->dispatchNotification(
                    event:      FlightNotificationEvent::AGENT_BOOKING_ALERT,
                    recipients: ['email' => $agent['email']],
                    template:   'agent_booking_alert',
                    data:       $payload,
                    booking:    $booking,
                    channels:   ['email']
                );
            }
        } catch (Throwable $e) {
            Log::warning('Subscriber error on owner booking alert', ['error' => $e->getMessage()]);
        }
    }

    /**
     * Tell the business that a customer asked for extra baggage. The agent
     * quotes and collects the charge offline, so the alert carries who to
     * call and how much each passenger needs. Sent by SendFlightExtraBaggageAlertJob.
     */
    public function notifyOwnerOfExtraBaggage(FlightBooking $booking): void
    {
        $requests = $booking->ancillaries->where('code', 'BAG-OFFLINE-CUSTOM');
        if ($requests->isEmpty()) {
            return;
        }

        // "RAMA CHANDRA +10 kg, SITA DEVI +5 kg"
        $baggage = $requests->map(function ($ancillary) {
            $kg = rtrim(rtrim(number_format((float) data_get($ancillary->meta, 'extra_kg', 0), 1, '.', ''), '0'), '.');
            $name = trim(($ancillary->passenger?->first_name ?? '') . ' ' . ($ancillary->passenger?->last_name ?? '')) ?: 'Passenger';

            return "{$name} +{$kg} kg";
        })->implode(', ');

        $payload = array_merge($this->extractBookingPayload($booking), [
            'customer_name'  => $booking->contact_name ?: 'Customer',
            'customer_email' => $booking->contact_email,
            'customer_phone' => $booking->contact_phone ?: '—',
            'extra_baggage'  => $baggage,
        ]);

        try {
            foreach ($this->ownerAlertEmails($booking) as $email) {
                $this->notificationService->dispatchNotification(
                    event:      FlightNotificationEvent::OWNER_EXTRA_BAGGAGE_REQUEST,
                    recipients: ['email' => $email],
                    template:   'owner_extra_baggage_request',
                    data:       $payload,
                    booking:    $booking,
                    channels:   ['email']
                );
            }
        } catch (Throwable $e) {
            Log::warning('Extra baggage owner email failed', ['booking' => $booking->booking_reference, 'error' => $e->getMessage()]);
        }

        if (! $booking->tenant_id) {
            return;
        }
        // Real WhatsApp through the tenant's own provider (Settings → WhatsApp),
        // using the approved "flight_extra_baggage_request" template.
        $whatsApp = app(\Modules\Notification\Services\Channels\WhatsAppChannel::class);
        foreach ($this->ownerAlertWhatsAppNumbers($booking) as $number) {
            try {
                $whatsApp->send($number, [
                    'tenant_id'   => (int) $booking->tenant_id,
                    'audience'    => 'flight_owner_alert',
                    'campaign_id' => "flight-extra-baggage:{$booking->id}:{$number}",
                    'template'    => 'flight_extra_baggage_request',
                    'parameters'  => [
                        'booking_reference' => $payload['booking_reference'],
                        'customer_name'     => $payload['customer_name'],
                        'customer_phone'    => $payload['customer_phone'],
                        'flight'            => "{$payload['flight_number']} {$payload['origin']}-{$payload['destination']}",
                        'travel_date'       => $payload['departure'] ?: 'As per itinerary',
                        'extra_baggage'     => $baggage,
                    ],
                ]);
            } catch (Throwable $e) {
                Log::warning('Extra baggage owner WhatsApp failed', ['booking' => $booking->booking_reference, 'error' => $e->getMessage()]);
            }
        }
    }

    /**
     * Owner WhatsApp numbers from Booking Settings ("booking alert WhatsApp
     * numbers"), digits only with country code.
     *
     * @return string[]
     */
    protected function ownerAlertWhatsAppNumbers(FlightBooking $booking): array
    {
        $tenant = \Modules\Saas\Models\Tenant::query()->withoutGlobalScopes()->find($booking->tenant_id);
        $numbers = (array) data_get($tenant?->settings, 'flight_booking.booking_alert_whatsapp_numbers', []);

        return array_values(array_unique(array_filter(
            array_map(fn ($number) => preg_replace('/\D+/', '', (string) $number), $numbers),
            fn (string $number) => strlen($number) >= 10 && strlen($number) <= 15,
        )));
    }

    /**
     * The agency's own addresses ("booking alert emails", else its contact
     * email, else its staff), never a B2B agent's: see FlightAlertRecipients.
     *
     * @return string[]
     */
    protected function ownerAlertEmails(FlightBooking $booking): array
    {
        return FlightAlertRecipients::agency($booking->tenant_id ? (int) $booking->tenant_id : null);
    }

    public function handlePaymentFailed(FlightPaymentFailed $event): void
    {
        try {
            $booking = $event->booking;
            $payment = $event->payment;
            $email = $booking?->contact_email;
            $phone = $booking?->contact_phone;

            if ($booking) {
                $this->notificationService->dispatchNotification(
                    event:      FlightNotificationEvent::PAYMENT_FAILED,
                    recipients: ['email' => $email, 'phone' => $phone],
                    template:   'payment_failure',
                    data:       array_merge($this->extractBookingPayload($booking), [
                        'amount' => $payment->amount,
                        'reason' => $event->reason,
                    ]),
                    booking:    $booking,
                    channels:   ['email', 'sms']
                );
            }
        } catch (Throwable $e) {
            Log::warning('Subscriber error on payment failed notification', ['error' => $e->getMessage()]);
        }
    }

    public function handlePnrGenerated(FlightPnrGenerated $event): void
    {
        try {
            $booking = $event->booking;
            $this->notificationService->dispatchNotification(
                event:      FlightNotificationEvent::PNR_GENERATED,
                recipients: [
                    'email'    => $booking->contact_email,
                    'phone'    => $booking->contact_phone,
                    'whatsapp' => $booking->contact_phone,
                ],
                template:   'pnr_generated',
                data:       array_merge($this->extractBookingPayload($booking), [
                    'pnr' => $event->pnr,
                ]),
                booking:    $booking,
                channels:   ['email', 'sms', 'whatsapp']
            );
        } catch (Throwable $e) {
            Log::warning('Subscriber error on pnr generated notification', ['error' => $e->getMessage()]);
        }
    }

    public function handleTicketIssued(FlightTicketIssued $event): void
    {
        try {
            $booking = $event->booking;
            $tickets = $event->tickets;
            $firstTicket = $tickets[0] ?? null;

            $this->notificationService->dispatchNotification(
                event:      FlightNotificationEvent::TICKET_ISSUED,
                recipients: [
                    'email'    => $booking->contact_email,
                    'phone'    => $booking->contact_phone,
                    'whatsapp' => $booking->contact_phone,
                ],
                template:   'ticket_issued',
                data:       array_merge($this->extractBookingPayload($booking), [
                    'ticket_number'     => $firstTicket?->ticket_number ?? 'N/A',
                    'eticket_reference' => $firstTicket?->e_ticket_number ?? 'N/A',
                ]),
                booking:    $booking,
                channels:   ['email', 'sms', 'whatsapp']
            );

            // A B2B booking: the agent who made it hears too (their traveller's
            // contact is on the booking, not theirs), with the same e-ticket.
            $agentEmail = (string) (FlightAlertRecipients::bookingAgent($booking)['email'] ?? '');
            if ($agentEmail !== '' && strcasecmp($agentEmail, (string) $booking->contact_email) !== 0) {
                $this->notificationService->dispatchNotification(
                    event:      FlightNotificationEvent::TICKET_ISSUED,
                    recipients: ['email' => $agentEmail],
                    template:   'ticket_issued',
                    data:       array_merge($this->extractBookingPayload($booking), [
                        'ticket_number'     => $firstTicket?->ticket_number ?? 'N/A',
                        'eticket_reference' => $firstTicket?->e_ticket_number ?? 'N/A',
                    ]),
                    booking:    $booking,
                    channels:   ['email']
                );
            }
        } catch (Throwable $e) {
            Log::warning('Subscriber error on ticket issued notification', ['error' => $e->getMessage()]);
        }
    }

    public function handleTicketFailed(FlightTicketFailed $event): void
    {
        try {
            $booking = $event->booking;
            $this->notificationService->dispatchNotification(
                event:      FlightNotificationEvent::TICKET_FAILED,
                recipients: ['email' => $booking->contact_email, 'phone' => $booking->contact_phone],
                template:   'ticket_failed',
                data:       array_merge($this->extractBookingPayload($booking), [
                    'reason' => $event->reason,
                ]),
                booking:    $booking,
                channels:   ['email', 'sms']
            );
        } catch (Throwable $e) {
            Log::warning('Subscriber error on ticket failed notification', ['error' => $e->getMessage()]);
        }
    }

    public function handleHoldCreated(FlightHoldCreated $event): void
    {
        try {
            $hold = $event->hold;
            $meta = $hold->meta ?? [];
            $this->notificationService->dispatchNotification(
                event:      FlightNotificationEvent::HOLD_CREATED,
                // No contact on the hold (e.g. an agent's seat lock): nothing is sent.
                recipients: ['email' => $meta['contact_email'] ?? null, 'phone' => $meta['contact_phone'] ?? null],
                template:   'hold_created',
                data:       [
                    'booking_reference' => $hold->reference ?? $hold->hold_id,
                    'flight_number'     => $meta['flight_number'] ?? 'Flight',
                    'origin'            => $meta['origin'] ?? '',
                    'destination'       => $meta['destination'] ?? '',
                    'quantity'          => $hold->quantity,
                    'expires_at'        => (string) $hold->expires_at,
                ],
                booking:    null,
                tenantId:   $hold->tenant_id,
                channels:   ['email', 'sms']
            );
        } catch (Throwable $e) {
            Log::warning('Subscriber error on hold created notification', ['error' => $e->getMessage()]);
        }
    }

    public function handleHoldExpired(FlightHoldExpired $event): void
    {
        try {
            $hold = $event->hold;
            $meta = $hold->meta ?? [];
            $this->notificationService->dispatchNotification(
                event:      FlightNotificationEvent::HOLD_EXPIRED,
                // No contact on the hold (e.g. an agent's seat lock): nothing is sent.
                recipients: ['email' => $meta['contact_email'] ?? null, 'phone' => $meta['contact_phone'] ?? null],
                template:   'hold_expiry',
                data:       [
                    'booking_reference' => $hold->reference ?? $hold->hold_id,
                    'flight_number'     => $meta['flight_number'] ?? 'Flight',
                    'status'            => 'EXPIRED',
                ],
                booking:    null,
                tenantId:   $hold->tenant_id,
                channels:   ['email', 'sms']
            );
        } catch (Throwable $e) {
            Log::warning('Subscriber error on hold expired notification', ['error' => $e->getMessage()]);
        }
    }

    public function handleBookingCancelled(FlightBookingCancelled $event): void
    {
        try {
            $booking = $event->booking;
            $refund = $event->refund;
            // We could not seat them (see FlightPnrAllocationService): send the
            // "sold out, full refund" email instead of a normal cancellation.
            $soldOut = str_starts_with((string) $booking->cancellation_reason, FlightBooking::SOLD_OUT_REASON_PREFIX);
            $reason = $soldOut
                ? substr((string) $booking->cancellation_reason, strlen(FlightBooking::SOLD_OUT_REASON_PREFIX))
                : ($refund?->reason ?? 'Cancelled');
            $this->notificationService->dispatchNotification(
                event:      $soldOut ? FlightNotificationEvent::BOOKING_SOLD_OUT : FlightNotificationEvent::BOOKING_CANCELLED,
                recipients: [
                    'email'    => $booking->contact_email,
                    'phone'    => $booking->contact_phone,
                    'whatsapp' => $booking->contact_phone,
                ],
                template:   $soldOut ? 'booking_sold_out' : 'cancellation_confirmation',
                data:       array_merge($this->extractBookingPayload($booking), [
                    'refund_amount' => $refund?->refund_amount ?? 0.00,
                    'reason'        => $reason,
                ]),
                booking:    $booking,
                channels:   ['email', 'sms', 'whatsapp']
            );
        } catch (Throwable $e) {
            Log::warning('Subscriber error on booking cancelled notification', ['error' => $e->getMessage()]);
        }
    }

    public function handleRefundInitiated(FlightRefundInitiated $event): void
    {
        try {
            $booking = $event->booking;
            $refund = $event->refund;
            $this->notificationService->dispatchNotification(
                event:      FlightNotificationEvent::REFUND_INITIATED,
                recipients: ['email' => $booking->contact_email, 'phone' => $booking->contact_phone],
                template:   'refund_initiated',
                data:       array_merge($this->extractBookingPayload($booking), [
                    'refund_amount'     => $refund->refund_amount,
                    'eticket_reference' => $refund->refund_reference,
                ]),
                booking:    $booking,
                channels:   ['email', 'sms']
            );
        } catch (Throwable $e) {
            Log::warning('Subscriber error on refund initiated notification', ['error' => $e->getMessage()]);
        }
    }

    public function handleRefundCompleted(FlightRefundCompleted $event): void
    {
        try {
            $booking = $event->booking;
            $refund = $event->refund;
            $this->notificationService->dispatchNotification(
                event:      FlightNotificationEvent::REFUND_COMPLETED,
                recipients: [
                    'email'    => $booking->contact_email,
                    'phone'    => $booking->contact_phone,
                    'whatsapp' => $booking->contact_phone,
                ],
                template:   'refund_completed',
                data:       array_merge($this->extractBookingPayload($booking), [
                    'refund_amount'     => $refund->refund_amount,
                    'eticket_reference' => $refund->refund_reference,
                ]),
                booking:    $booking,
                channels:   ['email', 'sms', 'whatsapp']
            );
        } catch (Throwable $e) {
            Log::warning('Subscriber error on refund completed notification', ['error' => $e->getMessage()]);
        }
    }

    public function handleBookingRescheduled(FlightBookingRescheduled $event): void
    {
        try {
            $booking = $event->booking;
            $amendment = $event->amendment;
            $this->notificationService->dispatchNotification(
                event:      FlightNotificationEvent::RESCHEDULE_COMPLETED,
                recipients: [
                    'email'    => $booking->contact_email,
                    'phone'    => $booking->contact_phone,
                    'whatsapp' => $booking->contact_phone,
                ],
                template:   'reschedule_confirmation',
                data:       array_merge($this->extractBookingPayload($booking), [
                    'pnr'           => $booking->pnr,
                    'reschedule_id' => $amendment->amendment_id ?? $amendment->id,
                ]),
                booking:    $booking,
                channels:   ['email', 'sms', 'whatsapp']
            );
        } catch (Throwable $e) {
            Log::warning('Subscriber error on booking rescheduled notification', ['error' => $e->getMessage()]);
        }
    }

    public function handleWalletDebited(FlightWalletDebited $event): void
    {
        try {
            $txn = $event->transaction;
            $wallet = $event->wallet;
            $recipients = $this->walletOwnerContact($wallet);
            if ($recipients === null) {
                return;
            }

            $this->notificationService->dispatchNotification(
                event:      FlightNotificationEvent::WALLET_DEBITED,
                recipients: $recipients,
                template:   'wallet_debited',
                data:       [
                    'booking_reference' => $txn->reference,
                    'amount'            => $txn->amount,
                    'currency'          => $txn->currency,
                    'transaction_id'    => $txn->transaction_id,
                ],
                booking:    null,
                tenantId:   $wallet->tenant_id,
                channels:   ['email', 'sms']
            );
        } catch (Throwable $e) {
            Log::warning('Subscriber error on wallet debited notification', ['error' => $e->getMessage()]);
        }
    }

    public function handleWalletRefunded(FlightWalletRefunded $event): void
    {
        try {
            $txn = $event->transaction;
            $wallet = $event->wallet;
            $recipients = $this->walletOwnerContact($wallet);
            if ($recipients === null) {
                return;
            }

            $this->notificationService->dispatchNotification(
                event:      FlightNotificationEvent::WALLET_REFUNDED,
                recipients: $recipients,
                template:   'wallet_refunded',
                data:       [
                    'booking_reference' => $txn->reference,
                    'refund_amount'     => $txn->amount,
                    'currency'          => $txn->currency,
                    'transaction_id'    => $txn->transaction_id,
                ],
                booking:    null,
                tenantId:   $wallet->tenant_id,
                channels:   ['email', 'sms']
            );
        } catch (Throwable $e) {
            Log::warning('Subscriber error on wallet refunded notification', ['error' => $e->getMessage()]);
        }
    }

    /**
     * Who a wallet belongs to, by its owner type and within its own agency:
     * an agent's or distributor's email/phone, or the agency's onboarding
     * contact for the agency's own wallet. Null when there is no real contact,
     * so the message is skipped rather than sent to someone else or to a
     * placeholder address.
     *
     * @return array{email: ?string, phone: ?string}|null
     */
    protected function walletOwnerContact($wallet): ?array
    {
        $type = strtoupper((string) (is_object($wallet->owner_type) ? $wallet->owner_type->value : $wallet->owner_type));
        $ownerId = (int) $wallet->owner_id;
        if ($ownerId <= 0) {
            return null;
        }

        $owner = match ($type) {
            'AGENT' => DB::table('flight_agents')->where('id', $ownerId)->where('tenant_id', $wallet->tenant_id)->first(['email', 'phone']),
            'DISTRIBUTOR' => DB::table('flight_distributors')->where('id', $ownerId)->where('tenant_id', $wallet->tenant_id)->first(['email', 'phone']),
            'TENANT' => DB::table('tenants')->where('id', $ownerId)->first(['contact_email as email', 'contact_phone as phone']),
            default => null,
        };
        // Older partner wallets were keyed by the partner's login: only when no
        // agent/distributor has that id in this agency, that agency's user.
        if (! $owner && in_array($type, ['AGENT', 'DISTRIBUTOR'], true)) {
            $owner = DB::table('users')->where('id', $ownerId)->where('tenant_id', $wallet->tenant_id)->first(['email', 'phone']);
        }

        $email = trim((string) ($owner->email ?? '')) ?: null;
        $phone = trim((string) ($owner->phone ?? '')) ?: null;

        return ($email || $phone) ? ['email' => $email, 'phone' => $phone] : null;
    }

    public function subscribe(Dispatcher $events): array
    {
        return [
            FlightBookingCreated::class     => 'handleBookingCreated',
            FlightPaymentInitiated::class   => 'handlePaymentInitiated',
            FlightPaymentConfirmed::class   => 'handlePaymentConfirmed',
            FlightPaymentFailed::class      => 'handlePaymentFailed',
            FlightPnrGenerated::class       => 'handlePnrGenerated',
            FlightTicketIssued::class       => 'handleTicketIssued',
            FlightTicketFailed::class       => 'handleTicketFailed',
            FlightHoldCreated::class        => 'handleHoldCreated',
            FlightHoldExpired::class        => 'handleHoldExpired',
            FlightBookingCancelled::class   => 'handleBookingCancelled',
            FlightRefundInitiated::class    => 'handleRefundInitiated',
            FlightRefundCompleted::class    => 'handleRefundCompleted',
            FlightBookingRescheduled::class => 'handleBookingRescheduled',
            FlightWalletDebited::class      => 'handleWalletDebited',
            FlightWalletRefunded::class     => 'handleWalletRefunded',
        ];
    }

    protected function extractBookingPayload(FlightBooking $booking): array
    {
        $inv = $booking->flightInventory;

        return [
            'booking_reference' => $booking->booking_reference,
            'pnr'               => $booking->pnr ?? 'PENDING',
            'passenger_name'    => $booking->contact_name ?? 'Valued Customer',
            'contact_name'      => $booking->contact_name,
            'flight_number'     => $inv?->flight_number ?? 'Flight',
            'origin'            => $inv?->originAirport?->iata_code ?? 'DEP',
            'destination'       => $inv?->destinationAirport?->iata_code ?? 'ARR',
            'departure'         => $this->departureLabel($booking),
            'amount'            => (float) $booking->total_amount,
            'currency'          => $booking->currency ?: 'INR',
        ];
    }

    /**
     * "Tue, 27 Oct 2026 · 02:56" from the booked itinerary. Inventory only
     * holds the recurring time of day, so it is the fallback.
     */
    protected function departureLabel(FlightBooking $booking): string
    {
        $itinerary = (array) ($booking->itinerary ?? []);
        $date = $itinerary['departure_date'] ?? data_get($itinerary, 'departure.date');
        $time = $itinerary['departure_time'] ?? data_get($itinerary, 'departure.time') ?? $booking->flightInventory?->departure_time;

        try {
            $when = $date ? \Illuminate\Support\Carbon::parse(trim($date . ' ' . ($time ?? ''))) : null;
        } catch (Throwable) {
            $when = null;
        }

        if ($when) {
            return $time ? $when->format('D, d M Y · H:i') : $when->format('D, d M Y');
        }

        return $time ? substr((string) $time, 0, 5) : '';
    }
}
