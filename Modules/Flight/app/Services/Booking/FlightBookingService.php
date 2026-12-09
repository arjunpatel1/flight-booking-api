<?php

namespace Modules\Flight\Services\Booking;

use Carbon\Carbon;
use DomainException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Modules\Flight\Enums\AncillaryCategory;
use Modules\Flight\Enums\BookingStatus;
use Modules\Flight\Enums\HoldStatus;
use Modules\Flight\Enums\PassengerType;
use Modules\Flight\Enums\PaymentStatus;
use Modules\Flight\Jobs\SendFlightExtraBaggageAlertJob;
use Modules\Flight\Models\FlightBooking;
use Modules\Flight\Models\FlightBookingAncillary;
use Modules\Flight\Models\FlightBookingPassenger;
use Modules\Flight\Models\FlightFareQuote;
use Modules\Flight\Models\FlightHold;
use Modules\Flight\Models\FlightInventory;
use Modules\Flight\Models\FlightRoute;
use Modules\Flight\Services\Hold\FlightHoldService;
use Modules\Flight\Services\Ticketing\FlightTicketingService;
use Modules\Saas\Models\Tenant;
use Modules\User\Models\User;

class FlightBookingService
{
    public function __construct(
        protected FlightHoldService $holdService,
        protected FlightTicketingService $ticketingService
    ) {}

    /**
     * A round trip or multi-city trip: one booking per flight (each keeps its own
     * PNR, e-ticket, cancellation and refund), created together or not at all and
     * linked by one trip reference so they are paid in a single payment.
     *
     * @param  array<int, array{quote_id: string}>  $legs  in travel order
     * @param  array  $shared  contact, passengers and options used for every flight
     * @return array{trip_reference: string, bookings: \Illuminate\Support\Collection<int, FlightBooking>}
     */
    public function createTripBookings(array $legs, array $shared, ?Tenant $tenant = null, ?User $user = null): array
    {
        $legs = array_values($legs);
        if (count($legs) < 2 || count($legs) > 5) {
            throw new DomainException('A trip has 2 to 5 flights.');
        }

        $quoteIds = array_map(fn (array $leg) => (string) ($leg['quote_id'] ?? ''), $legs);
        if (in_array('', $quoteIds, true) || count(array_unique($quoteIds)) !== count($quoteIds)) {
            throw new DomainException('Each flight in the trip needs its own fare quote.');
        }

        // One key for the whole trip; each flight is stored as "<key>:<leg>".
        // A repeated request (double click, retry after a timeout) gets the
        // trip that was already created instead of a second set of bookings.
        $tripKey = trim((string) ($shared['idempotency_key'] ?? ''));

        // Discounts are per booking; splitting one across a trip's flights is not supported yet.
        unset($shared['meta']['flight_offer_code'], $shared['meta']['flight_discount_id'], $shared['idempotency_key']);

        if ($tripKey !== '') {
            $existingLead = FlightBooking::where('idempotency_key', $tripKey . ':1')
                ->forTenant($tenant?->id)
                ->first();
            if ($existingLead && $existingLead->trip_reference) {
                // Same rule as a single booking: only the same requester's
                // retry of the same trip gets it back.
                $sameQuote = $existingLead->quote
                    && hash_equals((string) $existingLead->quote->quote_id, (string) ($legs[0]['quote_id'] ?? ''));
                if (! $sameQuote || (int) ($existingLead->user_id ?? 0) !== (int) ($user?->id ?? $existingLead->quote?->user_id ?? 0)) {
                    throw new DomainException('This idempotency key was already used for a different booking. Use a new key.');
                }

                return [
                    'trip_reference' => $existingLead->trip_reference,
                    'bookings'       => FlightBooking::where('trip_reference', $existingLead->trip_reference)
                        ->forTenant($tenant?->id)
                        ->with(['passengers', 'quote', 'hold'])
                        ->orderBy('trip_leg')
                        ->get(),
                ];
            }
        }

        return DB::transaction(function () use ($legs, $shared, $tenant, $user, $tripKey) {
            do {
                $tripReference = 'TRP-' . strtoupper(Str::random(10));
            } while (FlightBooking::query()->where('trip_reference', $tripReference)->exists());

            $bookings = collect();
            foreach ($legs as $index => $leg) {
                $bookings->push($this->createBooking(array_merge($shared, [
                    'quote_id'       => $leg['quote_id'],
                    'trip_reference'  => $tripReference,
                    'trip_leg'        => $index + 1,
                    'idempotency_key' => $tripKey !== '' ? $tripKey . ':' . ($index + 1) : null,
                ]), $tenant, $user));
            }

            if ($bookings->pluck('tenant_id')->unique()->count() > 1) {
                throw new DomainException('All flights in a trip must be booked with the same agency.');
            }

            return ['trip_reference' => $tripReference, 'bookings' => $bookings];
        });
    }

    /**
     * Create a new booking from an existing immutable quote and passenger details.
     */
    public function createBooking(array $input, ?Tenant $tenant = null, ?User $user = null): FlightBooking
    {
        // 1. Idempotency Check
        if (! empty($input['idempotency_key'])) {
            $existing = FlightBooking::where('idempotency_key', $input['idempotency_key'])
                ->forTenant($tenant?->id)
                ->with(['passengers', 'quote', 'hold'])
                ->first();

            if ($existing) {
                // A retry gets its own booking back. A key is only a label the
                // client picks, so it must not hand someone else's booking (its
                // passengers and passports, and a fresh access token) to whoever
                // repeats it: the retry must be for the same quote, by the same
                // signed-in user (or a guest again).
                $sameQuote = $existing->quote
                    && hash_equals((string) $existing->quote->quote_id, (string) ($input['quote_id'] ?? $input['quote_reference'] ?? ''));
                // The booking was saved with the requester, or the quote's
                // owner for a guest (see $userId below), so compare the same.
                $sameRequester = (int) ($existing->user_id ?? 0) === (int) ($user?->id ?? $existing->quote?->user_id ?? 0);
                if (! $sameQuote || ! $sameRequester) {
                    throw new DomainException('This idempotency key was already used for a different booking. Use a new key.');
                }

                return $existing;
            }
        }

        // 2. Fetch and Validate Fare Quote
        $quoteIdentifier = $input['quote_id'] ?? $input['quote_reference'] ?? null;
        if (empty($quoteIdentifier)) {
            throw new DomainException('Quote reference (quote_id) is required to create a booking.');
        }

        // Only by its QUOTE-… reference (never the sequential row id) and only
        // a quote of this agency (B2B-003). A signed-in user (a B2B agent) may
        // only book a quote they made themselves. Guest checkout sends no
        // staff login (the site strips it from booking calls even when the
        // quote was made with one), so there the unguessable reference — which
        // no other user can read any more — is the key.
        $quote = FlightFareQuote::where('quote_id', (string) $quoteIdentifier)->first();
        if ($quote && $tenant && (int) $quote->tenant_id !== (int) $tenant->id) {
            $quote = null;
        }
        if ($quote && $user && ! \Modules\Flight\Services\Hold\FlightHoldService::canUseRecord(
            $quote->user_id ? (int) $quote->user_id : null, $quote->tenant_id, $user
        )) {
            $quote = null;
        }

        // The price always comes from a server-issued quote; the browser never
        // supplies the amount.
        if (! $quote) {
            throw new DomainException('This fare quote was not found. Please search and select the flight again.');
        }

        if ($quote->flight_fare_id !== null && ! \Modules\Flight\Models\FlightFare::query()->whereKey($quote->flight_fare_id)->exists()) {
            $quote->flight_fare_id = null;
            $quote->save();
        }

        if ($quote->flight_inventory_id !== null && ! \Modules\Flight\Models\FlightInventory::query()->whereKey($quote->flight_inventory_id)->exists()) {
            $quote->flight_inventory_id = null;
            $quote->save();
        }

        if ($quote->isExpired() || $quote->status !== 'ACTIVE') {
            $this->renewExpiredQuote($quote);
        }

        // Flight vouchers are revalidated against the server-owned quote at
        // booking creation. The browser never supplies a discount amount.
        $flightOffer = null;
        $flightOfferService = app(FlightOfferService::class);
        $discountId = data_get($input, 'meta.flight_discount_id');
        $automaticDiscount = filled($discountId)
            ? $flightOfferService->validateDiscount($quote, (int) $discountId)
            : null;
        $offerCode = data_get($input, 'meta.flight_offer_code');
        if (filled($offerCode)) {
            $flightOffer = $flightOfferService->validateCode($quote->quote_id, (string) $offerCode, filled($discountId) ? (int) $discountId : null);
        }

        // 3. Validate the seat hold. It is what took the seats off sale, so a
        // booking without a live one would sell seats the flight may not have.
        $hold = null;
        if ($quote->hold_id || $quote->hold_reference) {
            $hold = FlightHold::where('id', $quote->hold_id)
                ->orWhere('hold_id', $quote->hold_reference)
                ->first();
        }

        if (! $hold) {
            throw new DomainException('This fare has no seat hold. Please select the flight again.');
        }

        if ($hold->isExpired()) {
            throw new DomainException('The temporary seat hold linked to this quote has expired.');
        }

        if ($hold->status !== HoldStatus::ACTIVE) {
            throw new DomainException("Seat hold is not active (current status: {$hold->status->value}).");
        }

        // 4. Validate Passenger Rules
        $passengersData = $input['passengers'] ?? [];
        if (empty($passengersData) || ! is_array($passengersData)) {
            throw new DomainException('At least one passenger is required.');
        }

        $adultCount = 0;
        $childCount = 0;
        $infantCount = 0;
        // International is decided by the flight's own airports, so passport
        // details can't be skipped by leaving the flag off (as B2B already does).
        $isInternational = (bool) ($input['is_international'] ?? false) || $this->quoteIsInternational($quote);
        // Ages and passport validity count on the day of travel, not today.
        $travelDate = $this->quoteTravelDate($quote);

        // Every traveller problem is collected and reported together (named
        // "Traveller N" as on the booking forms), so one attempt shows them all.
        $problems = [];
        foreach ($passengersData as $idx => $pax) {
            $typeStr = strtoupper($pax['passenger_type'] ?? 'ADULT');
            $type = PassengerType::tryFrom($typeStr) ?? PassengerType::ADULT;
            $label = 'Traveller ' . ($idx + 1);

            if ($type === PassengerType::ADULT) {
                $adultCount++;
            } elseif ($type === PassengerType::CHILD) {
                $childCount++;
            } elseif ($type === PassengerType::INFANT) {
                $infantCount++;
            }

            // A child's or infant's fare depends on their age, so it must be proven.
            if (empty($pax['date_of_birth']) && $type !== PassengerType::ADULT) {
                $problems[] = "{$label}: a date of birth is required for a " . strtolower($type->value) . '.';
            }

            if (! empty($pax['date_of_birth'])) {
                $dob = Carbon::parse($pax['date_of_birth'])->startOfDay();
                $age = (int) $dob->diffInYears($travelDate);

                if ($dob->gt($travelDate)) {
                    $problems[] = "{$label}: the date of birth is after the travel date.";
                } elseif ($type === PassengerType::ADULT && $age < 12) {
                    $problems[] = "{$label} is entered as an adult but will be {$age} on the travel date; adults must be 12 or older.";
                } elseif ($type === PassengerType::CHILD && ($age < 2 || $age >= 12)) {
                    $problems[] = "{$label} is entered as a child but will be {$age} on the travel date; children must be 2 to 11.";
                } elseif ($type === PassengerType::INFANT && $age >= 2) {
                    $problems[] = "{$label} is entered as an infant but will be {$age} on the travel date; infants must be under 2.";
                }
            }

            // International Travel Passport Validation
            $paxInternational = $isInternational || ! empty($pax['is_international']);
            if ($paxInternational) {
                if (empty($pax['passport_number'])) {
                    $problems[] = "{$label}: a passport number is required for international flights.";
                }
                if (empty($pax['passport_expiry'])) {
                    $problems[] = "{$label}: a passport expiry date is required for international flights.";
                } elseif (Carbon::parse($pax['passport_expiry'])->startOfDay()->lt($travelDate)) {
                    $problems[] = "{$label}: the passport expires ({$pax['passport_expiry']}) before the travel date.";
                }
            }
        }

        if ($problems !== []) {
            throw new DomainException(implode(' ', $problems));
        }

        if ($adultCount < 1) {
            throw new DomainException('At least one adult passenger is required.');
        }

        if ($infantCount > $adultCount) {
            throw new DomainException("Number of infants ({$infantCount}) cannot exceed number of accompanying adults ({$adultCount}).");
        }

        // The passengers must be exactly the ones the quote was priced for:
        // otherwise a 1-seat price could be booked for 9 travellers.
        $quotedMix = \Modules\Flight\Services\Hold\FlightHoldService::passengerMix(data_get($quote->selected_itinerary, 'passengers'));
        if ($quotedMix !== null) {
            if ($quotedMix['adults'] !== $adultCount || $quotedMix['children'] !== $childCount || $quotedMix['infants'] !== $infantCount) {
                throw new DomainException(sprintf(
                    'This fare was priced for %d adult(s), %d child(ren) and %d infant(s), but %d, %d and %d were entered. Please search again with the right travellers.',
                    $quotedMix['adults'], $quotedMix['children'], $quotedMix['infants'], $adultCount, $childCount, $infantCount
                ));
            }
        } else {
            // Older quotes priced every traveller (infants included) as one
            // seat: the quote's quantity, or else the seats its hold took.
            $quotedQuantity = data_get($quote->selected_itinerary, 'quantity') ?? $hold?->quantity;
            $quotedQuantity = $quotedQuantity !== null ? max(1, (int) $quotedQuantity) : null;
            if ($quotedQuantity !== null && count($passengersData) !== $quotedQuantity) {
                throw new DomainException("This fare was priced for {$quotedQuantity} traveller(s), but " . count($passengersData) . ' were entered. Please search again with the right travellers.');
            }
        }

        // 5. Tenant and User Scoping
        $tenantId = $tenant?->id ?? $quote->tenant_id;
        $userId = $user?->id ?? $quote->user_id;

        // 6. Primary Contact Details
        $firstPax = $passengersData[0];
        $contactName = $input['contact_name'] ?? trim(($firstPax['first_name'] ?? '') . ' ' . ($firstPax['last_name'] ?? ''));
        $contactEmail = $input['contact_email'] ?? ($firstPax['contact_email'] ?? null);
        $contactPhone = $input['contact_phone'] ?? ($firstPax['contact_phone'] ?? null);

        if (empty($contactEmail)) {
            throw new DomainException('Primary contact email is required.');
        }

        // "Once per customer" offers: a guest is recognised by their mobile
        // number or customer account, not only by a staff login.
        if ($flightOffer || $automaticDiscount) {
            app(FlightOfferService::class)->assertCustomerMayUseFor(
                $quote->tenant_id ? (int) $quote->tenant_id : null,
                $flightOffer['code'] ?? null,
                isset($automaticDiscount['id']) ? (int) $automaticDiscount['id'] : null,
                $userId ? (int) $userId : null,
                isset($input['flight_customer_id']) ? (int) $input['flight_customer_id'] : null,
                $contactPhone,
            );
        }

        // 7. Atomic Booking Creation
        return DB::transaction(function () use (
            $input, $tenantId, $userId, $quote, $hold, $passengersData,
            $adultCount, $childCount, $infantCount, $contactName, $contactEmail, $contactPhone, $isInternational, $flightOffer, $automaticDiscount
        ) {
            // One quote (and its held seats) makes one booking (B2B-005). The
            // quote row is locked so two requests at once can't both pass;
            // a cancelled or failed booking frees the quote again.
            FlightFareQuote::whereKey($quote->id)->lockForUpdate()->first();
            $alreadyBooked = FlightBooking::query()
                ->where('quote_id', $quote->id)
                ->whereNotIn('booking_status', [BookingStatus::CANCELLED->value, BookingStatus::FAILED->value])
                ->value('booking_reference');
            if ($alreadyBooked) {
                throw new DomainException("This fare has already been booked as {$alreadyBooked}. Open it from your bookings, or search again for a new booking.");
            }

            // Held seats are sold once: several quotes made from one hold
            // can't each become a booking for the same seats.
            FlightHold::whereKey($hold->id)->lockForUpdate()->first();
            $holdBooked = FlightBooking::query()
                ->withoutGlobalScopes()
                ->where('hold_id', $hold->id)
                ->whereNotIn('booking_status', [BookingStatus::CANCELLED->value, BookingStatus::FAILED->value])
                ->value('booking_reference');
            if ($holdBooked) {
                throw new DomainException("These held seats have already been booked as {$holdBooked}. Open it from your bookings, or search again for a new booking.");
            }

            $pricingBreakdown = $quote->pricing_breakdown ?? [];
            $bookingTotal = (float) $quote->customer_price;
            $bookingMeta = $input['meta'] ?? [];
            unset($bookingMeta['flight_offer'], $bookingMeta['flight_offer_code']);
            if ($automaticDiscount) {
                $bookingTotal = max(0, $bookingTotal - (float) $automaticDiscount['discount']);
                $pricingBreakdown['flight_automatic_discount'] = $automaticDiscount;
                $pricingBreakdown['discount'] = (float) ($pricingBreakdown['discount'] ?? 0) + (float) $automaticDiscount['discount'];
                $bookingMeta['flight_automatic_discount'] = $automaticDiscount;
            }
            if ($flightOffer) {
                $bookingTotal = max(0, $bookingTotal - (float) $flightOffer['discount']);
                $pricingBreakdown['flight_offer'] = $flightOffer;
                $pricingBreakdown['discount'] = (float) ($pricingBreakdown['discount'] ?? 0) + (float) $flightOffer['discount'];
                $bookingMeta['flight_offer'] = $flightOffer;
                $bookingMeta['flight_offer_code'] = $flightOffer['code'];
            }

            // The PNR comes from the flight itself (supplier or route), or from
            // staff via assignPnr(); never from whoever makes the booking.
            $bookingPnr = $quote->selected_itinerary['pnr'] ?? $quote->selected_itinerary['pnr_number'] ?? null;
            $bookingPnr = $bookingPnr ?: $this->resolveRoutePnr($quote);
            $supplierCode = strtoupper((string) ($quote->supplier_code ?? 'INTERNAL'));
            // Admin-managed route fares are stored with supplier_code=DIRECT.
            // DIRECT is not a live ticketing integration here; letting it fall
            // through to the mock supplier would create a fake airline PNR.
            $usesInternalInventory = $quote->flight_inventory_id !== null
                && in_array($supplierCode, ['INTERNAL', 'DIRECT'], true);
            $manualPnrRequired = $usesInternalInventory && empty($bookingPnr);

            $booking = FlightBooking::create([
                'tenant_id'           => $tenantId,
                'user_id'             => $userId,
                'flight_customer_id'  => $input['flight_customer_id'] ?? null,
                'quote_id'            => $quote->id,
                'quote_reference'     => $quote->quote_id,
                'hold_id'             => $hold?->id ?? $quote->hold_id,
                'hold_reference'      => $hold?->hold_id ?? $quote->hold_reference,
                'pnr'                 => $bookingPnr,
                'supplier_pnr'        => $bookingPnr,
                'manual_pnr_required' => $manualPnrRequired,
                'flight_inventory_id' => $quote->flight_inventory_id,
                'flight_fare_id'      => $quote->flight_fare_id,
                'supplier_code'       => $quote->supplier_code ?? 'INTERNAL',
                'itinerary'           => $quote->selected_itinerary,
                'fare_snapshot'       => $quote->fare_details,
                'pricing_breakdown'   => $pricingBreakdown,
                'total_amount'        => round($bookingTotal, 2),
                'currency'            => $quote->currency ?? 'INR',
                'booking_status'      => BookingStatus::PAYMENT_PENDING,
                'payment_status'      => PaymentStatus::PENDING,
                'pax_count_adult'     => $adultCount,
                'pax_count_child'     => $childCount,
                'pax_count_infant'    => $infantCount,
                'contact_name'        => $contactName,
                'contact_email'       => $contactEmail,
                'contact_phone'       => $contactPhone,
                'idempotency_key'     => $input['idempotency_key'] ?? null,
                'meta'                => $bookingMeta ?: null,
                // Set only by createTripBookings: the flights of one trip, paid together.
                'trip_reference'      => $input['trip_reference'] ?? null,
                'trip_leg'            => $input['trip_leg'] ?? null,
            ]);

            // Create Passenger Records
            foreach ($passengersData as $pax) {
                $typeStr = strtoupper($pax['passenger_type'] ?? 'ADULT');
                $type = PassengerType::tryFrom($typeStr) ?? PassengerType::ADULT;

                $passenger = FlightBookingPassenger::create([
                    'booking_id'            => $booking->id,
                    'tenant_id'             => $tenantId,
                    'passenger_type'        => $type,
                    'title'                 => $pax['title'] ?? null,
                    'first_name'            => $pax['first_name'],
                    'last_name'             => $pax['last_name'],
                    'date_of_birth'         => ! empty($pax['date_of_birth']) ? $pax['date_of_birth'] : null,
                    'gender'                => $pax['gender'] ?? null,
                    'nationality'           => $pax['nationality'] ?? 'IN',
                    'is_international'      => (bool) ($pax['is_international'] ?? $isInternational),
                    'passport_number'       => $pax['passport_number'] ?? null,
                    'passport_expiry'       => ! empty($pax['passport_expiry']) ? $pax['passport_expiry'] : null,
                    'passport_country'      => $pax['passport_country'] ?? null,
                    'seat_preference'       => $pax['seat_preference'] ?? null,
                    'meal_preference'       => $pax['meal_preference'] ?? null,
                    'frequent_flyer_number' => $pax['frequent_flyer_number'] ?? null,
                    'contact_email'         => $pax['contact_email'] ?? null,
                    'contact_phone'         => $pax['contact_phone'] ?? null,
                    'meta'                  => $pax['meta'] ?? null,
                ]);

                // Extra baggage is not priced online: the agent quotes and
                // collects it offline, so it is recorded as a request at ₹0.
                $extraKg = (float) ($pax['extra_baggage_kg'] ?? 0);
                if ($extraKg > 0) {
                    $kgText = rtrim(rtrim(number_format($extraKg, 1, '.', ''), '0'), '.');
                    FlightBookingAncillary::create([
                        'tenant_id'    => $tenantId,
                        'booking_id'   => $booking->id,
                        'passenger_id' => $passenger->id,
                        'category'     => AncillaryCategory::BAGGAGE,
                        'code'         => 'BAG-OFFLINE-CUSTOM',
                        'name'         => "Extra baggage +{$kgText} kg (pay agent offline)",
                        'description'  => 'Requested by the customer; the agent confirms the charge and collects it offline.',
                        'price'        => 0,
                        'currency'     => $booking->currency ?: 'INR',
                        'quantity'     => 1,
                        'status'       => 'REQUESTED',
                        'meta'         => ['extra_kg' => $extraKg, 'payment' => 'offline'],
                    ]);
                }
            }

            // Tell the owner once the booking is saved, so the agent can
            // contact the customer and collect the baggage charge offline.
            if (collect($passengersData)->contains(fn ($pax) => (float) ($pax['extra_baggage_kg'] ?? 0) > 0)) {
                SendFlightExtraBaggageAlertJob::dispatch($booking->id)->afterCommit();
            }

            // Coupon and discount uses are counted when the booking is paid
            // (FlightPaymentService), so unpaid bookings can't use them up.

            $loadedBooking = $booking->load(['passengers', 'quote', 'hold', 'flightInventory']);
            event(new \Modules\Flight\Events\FlightBookingCreated($loadedBooking));

            return $loadedBooking;
        });
    }

    /**
     * Retrieve a booking by its reference or numeric ID, scoped to tenant.
     */
    public function getBooking(string|int $identifier, ?Tenant $tenant = null): FlightBooking
    {
        $query = FlightBooking::with([
            'passengers',
            'quote',
            'hold',
            'flightInventory.originAirport',
            'flightInventory.destinationAirport',
            'flightInventory.airline',
            'flightFare',
        ]);

        if (is_numeric($identifier)) {
            $query->where(function (Builder $q) use ($identifier) {
                $q->where('id', $identifier)
                  ->orWhere('booking_reference', (string) $identifier);
            });
        } else {
            $query->where('booking_reference', $identifier);
        }

        if ($tenant) {
            $query->forTenant($tenant->id);
        }

        $booking = $query->first();

        if (! $booking) {
            throw new DomainException("Booking [{$identifier}] not found.");
        }

        return $booking;
    }

    /**
     * List bookings with filtering, sorting, pagination, and tenant isolation.
     */
    public function listBookings(array $filters = [], ?Tenant $tenant = null, int $perPage = 15): LengthAwarePaginator
    {
        $query = FlightBooking::with(['passengers', 'flightInventory.originAirport', 'flightInventory.destinationAirport', 'flightInventory.airline', 'flightFare', 'hold:id,status,expires_at'])
            ->latest('id');

        if ($tenant) {
            $query->forTenant($tenant->id);
        }

        $this->applyListFilters($query, $filters);

        return $query->paginate($perPage);
    }

    /** Status, payment and search filters shared by the bookings table and its summary cards. */
    private function applyListFilters(Builder $query, array $filters): void
    {
        if (! empty($filters['status'])) {
            // One status, or several comma-separated (a Bookings page card is a group).
            $statuses = array_values(array_filter(array_map('trim', explode(',', (string) $filters['status']))));
            count($statuses) > 1
                ? $query->whereIn('booking_status', $statuses)
                : $query->byStatus($statuses[0] ?? (string) $filters['status']);
        }

        if (! empty($filters['payment_status'])) {
            $query->where('payment_status', $filters['payment_status']);
        }

        if (! empty($filters['search'])) {
            $search = '%' . $filters['search'] . '%';
            $query->where(function (Builder $q) use ($search) {
                $q->where('booking_reference', 'like', $search)
                  ->orWhere('contact_name', 'like', $search)
                  ->orWhere('contact_email', 'like', $search)
                  ->orWhere('contact_phone', 'like', $search)
                  ->orWhereHas('passengers', function (Builder $pq) use ($search) {
                      $pq->where('first_name', 'like', $search)
                         ->orWhere('last_name', 'like', $search);
                  });
            });
        }
    }

    /**
     * Counts for the Bookings page cards: every booking matching the same
     * filters as the table, across all pages (not just the one being viewed).
     *
     * @return array{total: int, payment_pending: int, pnr_pending: int, confirmed: int, cancelled_or_refunded: int}
     */
    public function bookingSummary(array $filters = [], ?Tenant $tenant = null): array
    {
        $query = FlightBooking::query();
        if ($tenant) {
            $query->forTenant($tenant->id);
        }
        $this->applyListFilters($query, $filters);

        $byStatus = (clone $query)
            ->selectRaw('booking_status, COUNT(*) as aggregate')
            ->groupBy('booking_status')
            ->pluck('aggregate', 'booking_status')
            ->map(fn ($count) => (int) $count);
        $count = fn (BookingStatus ...$statuses): int => array_sum(array_map(fn (BookingStatus $s) => $byStatus[$s->value] ?? 0, $statuses));

        // Stages for the page cards: every booking is in exactly one, so they add
        // up to the total. Payment detail is reported inside a stage, never as a
        // stage of its own (that counted refunded bookings twice).
        $pairs = (clone $query)
            ->selectRaw('booking_status, payment_status, COUNT(*) as aggregate')
            ->groupBy('booking_status', 'payment_status')
            ->get()
            ->map(fn ($row) => [
                'booking' => $row->booking_status instanceof BookingStatus ? $row->booking_status->value : (string) $row->booking_status,
                'payment' => $row->payment_status instanceof PaymentStatus ? $row->payment_status->value : (string) $row->payment_status,
                'count'   => (int) $row->aggregate,
            ]);
        $sum = fn (array $bookingStatuses, ?\Closure $payment = null): int => (int) $pairs
            ->filter(fn ($row) => in_array($row['booking'], $bookingStatuses, true) && (! $payment || $payment($row['payment'])))
            ->sum('count');
        $beforePayment = [BookingStatus::DRAFT->value, BookingStatus::QUOTED->value, BookingStatus::PAYMENT_PENDING->value];
        $flying = [BookingStatus::BOOKED->value, BookingStatus::CONFIRMED->value, BookingStatus::COMPLETED->value];
        $cancelled = [BookingStatus::CANCELLED->value];
        $isFailed = fn (string $payment) => $payment === PaymentStatus::FAILED->value;
        // Unpaid bookings whose seat hold ran out: seats are back on sale, so they
        // are their own stage instead of inflating "awaiting payment".
        $holdExpired = (clone $query)->holdEnded()->count();

        $stages = [
            'awaiting_payment' => $sum($beforePayment, fn ($payment) => ! $isFailed($payment)) - $holdExpired,
            'hold_expired'     => $holdExpired,
            'awaiting_pnr'     => $sum([BookingStatus::PNR_PENDING->value]),
            'confirmed'        => $sum($flying),
            'completed'        => $sum([BookingStatus::COMPLETED->value]),
            // Of the confirmed ones, how many already have their e-ticket.
            'confirmed_ticketed' => (clone $query)
                ->whereIn('booking_status', $flying)
                ->where('ticket_status', \Modules\Flight\Enums\TicketStatus::ISSUED->value)
                ->count(),
            'cancelled'        => $sum($cancelled),
            'cancelled_refunded' => $sum($cancelled, fn ($payment) => $payment === PaymentStatus::REFUNDED->value),
            'cancelled_unpaid' => $sum($cancelled, fn ($payment) => in_array($payment, [PaymentStatus::PENDING->value, PaymentStatus::FAILED->value], true)),
            'failed'           => $sum([BookingStatus::FAILED->value]) + $sum($beforePayment, $isFailed),
        ];

        return $stages + [
            'total'           => $byStatus->sum(),
            // A failed payment is no longer waiting: the table shows it as Payment Failed.
            'payment_pending' => (clone $query)
                ->whereIn('booking_status', [BookingStatus::PAYMENT_PENDING->value, BookingStatus::QUOTED->value])
                ->where('payment_status', '!=', PaymentStatus::FAILED->value)
                ->whereNot(fn (Builder $ended) => $ended->holdEnded())
                ->count(),
            'pnr_pending'     => $count(BookingStatus::PNR_PENDING),
            'confirmed'       => $count(BookingStatus::BOOKED, BookingStatus::CONFIRMED, BookingStatus::COMPLETED),
            // Cancelled bookings, plus any refunded booking still in another status.
            'cancelled_or_refunded' => $count(BookingStatus::CANCELLED) + (clone $query)
                ->where('booking_status', '!=', BookingStatus::CANCELLED->value)
                ->where('payment_status', PaymentStatus::REFUNDED->value)
                ->count(),
        ];
    }

    /** Assign an airline PNR to a paid internal booking awaiting manual PNR entry. */
    public function assignPnr(string|int $identifier, string $pnr, ?Tenant $tenant = null): FlightBooking
    {
        return DB::transaction(function () use ($identifier, $pnr, $tenant): FlightBooking {
            $query = FlightBooking::query()
                ->where(function (Builder $builder) use ($identifier): void {
                    $builder->where('booking_reference', (string) $identifier);
                    if (is_numeric($identifier)) {
                        $builder->orWhere('id', (int) $identifier);
                    }
                });

            if ($tenant) {
                $query->where('tenant_id', $tenant->id);
            }

            $booking = $query->lockForUpdate()->firstOrFail();
            if (! $booking->manual_pnr_required || $booking->payment_status !== PaymentStatus::PAID) {
                throw new DomainException('A PNR can only be assigned to a paid booking awaiting manual PNR entry.');
            }
            if ($booking->booking_status !== BookingStatus::PNR_PENDING) {
                throw new DomainException('This booking is no longer waiting for a PNR.');
            }

            $booking->pnr = strtoupper(trim($pnr));
            $booking->supplier_pnr = $booking->pnr;
            $itinerary = (array) ($booking->itinerary ?? []);
            $itinerary['pnr'] = $booking->pnr;
            $itinerary['pnr_number'] = $booking->pnr;
            $booking->itinerary = $itinerary;
            $booking->transitionTo(BookingStatus::BOOKED);
            $pnrBooking = $booking->fresh();
            DB::afterCommit(fn () => event(new \Modules\Flight\Events\FlightPnrGenerated($pnrBooking, $pnrBooking->pnr)));

            return $booking->fresh(['passengers', 'quote', 'hold', 'flightInventory']);
        });
    }

    /**
     * An elapsed quote may be renewed only while its seat hold is still live
     * and the fare still prices the same; otherwise the customer must search
     * again. Mirrors the renewal rule used at payment time.
     */
    private function renewExpiredQuote(FlightFareQuote $quote): void
    {
        $hold = null;
        if ($quote->hold_id || $quote->hold_reference) {
            $hold = FlightHold::where('id', $quote->hold_id)
                ->orWhere('hold_id', $quote->hold_reference)
                ->first();
        }

        if (! $hold || ! $hold->isActive() || ! $quote->flight_fare_id) {
            throw new DomainException('This fare quote has expired. Fares may have changed. Please search and select the flight again.');
        }

        $priceCheck = $this->holdService->revalidatePrice([
            'fare_id'        => $quote->flight_fare_id,
            'expected_price' => (float) $quote->customer_price,
            'quantity'       => max(1, (int) data_get($quote->selected_itinerary, 'quantity', $hold->quantity)),
            'passengers'     => data_get($quote->selected_itinerary, 'passengers'),
        ], $quote->tenant);

        if (empty($priceCheck['available']) || ! empty($priceCheck['price_changed'])) {
            throw new DomainException('This fare quote has expired and the fare has changed. Please search again and confirm the new fare.');
        }

        $quote->status = 'ACTIVE';
        $quote->expires_at = $hold->expires_at;
        $quote->save();
    }

    private function resolveRoutePnr(FlightFareQuote $quote): ?string
    {
        if (! $quote->flight_inventory_id) {
            return null;
        }

        $inventory = FlightInventory::query()->find($quote->flight_inventory_id);
        if (! $inventory) {
            return null;
        }

        return $this->routePnrFor($inventory, $quote->tenant_id, (array) ($quote->selected_itinerary ?? []));
    }

    /** The PNR an admin saved on this flight's route, if any. */
    public function routePnrFor(FlightInventory $inventory, ?int $tenantId, array $itinerary = []): ?string
    {
        // Quotes built from a hold may carry the date only inside the full
        // departure datetime; the inventory's own datetime is the last resort.
        $departureDate = FlightBooking::departureDateOf($itinerary)
            ?? FlightBooking::departureDateOf(['departure_time' => (string) $inventory->departure_time]);
        if (! $departureDate) {
            return null;
        }

        // departure_time may be a full datetime: compare its time of day only.
        // A route saved without a time matches any departure that day.
        $departureClock = $inventory->departure_time ? Carbon::parse($inventory->departure_time)->format('H:i:s') : null;

        $route = FlightRoute::query()
            ->where('tenant_id', $tenantId)
            ->where('flight_number', $inventory->flight_number)
            ->where('origin_airport_id', $inventory->origin_airport_id)
            ->where('destination_airport_id', $inventory->destination_airport_id)
            ->whereDate('flight_date', $departureDate)
            ->when($departureClock, fn (Builder $query) => $query->where(fn (Builder $time) => $time
                ->whereNull('flight_time')
                ->orWhereTime('flight_time', $departureClock)))
            ->first();

        return filled($route?->pnr_number) ? strtoupper(trim($route->pnr_number)) : null;
    }

    /**
     * Cancel an active booking and release any held seats.
     */
    public function cancelBooking(string|int $identifier, string $reason = 'Customer cancellation', ?Tenant $tenant = null): FlightBooking
    {
        $booking = $this->getBooking($identifier, $tenant);

        // A paid booking goes through servicing: it applies the tenant refund
        // policy, records the refund and returns the money. Only flipping the
        // status here used to show "REFUNDED" without anything being refunded.
        if ($booking->payment_status === PaymentStatus::PAID) {
            if (! $booking->canTransitionTo(BookingStatus::CANCELLED)) {
                throw new DomainException("A {$booking->booking_status->value} booking cannot be cancelled.");
            }
            app(\Modules\Flight\Services\Servicing\FlightServicingService::class)
                ->cancelBooking($booking, $reason, 'admin');

            return $booking->fresh(['passengers', 'quote', 'hold', 'refunds']);
        }

        return $this->cancelUnpaidBooking($booking, $reason);
    }

    /** Cancel a booking nothing was paid for: no refund, just free the held seats. */
    /** The quoted flight leaves one country for another (from its airports). */
    private function quoteIsInternational(FlightFareQuote $quote): bool
    {
        $inventory = $quote->flight_inventory_id
            ? \Modules\Flight\Models\FlightInventory::query()->withoutGlobalScopes()->find($quote->flight_inventory_id)
            : null;
        if (! $inventory) {
            return false;
        }

        $countries = \Modules\Flight\Models\FlightAirport::withoutGlobalScopes()
            ->whereIn('id', [$inventory->origin_airport_id, $inventory->destination_airport_id])
            ->pluck('country_code', 'id');
        $from = strtoupper((string) $countries->get($inventory->origin_airport_id));
        $to = strtoupper((string) $countries->get($inventory->destination_airport_id));

        return $from !== '' && $to !== '' && $from !== $to;
    }

    /** The day the quoted flight departs; today when the quote doesn't say. */
    private function quoteTravelDate(FlightFareQuote $quote): Carbon
    {
        $itinerary = (array) ($quote->selected_itinerary ?? []);
        $date = data_get($itinerary, 'departure_date') ?: data_get($itinerary, 'departure.date');

        try {
            return $date ? Carbon::parse((string) $date)->startOfDay() : Carbon::today();
        } catch (\Throwable) {
            return Carbon::today();
        }
    }

    public function cancelUnpaidBooking(FlightBooking $booking, string $reason): FlightBooking
    {
        // State machine check: cannot cancel from CANCELLED, FAILED, COMPLETED
        $booking->transitionTo(BookingStatus::CANCELLED, $reason);
        $booking->save();
        app(FlightOfferService::class)->releaseForBooking($booking);

        // Release linked hold if still active
        if ($booking->hold_id || $booking->hold_reference) {
            try {
                $this->holdService->releaseHold(
                    $booking->hold_id ?? $booking->hold_reference,
                    "Booking {$booking->booking_reference} cancelled: {$reason}"
                );
            } catch (\Throwable $e) {
                // Ignore if already converted or released
            }
        }

        return $booking->fresh(['passengers', 'quote', 'hold']);
    }

    /**
     * Update details of an existing passenger on an active booking.
     */
    public function updatePassenger(
        string|int $bookingIdentifier,
        int $passengerId,
        array $data,
        ?Tenant $tenant = null
    ): FlightBookingPassenger {
        $booking = $this->getBooking($bookingIdentifier, $tenant);

        if ($booking->booking_status->isTerminal()) {
            throw new DomainException("Cannot modify passengers on a booking in status: {$booking->booking_status->value}.");
        }

        $passenger = FlightBookingPassenger::where('id', $passengerId)
            ->where('booking_id', $booking->id)
            ->first();

        if (! $passenger) {
            throw new DomainException("Passenger #{$passengerId} not found on booking {$booking->booking_reference}.");
        }

        $fillable = [
            'title', 'first_name', 'last_name', 'date_of_birth',
            'gender', 'nationality', 'is_international',
            'passport_number', 'passport_expiry', 'passport_country',
            'seat_preference', 'meal_preference', 'frequent_flyer_number',
            'contact_email', 'contact_phone',
        ];

        foreach ($fillable as $field) {
            if (array_key_exists($field, $data)) {
                $passenger->{$field} = $data[$field];
            }
        }

        $passenger->save();

        return $passenger;
    }

    /**
     * Get light status payload for tracking.
     */
    public function getBookingStatus(string|int $identifier, ?Tenant $tenant = null): array
    {
        $booking = $this->getBooking($identifier, $tenant);

        return [
            'booking_reference' => $booking->booking_reference,
            'booking_status'    => $booking->booking_status->value,
            'status_label'      => $booking->booking_status->label(),
            'manual_pnr_required' => $booking->manual_pnr_required,
            'payment_status'    => $booking->payment_status->value,
            'payment_label'     => $booking->payment_status->label(),
            'total_amount'      => (float) $booking->total_amount,
            'currency'          => $booking->currency,
            'passenger_count'   => $booking->passengers()->count(),
            'contact_email'     => $booking->contact_email,
            'contact_name'      => $booking->contact_name,
            'created_at'        => $booking->created_at?->toIso8601String(),
            'confirmed_at'      => $booking->confirmed_at?->toIso8601String(),
            'cancelled_at'      => $booking->cancelled_at?->toIso8601String(),
        ];
    }
}
