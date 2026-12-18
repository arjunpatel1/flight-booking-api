<?php

namespace Modules\Flight\Http\Controllers\Api\V1;

use DomainException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\Core\Http\Controllers\Controller;
use Modules\Flight\Services\Booking\FlightBookingService;
use Modules\Flight\Services\Booking\FlightPnrAllocationService;
use Modules\Flight\Models\FlightBooking;
use Modules\Flight\Models\FlightCustomer;
use Modules\Saas\Models\Tenant;
use Modules\Support\ApiResponse;
use Modules\User\Models\User;

class FlightBookingController extends Controller
{
    /** Traveller names: letters, spaces, dots, hyphens and apostrophes, as on a ticket. */
    private const TRAVELLER_RULE_MESSAGES = [
        'passengers.*.first_name.regex' => 'Traveller first names can only have letters, spaces, dots, hyphens and apostrophes.',
        'passengers.*.last_name.regex'  => 'Traveller last names can only have letters, spaces, dots, hyphens and apostrophes.',
        'contact_phone.regex'           => 'The contact phone number should have 10 to 15 digits.',
    ];

    public function __construct(
        protected FlightBookingService $bookingService
    ) {}

    protected function resolveTenant(Request $request): ?Tenant
    {
        $tenantId = $request->user()?->tenant_id ?? auth()->user()?->tenant_id;
        if (! $tenantId && $request->hasHeader('X-Tenant-ID')) {
            $tenantId = (int) $request->header('X-Tenant-ID');
        }
        if (! $tenantId && $request->filled('tenant_id')) {
            $tenantId = (int) $request->input('tenant_id');
        }

        if ($tenantId) {
            return Tenant::find($tenantId);
        }

        return null;
    }

    /**
     * Create a new flight booking from a valid fare quote.
     * POST /api/v1/flight/bookings
     */
    public function createBooking(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'quote_id'                             => 'required_without:quote_reference|string',
            'total_amount'                         => 'nullable|numeric',
            'currency'                             => 'nullable|string|max:10',
            'flight_inventory_id'                  => 'nullable',
            'flight_fare_id'                       => 'nullable',
            'quote_reference'                      => 'nullable|string',
            ...$this->travellerAndContactRules(),
        ], self::TRAVELLER_RULE_MESSAGES);

        $validated['meta'] = $this->publicMeta($validated);

        return $this->createBookingFrom($request, $validated);
    }

    /**
     * The only notes a public booking may carry: the coupon code and the
     * automatic discount. Agent, commission and channel details are set by the
     * B2B endpoints alone; a wallet payment would otherwise credit a
     * commission the booker wrote here themselves.
     */
    private function publicMeta(array $validated): array
    {
        return collect((array) ($validated['meta'] ?? []))
            ->only(['flight_offer_code', 'flight_discount_id'])
            ->all();
    }

    /** Passengers, contact and options: the same for a single booking and a trip. */
    private function travellerAndContactRules(): array
    {
        return [
            'passengers'                           => 'required|array|min:1',
            'passengers.*.first_name'              => 'required|string|max:100|regex:/^[A-Za-z][A-Za-z .\'\-]*$/',
            'passengers.*.last_name'               => 'required|string|max:100|regex:/^[A-Za-z][A-Za-z .\'\-]*$/',
            'passengers.*.title'                   => 'nullable|string|max:20',
            'passengers.*.passenger_type'          => 'nullable|string|in:ADULT,CHILD,INFANT,adult,child,infant',
            'passengers.*.date_of_birth'           => 'nullable|date',
            'passengers.*.gender'                  => 'nullable|string',
            'passengers.*.nationality'             => 'nullable|string|max:10',
            'passengers.*.passport_number'         => 'nullable|string|max:50',
            'passengers.*.passport_expiry'         => 'nullable|date',
            'passengers.*.passport_country'        => 'nullable|string|max:10',
            'passengers.*.is_international'        => 'nullable|boolean',
            'passengers.*.seat_preference'         => 'nullable|string|max:50',
            'passengers.*.meal_preference'         => 'nullable|string|max:50',
            'passengers.*.frequent_flyer_number'   => 'nullable|string|max:50',
            'passengers.*.contact_email'           => 'nullable|email|max:150',
            'passengers.*.contact_phone'           => 'nullable|string|max:50',
            // Extra baggage the customer asked for, paid offline to the agent.
            'passengers.*.extra_baggage_kg'        => 'nullable|numeric|min:1|max:100',
            'contact_name'                         => 'nullable|string|max:150',
            'contact_email'                        => 'nullable|email|max:150',
            'contact_phone'                        => 'nullable|string|max:50|regex:/^\+?[0-9 ()\-]{10,20}$/',
            'is_international'                     => 'nullable|boolean',
            'idempotency_key'                      => 'nullable|string|max:100',
            'meta'                                 => 'nullable|array',
        ];
    }

    /**
     * Round trip / multi city: one booking per flight, created together and
     * linked by a trip reference. Each booking gets its own guest access token.
     * POST /api/v1/flight/trips
     */
    public function createTripBooking(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'legs'            => 'required|array|min:2|max:5',
            'legs.*.quote_id' => 'required|string|distinct',
            ...$this->travellerAndContactRules(),
        ], self::TRAVELLER_RULE_MESSAGES);

        try {
            $tenant = $this->resolveTenant($request);
            $shared = collect($validated)->except('legs')->all();
            $shared['meta'] = $this->publicMeta($validated);
            $customer = $request->user('sanctum');
            if ($customer instanceof FlightCustomer) {
                $shared['flight_customer_id'] = $customer->id;
            }
            $authenticatedUser = $request->user();
            $user = $authenticatedUser instanceof User ? $authenticatedUser : null;

            $trip = $this->bookingService->createTripBookings($validated['legs'], $shared, $tenant, $user);

            return ApiResponse::created([
                'trip_reference' => $trip['trip_reference'],
                'total_amount'   => round((float) $trip['bookings']->sum(fn (FlightBooking $b) => (float) $b->total_amount), 2),
                'currency'       => $trip['bookings']->first()?->currency ?? 'INR',
                'bookings'       => $trip['bookings']->map(fn (FlightBooking $booking) => [
                    'booking_reference'   => $booking->booking_reference,
                    // Shown only here; the guest sends it back as X-Booking-Token.
                    'access_token'        => $booking->issueAccessToken(),
                    'id'                  => $booking->id,
                    'trip_leg'            => $booking->trip_leg,
                    'booking_status'      => $booking->booking_status->value,
                    'payment_status'      => $booking->payment_status->value,
                    'manual_pnr_required' => $booking->manual_pnr_required,
                    'pnr'                 => $booking->pnr,
                    'total_amount'        => (float) $booking->total_amount,
                    'currency'            => $booking->currency,
                    'itinerary'           => $booking->itinerary,
                    'fare_snapshot'       => $booking->fare_snapshot,
                    'passengers'          => $booking->passengers->map(fn ($p) => [
                        'id'             => $p->id,
                        'passenger_type' => $p->passenger_type->value,
                        'full_name'      => $p->full_name,
                    ])->values(),
                ])->values(),
            ], 'Trip booked. Pay once to confirm every flight.');
        } catch (DomainException $e) {
            return ApiResponse::errors(null, $e->getMessage(), 422);
        } catch (\Throwable $e) {
            report($e);

            return ApiResponse::errors(null, 'Unable to create the trip booking. Please try again.', 500);
        }
    }

    private function createBookingFrom(Request $request, array $validated): JsonResponse
    {
        try {
            $tenant = $this->resolveTenant($request);
            $customer = $request->user('sanctum');
            if ($customer instanceof FlightCustomer) {
                // Derive the account link from its verified bearer token, not client input.
                $validated['flight_customer_id'] = $customer->id;
            }
            $authenticatedUser = $request->user();
            $user = $authenticatedUser instanceof User ? $authenticatedUser : null;

            $booking = $this->bookingService->createBooking($validated, $tenant, $user);

            return ApiResponse::created([
                'booking_reference' => $booking->booking_reference,
                // Shown only here. A guest sends it back as X-Booking-Token to
                // pay for the booking and fetch its e-ticket.
                'access_token'      => $booking->issueAccessToken(),
                'id'                => $booking->id,
                'booking_status'    => $booking->booking_status->value,
                'status_label'      => $booking->booking_status->label(),
                'payment_status'    => $booking->payment_status->value,
                'payment_label'     => $booking->payment_status->label(),
                'manual_pnr_required' => $booking->manual_pnr_required,
                'total_amount'      => (float) $booking->total_amount,
                'currency'          => $booking->currency,
                'contact_name'      => $booking->contact_name,
                'contact_email'     => $booking->contact_email,
                'contact_phone'     => $booking->contact_phone,
                'pax_count_adult'   => $booking->pax_count_adult,
                'pax_count_child'   => $booking->pax_count_child,
                'pax_count_infant'  => $booking->pax_count_infant,
                'quote_reference'   => $booking->quote_reference,
                'hold_reference'    => $booking->hold_reference,
                'itinerary'         => $booking->itinerary,
                'fare_snapshot'     => $booking->fare_snapshot,
                'pricing_breakdown' => $booking->pricing_breakdown,
                'passengers'        => $booking->passengers->map(fn ($p) => [
                    'id'               => $p->id,
                    'passenger_type'   => $p->passenger_type->value,
                    'type_label'       => $p->passenger_type->label(),
                    'title'            => $p->title,
                    'first_name'       => $p->first_name,
                    'last_name'        => $p->last_name,
                    'full_name'        => $p->full_name,
                    'date_of_birth'    => $p->date_of_birth?->format('Y-m-d'),
                    'gender'           => $p->gender,
                    'nationality'      => $p->nationality,
                    'is_international' => $p->is_international,
                    'passport_number'  => $p->passport_number,
                    'passport_expiry'  => $p->passport_expiry?->format('Y-m-d'),
                    'seat_preference'  => $p->seat_preference,
                    'meal_preference'  => $p->meal_preference,
                ]),
                'created_at'        => $booking->created_at?->toIso8601String(),
            ]);;
        } catch (DomainException $e) {
            return ApiResponse::errors(null, $e->getMessage(), 422);
        } catch (\Throwable $e) {
            report($e);
            $errorBody = null;
            if (app()->environment('local')) {
                $errorBody = [
                    'type' => class_basename($e),
                    'database_code' => $e instanceof \Illuminate\Database\QueryException ? ($e->errorInfo[1] ?? null) : null,
                    'database_constraint' => ($e instanceof \Illuminate\Database\QueryException && preg_match('~CONSTRAINT `([^`]+)`~', (string) ($e->errorInfo[2] ?? ''), $matches)) ? $matches[1] : null,
                ];
            }
            return ApiResponse::errors($errorBody, 'Unable to create the booking. Please try again.', 500);
        }
    }

    /**
     * Get booking details by reference or numeric ID.
     * GET /api/v1/flight/bookings/{identifier}
     */
    public function getBooking(Request $request, string $identifier): JsonResponse
    {
        try {
            $tenant = $this->resolveTenant($request);
            $booking = $this->bookingService->getBooking($identifier, $tenant);

            // Round trip / multi city: the other flights booked and paid with this one.
            $tripBookings = $booking->trip_reference
                ? FlightBooking::query()
                    ->where('trip_reference', $booking->trip_reference)
                    ->where('tenant_id', $booking->tenant_id)
                    ->orderBy('trip_leg')
                    ->get(['booking_reference', 'trip_leg'])
                    ->map(fn (FlightBooking $leg) => ['booking_reference' => $leg->booking_reference, 'trip_leg' => $leg->trip_leg])
                    ->values()
                : [];

            return ApiResponse::success([
                'booking_reference' => $booking->booking_reference,
                'trip_reference'    => $booking->trip_reference,
                'trip_leg'          => $booking->trip_leg,
                'trip_bookings'     => $tripBookings,
                'id'                => $booking->id,
                'pnr'               => $booking->pnr,
                'tenant_id'         => $booking->tenant_id,
                'manual_pnr_required' => $booking->manual_pnr_required,
                'ticket_status'     => $booking->ticket_status?->value,
                'booking_status'    => $booking->booking_status->value,
                'status_label'      => $booking->booking_status->label(),
                'payment_status'    => $booking->payment_status->value,
                'payment_label'     => $booking->payment_status->label(),
                // Unpaid and its seat hold ran out (seat back on sale).
                'hold_expired'      => $booking->holdEnded(),
                'payment_reference' => $booking->payment_reference,
                'total_amount'      => (float) $booking->total_amount,
                'currency'          => $booking->currency,
                'contact_name'      => $booking->contact_name,
                'contact_email'     => $booking->contact_email,
                'contact_phone'     => $booking->contact_phone,
                'pax_count_adult'   => $booking->pax_count_adult,
                'pax_count_child'   => $booking->pax_count_child,
                'pax_count_infant'  => $booking->pax_count_infant,
                'quote_reference'   => $booking->quote_reference,
                'hold_reference'    => $booking->hold_reference,
                'itinerary'         => $booking->itinerary,
                'fare_snapshot'     => $booking->fare_snapshot,
                'pricing_breakdown' => $booking->pricing_breakdown,
                'confirmed_at'      => $booking->confirmed_at?->toIso8601String(),
                'cancelled_at'      => $booking->cancelled_at?->toIso8601String(),
                'cancellation_reason' => $booking->cancellation_reason,
                'passengers'        => $booking->passengers->map(fn ($p) => [
                    'id'               => $p->id,
                    'passenger_type'   => $p->passenger_type->value,
                    'type_label'       => $p->passenger_type->label(),
                    'title'            => $p->title,
                    'first_name'       => $p->first_name,
                    'last_name'        => $p->last_name,
                    'full_name'        => $p->full_name,
                    'date_of_birth'    => $p->date_of_birth?->format('Y-m-d'),
                    'gender'           => $p->gender,
                    'nationality'      => $p->nationality,
                    'is_international' => $p->is_international,
                    'passport_number'  => $p->passport_number,
                    'passport_expiry'  => $p->passport_expiry?->format('Y-m-d'),
                    'seat_preference'  => $p->seat_preference,
                    'meal_preference'  => $p->meal_preference,
                    'frequent_flyer_number' => $p->frequent_flyer_number,
                    'contact_email'    => $p->contact_email,
                    'contact_phone'    => $p->contact_phone,
                ]),
                'cancellation_fee'  => (float) $booking->cancellation_fee,
                'refunded_amount'   => (float) $booking->refunded_amount,
                'refunds'           => $booking->refunds()->latest('id')->get()->map(fn ($r) => self::refundPayload($r))->values(),
                'created_at'        => $booking->created_at?->toIso8601String(),
                'updated_at'        => $booking->updated_at?->toIso8601String(),
            ]);
        } catch (DomainException $e) {
            return ApiResponse::errors(null, $e->getMessage(), 404);
        } catch (\Throwable $e) {
            return ApiResponse::errors(null, $e->getMessage(), 500);
        }
    }

    /**
     * List bookings with search, filter, and tenant isolation.
     * GET /api/v1/flight/bookings
     */
    public function listBookings(Request $request): JsonResponse
    {
        $tenant = $this->resolveTenant($request);
        $filters = $request->only(['status', 'payment_status', 'search']);
        $perPage = (int) $request->input('per_page', 15);

        $paginator = $this->bookingService->listBookings($filters, $tenant, $perPage);

        return ApiResponse::success([
            'data'         => collect($paginator->items())->map(function ($b) {
                $itin = $b->itinerary;
                if (is_string($itin)) {
                    $itin = json_decode($itin, true);
                }

                $originCode = null;
                $destCode = null;
                $flightNumber = null;
                $airlineName = null;

                if (is_array($itin)) {
                    if (isset($itin['origin'])) {
                        $originCode = is_array($itin['origin']) ? ($itin['origin']['code'] ?? $itin['origin']['iata_code'] ?? $itin['origin']['city'] ?? null) : $itin['origin'];
                    }
                    if (isset($itin['destination'])) {
                        $destCode = is_array($itin['destination']) ? ($itin['destination']['code'] ?? $itin['destination']['iata_code'] ?? $itin['destination']['city'] ?? null) : $itin['destination'];
                    }
                    $flightNumber = $itin['flight_number'] ?? null;
                    if (isset($itin['airline'])) {
                        $airlineName = is_array($itin['airline']) ? ($itin['airline']['name'] ?? $itin['airline']['code'] ?? null) : $itin['airline'];
                    }
                }

                if (! $originCode || ! $destCode || ! $flightNumber) {
                    $inv = $b->flightInventory;
                    if ($inv) {
                        if ($inv->relationLoaded('originAirport') && $inv->originAirport) {
                            $originCode = $originCode ?: ($inv->originAirport->iata_code ?? $inv->originAirport->code);
                        }
                        if ($inv->relationLoaded('destinationAirport') && $inv->destinationAirport) {
                            $destCode = $destCode ?: ($inv->destinationAirport->iata_code ?? $inv->destinationAirport->code);
                        }
                        if ($inv->relationLoaded('airline') && $inv->airline) {
                            $airlineName = $airlineName ?: ($inv->airline->name ?? $inv->airline->code);
                        }
                        $flightNumber = $flightNumber ?: $inv->flight_number;
                    }
                }

                return [
                    'booking_reference' => $b->booking_reference,
                    // Round trip / multi city: flights booked and paid together share this.
                    'trip_reference'    => $b->trip_reference,
                    'trip_leg'          => $b->trip_leg,
                    'id'                => $b->id,
                    'pnr'               => $b->pnr,
                    'manual_pnr_required' => $b->manual_pnr_required,
                    'ticket_status'     => $b->ticket_status?->value,
                    'booking_status'    => $b->booking_status->value,
                    'status_label'      => $b->booking_status->label(),
                    'payment_status'    => $b->payment_status->value,
                    'payment_label'     => $b->payment_status->label(),
                    // Unpaid and its seat hold ran out (seat back on sale).
                    'hold_expired'      => $b->holdEnded(),
                    'total_amount'      => (float) $b->total_amount,
                    'currency'          => $b->currency,
                    'contact_name'      => $b->contact_name,
                    'contact_email'     => $b->contact_email,
                    'contact_phone'     => $b->contact_phone,
                    'pax_count'         => $b->passengers->count(),
                    'pax_count_adult'   => $b->pax_count_adult,
                    'pax_count_child'   => $b->pax_count_child,
                    'pax_count_infant'  => $b->pax_count_infant,
                    'itinerary'         => $b->itinerary,
                    'origin'            => $originCode ?: 'DEL',
                    'destination'       => $destCode ?: 'BOM',
                    'flight_number'     => $flightNumber ?: 'AI-Flight',
                    'airline_name'      => $airlineName ?: 'Air India',
                    'confirmed_at'      => $b->confirmed_at?->toIso8601String(),
                    'cancelled_at'      => $b->cancelled_at?->toIso8601String(),
                    'created_at'        => $b->created_at?->toIso8601String(),
                ];
            }),
            'current_page' => $paginator->currentPage(),
            'last_page'    => $paginator->lastPage(),
            'per_page'     => $paginator->perPage(),
            'total'        => $paginator->total(),
            // Summary cards count every booking matching the table's filters;
            // counting the current page client-side only saw the first rows.
            // Cards show every stage at once, so only the search narrows them
            // (a status filter would zero every other card).
            'summary'      => $this->bookingService->bookingSummary(array_intersect_key($filters, ['search' => true]), $tenant),
        ]);
    }

    /**
     * Lightweight status check for booking reference.
     * GET /api/v1/flight/bookings/{identifier}/status
     */
    public function bookingStatus(Request $request, string $identifier): JsonResponse
    {
        try {
            $tenant = $this->resolveTenant($request);
            $status = $this->bookingService->getBookingStatus($identifier, $tenant);

            return ApiResponse::success($status);
        } catch (DomainException $e) {
            return ApiResponse::errors(null, $e->getMessage(), 404);
        }
    }

    /** Assign the airline PNR to a paid internal booking awaiting manual entry. */
    public function assignPnr(Request $request, string $identifier): JsonResponse
    {
        $validated = $request->validate([
            'pnr' => ['required', 'string', 'max:50', 'regex:/^[A-Za-z0-9-]+$/'],
        ]);

        try {
            $booking = $this->bookingService->assignPnr(
                $identifier,
                $validated['pnr'],
                $this->resolveTenant($request),
            );
            // Same as assigning a PNR from the route: issue the ticket now. A
            // failure keeps the PNR and is saved on the booking for a retry.
            $ticketed = app(\Modules\Flight\Services\Booking\FlightPnrAllocationService::class)->issueTicket($booking);
            $booking = $booking->fresh();

            return ApiResponse::success([
                'booking_reference' => $booking->booking_reference,
                'pnr' => $booking->pnr,
                'booking_status' => $booking->booking_status->value,
                'status_label' => $booking->booking_status->label(),
                'payment_status' => $booking->payment_status->value,
                'ticket_status' => $booking->ticket_status?->value,
                'message' => $ticketed
                    ? 'PNR saved and the e-ticket was issued.'
                    : 'PNR saved, but the e-ticket could not be issued yet. Retry it from the booking.',
            ]);
        } catch (DomainException $e) {
            return ApiResponse::errors(null, $e->getMessage(), 422);
        } catch (\Throwable $e) {
            report($e);
            return ApiResponse::errors(null, 'Could not save the PNR for this booking.', 500);
        }
    }

    /**
     * Cancel a paid booking still waiting for a PNR because its seat could not
     * be secured: full refund and the "sold out" email.
     * POST /api/v1/flight/bookings/{identifier}/sold-out
     */
    public function markSoldOut(Request $request, string $identifier, FlightPnrAllocationService $pnrAllocation): JsonResponse
    {
        $tenant = $this->resolveTenant($request);
        $booking = FlightBooking::query()
            ->where(function ($query) use ($identifier): void {
                $query->where('booking_reference', $identifier);
                if (is_numeric($identifier)) {
                    $query->orWhere('id', (int) $identifier);
                }
            })
            ->when($tenant, fn ($query) => $query->where('tenant_id', $tenant->id))
            ->first();

        if (! $booking) {
            return ApiResponse::errors(null, 'Booking not found.', 404);
        }

        try {
            $result = $pnrAllocation->markSoldOut($booking, 'the flight was sold out before your seat could be confirmed.');
        } catch (DomainException $e) {
            return ApiResponse::errors(null, $e->getMessage(), 422);
        }

        return ApiResponse::success($result, 'Booking marked sold out. The customer gets a full refund and an email.');
    }

    /**
     * Check with Razorpay whether the money arrived; only then is the booking paid.
     * POST /api/v1/flight/bookings/{identifier}/confirm
     */
    public function confirmBooking(Request $request, string $identifier): JsonResponse
    {
        try {
            $tenant = $this->resolveTenant($request);
            $result = app(\Modules\Flight\Services\Payment\FlightPaymentService::class)
                ->confirmFromGateway($identifier, $tenant);
            $booking = $result['booking'];

            return ApiResponse::success([
                'paid'              => $result['paid'],
                'booking_reference' => $booking->booking_reference,
                'booking_status'    => $booking->booking_status->value,
                'payment_status'    => $booking->payment_status->value,
                'payment_reference' => $booking->payment_reference,
                'confirmed_at'      => $booking->confirmed_at?->toIso8601String(),
                'message'           => match (true) {
                    ! $result['paid'] => 'Razorpay shows no completed payment for this booking, so it was not marked as paid.',
                    $booking->booking_status === \Modules\Flight\Enums\BookingStatus::PNR_PENDING => 'Payment received. The booking is waiting for an administrator to assign its PNR.',
                    default => 'Payment received and the booking is confirmed.',
                },
            ]);
        } catch (DomainException $e) {
            return ApiResponse::errors(null, $e->getMessage(), 422);
        } catch (\Throwable $e) {
            return ApiResponse::errors(null, $e->getMessage(), 500);
        }
    }

    /**
     * Cancel a booking and release any held seats.
     * POST /api/v1/flight/bookings/{identifier}/cancel
     */
    public function cancelBooking(Request $request, string $identifier): JsonResponse
    {
        $validated = $request->validate([
            'reason' => 'nullable|string|max:500',
        ]);

        try {
            $tenant = $this->resolveTenant($request);
            $reason = $validated['reason'] ?? 'Customer request';
            $booking = $this->bookingService->cancelBooking($identifier, $reason, $tenant);
            $refund = $booking->refunds()->latest('id')->first();

            return ApiResponse::success([
                'booking_reference'   => $booking->booking_reference,
                'booking_status'      => $booking->booking_status->value,
                'payment_status'      => $booking->payment_status->value,
                'cancellation_reason' => $booking->cancellation_reason,
                'cancelled_at'        => $booking->cancelled_at?->toIso8601String(),
                'cancellation_fee'    => (float) $booking->cancellation_fee,
                'refund'              => $refund ? self::refundPayload($refund) : null,
                'message'             => $refund
                    ? 'Booking cancelled. Refund ' . strtolower($refund->status->value) . '.'
                    : 'Booking cancelled successfully.',
            ]);
        } catch (DomainException $e) {
            return ApiResponse::errors(null, $e->getMessage(), 422);
        } catch (\Throwable $e) {
            return ApiResponse::errors(null, $e->getMessage(), 500);
        }
    }

    /** Refund fields shown to staff on booking details and after cancelling. */
    public static function refundPayload(\Modules\Flight\Models\FlightRefund $refund): array
    {
        return [
            'id'                   => $refund->id,
            'refund_reference'     => $refund->refund_reference,
            'refund_type'          => $refund->refund_type,
            'refund_method'        => $refund->refund_method?->value,
            'status'               => $refund->status?->value,
            'original_amount'      => (float) $refund->original_amount,
            'cancellation_penalty' => (float) $refund->cancellation_penalty,
            'refund_amount'        => (float) $refund->refund_amount,
            'currency'             => $refund->currency,
            'gateway_refund_id'    => $refund->gateway_refund_id,
            'failure_reason'       => $refund->failure_reason,
            'applied_rule'         => data_get($refund->audit_meta, 'applied_rule'),
            'breakdown'            => data_get($refund->audit_meta, 'breakdown', []),
            'reason'               => $refund->reason,
            'processed_at'         => $refund->processed_at?->toIso8601String(),
            'created_at'           => $refund->created_at?->toIso8601String(),
        ];
    }

    /**
     * Update passenger details on an active booking.
     * PUT /api/v1/flight/bookings/{identifier}/passengers/{passengerId}
     */
    public function updatePassenger(Request $request, string $identifier, int $passengerId): JsonResponse
    {
        $validated = $request->validate([
            'title'                 => 'nullable|string|max:20',
            'first_name'            => 'nullable|string|max:100',
            'last_name'             => 'nullable|string|max:100',
            'date_of_birth'         => 'nullable|date',
            'gender'                => 'nullable|string',
            'nationality'           => 'nullable|string|max:10',
            'passport_number'       => 'nullable|string|max:50',
            'passport_expiry'       => 'nullable|date',
            'passport_country'      => 'nullable|string|max:10',
            'is_international'      => 'nullable|boolean',
            'seat_preference'       => 'nullable|string|max:50',
            'meal_preference'       => 'nullable|string|max:50',
            'frequent_flyer_number' => 'nullable|string|max:50',
            'contact_email'         => 'nullable|email|max:150',
            'contact_phone'         => 'nullable|string|max:50|regex:/^\+?[0-9 ()\-]{10,20}$/',
        ]);

        try {
            $tenant = $this->resolveTenant($request);
            $passenger = $this->bookingService->updatePassenger($identifier, $passengerId, $validated, $tenant);

            return ApiResponse::success([
                'id'               => $passenger->id,
                'booking_id'       => $passenger->booking_id,
                'passenger_type'   => $passenger->passenger_type->value,
                'full_name'        => $passenger->full_name,
                'first_name'       => $passenger->first_name,
                'last_name'        => $passenger->last_name,
                'passport_number'  => $passenger->passport_number,
                'seat_preference'  => $passenger->seat_preference,
                'meal_preference'  => $passenger->meal_preference,
                'message'          => 'Passenger details updated successfully.',
            ]);
        } catch (DomainException $e) {
            return ApiResponse::errors(null, $e->getMessage(), 422);
        } catch (\Throwable $e) {
            return ApiResponse::errors(null, $e->getMessage(), 500);
        }
    }
}
