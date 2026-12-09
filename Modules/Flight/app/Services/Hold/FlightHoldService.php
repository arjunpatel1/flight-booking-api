<?php

namespace Modules\Flight\Services\Hold;

use Carbon\Carbon;
use Exception;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Modules\Flight\Enums\HolderType;
use Modules\Flight\Enums\HoldStatus;
use Modules\Flight\Models\FlightFare;
use Modules\Flight\Models\FlightFareQuote;
use Modules\Flight\Models\FlightHold;
use Modules\Flight\Models\FlightInventory;
use Modules\Flight\Models\FlightInventoryBalance;
use Modules\Flight\Services\Inventory\FlightInventoryAllocationEngine;
use Modules\Flight\Services\Inventory\FlightSeatPool;
use Modules\Flight\Services\Pricing\FlightPricingEngine;
use Modules\Saas\Models\Tenant;
use Modules\User\Models\User;
use RuntimeException;

class FlightHoldService
{
    public function __construct(
        protected FlightPricingEngine $pricingEngine,
        protected FlightInventoryAllocationEngine $allocationEngine,
        protected FlightSeatPool $seatPool,
    ) {}

    /**
     * The passenger mix of a quote request ({adults, children, infants}), or
     * null when the caller only sent a quantity (older clients).
     *
     * @return array{adults: int, children: int, infants: int}|null
     */
    public static function passengerMix(mixed $passengers): ?array
    {
        if (! is_array($passengers)) {
            return null;
        }

        $mix = [
            'adults'   => max(0, (int) ($passengers['adults'] ?? 0)),
            'children' => max(0, (int) ($passengers['children'] ?? 0)),
            'infants'  => max(0, (int) ($passengers['infants'] ?? 0)),
        ];

        return $mix['adults'] + $mix['children'] + $mix['infants'] > 0 ? $mix : null;
    }

    /**
     * Base fare (before taxes and markups) for one passenger type. Child and
     * infant fares come from what the agency entered on the route for this
     * fare family (saved on the fare as metadata.pax_prices); a fare saved
     * before those were synced falls back to the adult fare.
     */
    public static function paxBaseFare(FlightFare $fare, string $type): float
    {
        $adult = (float) ($fare->supplier_fare ?? ($fare->base_fare ?? 0));
        if ($type === 'adult') {
            return $adult;
        }

        $value = data_get($fare->metadata, "pax_prices.{$type}");

        return is_numeric($value) && (float) $value >= 0 ? (float) $value : $adult;
    }

    /**
     * A hold or quote opened through the public endpoints. Only the opaque
     * reference (HOLD-… / QUOTE-…) is accepted, never the sequential row id,
     * and a record made by a signed-in user is visible only to that user or
     * the agency's administrators. Anyone else gets "not found".
     */
    public static function canUseRecord(?int $ownerId, ?int $recordTenantId, $user): bool
    {
        if ($ownerId === null) {
            // Guest checkout: the unguessable reference is the only key.
            return true;
        }
        if (! $user) {
            return false;
        }
        if ((int) $user->id === $ownerId) {
            return true;
        }

        return \Modules\Flight\Http\Middleware\EnsureFlightAgencyAdmin::allows($user)
            && ((method_exists($user, 'isSuperAdmin') && $user->isSuperAdmin())
                || (int) ($user->tenant_id ?? 0) === (int) $recordTenantId);
    }

    public function findHoldForRequester(string $reference, $user): FlightHold
    {
        $hold = FlightHold::where('hold_id', $reference)->first();
        if (! $hold || ! self::canUseRecord($hold->user_id ? (int) $hold->user_id : null, $hold->tenant_id, $user)) {
            throw (new \Illuminate\Database\Eloquent\ModelNotFoundException())->setModel(FlightHold::class);
        }

        return $hold;
    }

    /**
     * Revalidate fare, taxes, markups and final customer price.
     * Detects stale prices and informs the client.
     */
    public function revalidatePrice(array $input, ?Tenant $tenant = null): array
    {
        $fareId = $input['fare_id'] ?? ($input['flight_fare_id'] ?? null);
        $expectedPrice = isset($input['expected_price']) ? (float) $input['expected_price'] : null;
        $quantity = max(1, (int) ($input['quantity'] ?? 1));

        $fare = null;
        if ($fareId) {
            $fare = FlightFare::with(['fareFamily', 'flightInventory.airline', 'flightInventory.originAirport', 'flightInventory.destinationAirport'])
                ->find($fareId);
        }

        if (! $fare) {
            return [
                'revalidated'         => false,
                'available'           => false,
                'stale_price_detected'=> false,
                'price_changed'       => false,
                'error_code'          => 'FARE_NOT_FOUND',
                'message'             => 'The requested flight fare could not be found or has expired.',
            ];
        }

        $isFareActive = ($fare->status === 'active') || (! empty($fare->is_active));
        if (! $isFareActive) {
            return [
                'revalidated'         => false,
                'available'           => false,
                'stale_price_detected'=> false,
                'price_changed'       => false,
                'error_code'          => 'FARE_INACTIVE',
                'message'             => 'This fare is no longer active for booking.',
            ];
        }

        if ($fare->flightInventory && ! $this->isBookingWindowOpen($fare->flightInventory, $input['departure_date'] ?? null)) {
            return [
                'revalidated'          => false,
                'available'            => false,
                'stale_price_detected' => false,
                'price_changed'        => false,
                'error_code'           => 'BOOKING_WINDOW_CLOSED',
                'message'              => 'This flight is no longer available to book because it is inside the booking cutoff period.',
            ];
        }

        // Date validity check
        if ($fare->valid_from && Carbon::parse($fare->valid_from)->isFuture()) {
            return [
                'revalidated'         => false,
                'available'           => false,
                'stale_price_detected'=> false,
                'price_changed'       => false,
                'error_code'          => 'FARE_NOT_YET_VALID',
                'message'             => 'This fare is not yet valid for booking.',
            ];
        }

        $validUntil = $fare->valid_until ?? ($fare->valid_to ?? null);
        if ($validUntil && Carbon::parse($validUntil)->isPast()) {
            return [
                'revalidated'         => false,
                'available'           => false,
                'stale_price_detected'=> false,
                'price_changed'       => false,
                'error_code'          => 'FARE_EXPIRED',
                'message'             => 'This fare has expired.',
            ];
        }

        // Pricing pipeline calculation
        $basePrice = (float) ($fare->supplier_fare ?? ($fare->base_fare ?? ($fare->base_price ?? 0)));
        $pricingInput = [
            'supplier_fare'            => $basePrice,
            'taxes'                    => (float) ($fare->taxes ?? 0),
            'supplier_fees'            => (float) ($fare->supplier_fees ?? 0),
            'pricing_rules_adjustment' => (float) ($fare->pricing_rules_adjustment ?? 0),
            'platform_markup'          => (float) ($fare->platform_markup ?? 0),
            'tenant_markup'            => (float) ($fare->tenant_markup ?? 0),
            'client_markup'            => (float) ($fare->client_markup ?? 0),
            'convenience_fee'          => (float) ($fare->convenience_fee ?? 0),
            'gst'                      => (float) ($fare->gst ?? 0),
            'discount'                 => (float) ($fare->discount ?? 0),
        ];

        $breakdown = $this->pricingEngine->calculate($pricingInput);
        $unitPrice = $breakdown['final_customer_price'];
        $totalCustomerPrice = round($unitPrice * $quantity, 2);

        // Priced per passenger type when the mix is known: the child and infant
        // fares are the ones the agency entered on the route (fare metadata
        // pax_prices). Infants sit on a lap, so `quantity` stays the seat count.
        $passengerPrices = null;
        $mix = self::passengerMix($input['passengers'] ?? null);
        if ($mix !== null) {
            $passengerPrices = [];
            $totalCustomerPrice = 0.0;
            foreach (['adult' => $mix['adults'], 'child' => $mix['children'], 'infant' => $mix['infants']] as $type => $count) {
                if ($count < 1) {
                    continue;
                }
                $typeBase = self::paxBaseFare($fare, $type);
                $typeBreakdown = $type === 'adult' ? $breakdown : $this->pricingEngine->calculate(array_merge($pricingInput, [
                    'supplier_fare' => $typeBase,
                    // Same tax rate as the adult fare (the route's GST %).
                    'taxes'         => $basePrice > 0 ? round((float) ($fare->taxes ?? 0) * $typeBase / $basePrice, 2) : 0.0,
                ]));
                $typeUnit = (float) $typeBreakdown['final_customer_price'];
                $passengerPrices[$type] = [
                    'count'           => $count,
                    'base_fare'       => $typeBase,
                    // Per traveller, so a summary can show base / taxes / fee lines.
                    'taxes'           => round((float) ($typeBreakdown['taxes'] ?? 0) + (float) ($typeBreakdown['gst'] ?? 0) + (float) ($typeBreakdown['supplier_fees'] ?? 0), 2),
                    'convenience_fee' => round((float) ($typeBreakdown['convenience_fee'] ?? 0), 2),
                    'unit'            => $typeUnit,
                    'subtotal'        => round($typeUnit * $count, 2),
                ];
                $totalCustomerPrice += $typeUnit * $count;
            }
            $totalCustomerPrice = round($totalCustomerPrice, 2);
            $breakdown['passenger_prices'] = $passengerPrices;
        }

        // final_customer_price stays one adult's price (older bookings read it as
        // the unit); the whole booking's amount is spelt out next to it so no
        // report or invoice mistakes the unit for the total.
        $breakdown['price_basis'] = 'final_customer_price is per adult';
        $breakdown['total_customer_price'] = $totalCustomerPrice;
        if (isset($breakdown['pipeline_steps']) && is_array($breakdown['pipeline_steps'])) {
            $breakdown['pipeline_steps'] = array_map(
                fn ($step) => is_array($step) && ($step['name'] ?? '') === 'Final Customer Price' ? [...$step, 'name' => 'Final Customer Price (per adult)'] : $step,
                $breakdown['pipeline_steps']
            );
            $breakdown['pipeline_steps'][] = ['step' => count($breakdown['pipeline_steps']) + 1, 'name' => 'Total for all travellers', 'amount' => $totalCustomerPrice];
        }

        $priceChanged = false;
        $priceDifference = 0.0;

        if ($expectedPrice !== null) {
            $priceDifference = round($totalCustomerPrice - $expectedPrice, 2);
            $priceChanged = abs($priceDifference) >= 0.01;
        }

        return [
            'revalidated'          => true,
            'available'            => true,
            'price_changed'        => $priceChanged,
            'stale_price_detected' => $priceChanged,
            'old_price'            => $expectedPrice,
            'new_price'            => $totalCustomerPrice,
            'price_difference'     => $priceDifference,
            'unit_price'           => $unitPrice,
            'total_price'          => $totalCustomerPrice,
            'currency'             => $fare->currency ?? 'INR',
            'quantity'             => $quantity,
            'passenger_prices'     => $passengerPrices,
            'fare_id'              => $fare->id,
            'inventory_id'         => $fare->flight_inventory_id,
            'fare_family'          => [
                'id'          => $fare->fareFamily?->id,
                'code'        => $fare->fareFamily?->code,
                'name'        => $fare->fareFamily?->name,
                'description' => $fare->fareFamily?->description,
            ],
            'rules' => [
                'cabin_class'   => $fare->cabin_class,
                'baggage_kg'    => $fare->baggage_kg ?? 15,
                'is_refundable' => (bool) ($fare->is_refundable ?? false),
                'is_changeable' => (bool) ($fare->is_changeable ?? false),
            ],
            'pricing_breakdown'    => $breakdown,
            'timestamp'            => Carbon::now()->toIso8601String(),
        ];
    }

    /**
     * Revalidate inventory availability for specific flight and cabin.
     * Prevents overselling.
     */
    public function revalidateInventory(array $input, ?Tenant $tenant = null): array
    {
        $inventoryId = $input['inventory_id'] ?? ($input['flight_inventory_id'] ?? null);
        $cabin = strtoupper($input['cabin_class'] ?? 'ECONOMY');
        $quantity = max(1, (int) ($input['quantity'] ?? 1));
        $holderType = HolderType::tryFrom($input['holder_type'] ?? 'tenant') ?? HolderType::TENANT;
        $holderId = $input['holder_id'] ?? ($tenant?->id ?? null);

        $inventory = FlightInventory::find($inventoryId);
        if (! $inventory) {
            return [
                'available'       => false,
                'seats_available' => 0,
                'error_code'      => 'INVENTORY_NOT_FOUND',
                'message'         => 'Selected flight inventory not found.',
            ];
        }

        $isFlightActive = ($inventory->status === 'active') || (! empty($inventory->is_active));
        if (! $isFlightActive) {
            return [
                'available'       => false,
                'seats_available' => 0,
                'error_code'      => 'FLIGHT_INACTIVE',
                'message'         => 'Selected flight is no longer active.',
            ];
        }

        if (! $this->isBookingWindowOpen($inventory, $input['departure_date'] ?? null)) {
            return [
                'available'       => false,
                'seats_available' => 0,
                'error_code'      => 'BOOKING_WINDOW_CLOSED',
                'message'         => 'This flight is no longer available to book because it is inside the booking cutoff period.',
            ];
        }

        // Global flight seats check: the flight's seats on that date, all cabins together.
        $seatsLeft = $this->seatPool->available($inventory, $input['departure_date'] ?? null);
        if ($seatsLeft < $quantity) {
            return [
                'available'       => false,
                'seats_available' => $seatsLeft,
                'error_code'      => 'INSUFFICIENT_FLIGHT_CAPACITY',
                'message'         => "Only {$seatsLeft} total seats available on this flight.",
            ];
        }

        // Tier / Holder balance check if central inventory allocations exist
        $balance = FlightInventoryBalance::where('flight_inventory_id', $inventory->id)
            ->where('cabin_class', $cabin)
            ->where('holder_type', $holderType->value)
            ->when($holderId, fn ($q) => $q->where('holder_id', $holderId))
            ->first();

        if ($balance) {
            if ($balance->available < $quantity) {
                return [
                    'available'       => false,
                    'seats_available' => $balance->available,
                    'error_code'      => 'INSUFFICIENT_TIER_SEATS',
                    'message'         => "Insufficient seats available in tier: {$balance->available} remaining.",
                ];
            }

            return [
                'available'       => true,
                'seats_available' => $balance->available,
                'cabin_class'     => $cabin,
                'inventory_id'    => $inventory->id,
            ];
        }

        return [
            'available'       => true,
            'seats_available' => $seatsLeft,
            'cabin_class'     => $cabin,
            'inventory_id'    => $inventory->id,
        ];
    }

    private function isBookingWindowOpen(FlightInventory $inventory, ?string $departureDate = null): bool
    {
        $tenant = $inventory->tenant_id
            ? Tenant::query()->withoutGlobalScopes()->find($inventory->tenant_id)
            : null;
        $minimumAdvanceDays = (int) data_get(
            $tenant?->settings,
            'flight_booking.minimum_advance_booking_days',
            0
        );

        // FlightInventory represents a reusable route and does not store the
        // selected travel date. That date is supplied by the search result.
        if (! $departureDate) {
            return true;
        }

        return Carbon::parse($departureDate)
            ->startOfDay()
            ->greaterThanOrEqualTo(Carbon::today()->addDays($minimumAdvanceDays));
    }

    /**
     * Create a temporary inventory hold protected by Redis distributed locking.
     * Prevents concurrent overselling, race conditions, and duplicate holds.
     */
    public function createHold(array $input, ?Tenant $tenant = null, ?User $user = null): FlightHold
    {
        $idempotencyKey = $input['idempotency_key'] ?? ($input['reference'] ?? null);
        if ($idempotencyKey) {
            $existingHold = FlightHold::where('idempotency_key', $idempotencyKey)
                ->where('status', HoldStatus::ACTIVE)
                ->where('expires_at', '>', Carbon::now())
                ->first();

            if ($existingHold) {
                return $existingHold;
            }
        }

        $inventoryId = $input['inventory_id'] ?? ($input['flight_inventory_id'] ?? null);
        $fareId = $input['fare_id'] ?? ($input['flight_fare_id'] ?? null);
        $cabin = strtoupper($input['cabin_class'] ?? 'ECONOMY');
        $quantity = max(1, (int) ($input['quantity'] ?? 1));
        $supplierCode = $input['supplier_code'] ?? 'INTERNAL';
        $reference = $input['reference'] ?? ('REF-' . strtoupper(Str::random(10)));
        $sessionToken = $input['session_token'] ?? Str::uuid()->toString();

        $lockTtl = (int) config('flight.lock_ttl', 10);
        $holdTtl = (int) config('flight.hold_ttl', 600); // 10 minutes

        $lockKey = "flight_hold_lock:inv:{$inventoryId}:{$cabin}";

        // Distributed Lock execution
        $callback = function () use (
            $input, $tenant, $user, $inventoryId, $fareId, $cabin, $quantity,
            $supplierCode, $reference, $sessionToken, $idempotencyKey, $holdTtl
        ) {
            return DB::transaction(function () use (
                $input, $tenant, $user, $inventoryId, $fareId, $cabin, $quantity,
                $supplierCode, $reference, $sessionToken, $idempotencyKey, $holdTtl
            ) {
                // 1. Revalidate inventory under lock
                $invCheck = $this->revalidateInventory([
                    'inventory_id' => $inventoryId,
                    'cabin_class'  => $cabin,
                    'quantity'     => $quantity,
                    'holder_id'    => $tenant?->id,
                    'departure_date' => $input['departure_date'] ?? null,
                ], $tenant);

                if (! $invCheck['available']) {
                    throw new RuntimeException($invCheck['message'] ?? 'Inventory unavailable for hold.');
                }

                $inventory = FlightInventory::lockForUpdate()->find($inventoryId);
                if (! $inventory) {
                    throw new RuntimeException('Insufficient available seats on flight.');
                }
                $departureDate = $input['departure_date'] ?? null;

                // A signed-out visitor may hold one booking's worth of seats
                // per flight at a time, so a script can't take a flight off
                // sale with repeated holds. Agents and staff are not capped.
                $requester = $input['requester_hash'] ?? null;
                if (! $user && $requester) {
                    $cap = max(1, (int) config('flight.guest_held_seats_per_flight', 9));
                    $alreadyHeld = (int) FlightHold::query()
                        ->where('flight_inventory_id', $inventory->id)
                        ->whereNull('user_id')
                        ->where('status', HoldStatus::ACTIVE)
                        ->where('expires_at', '>', Carbon::now())
                        ->where('meta->requester', $requester)
                        ->sum('quantity');
                    if ($alreadyHeld + $quantity > $cap) {
                        throw new RuntimeException("You already have seats held on this flight. Finish or cancel that booking first (at most {$cap} seats at a time).");
                    }
                }

                $fare = null;
                if ($fareId) {
                    $fare = FlightFare::find($fareId);
                }

                // 2. Reserve in Allocation Engine if inventory balance exists or decrement flight available seats
                $reservation = null;
                $holderType = HolderType::TENANT;
                $holderId = $tenant?->id;

                $balanceExists = FlightInventoryBalance::where('flight_inventory_id', $inventory->id)
                    ->where('cabin_class', $cabin)
                    ->exists();

                if ($balanceExists) {
                    $reservation = $this->allocationEngine->reserveSeats(
                        inventory:    $inventory,
                        cabin:        $cabin,
                        holderType:   $holderType,
                        holderId:     $holderId,
                        seats:        $quantity,
                        sessionToken: $sessionToken,
                        ttlSeconds:   $holdTtl,
                        reservedBy:   $user?->id,
                    );
                }

                // The flight's seats on that date (all cabins share them). Throws,
                // rolling the transaction back, when not enough are left.
                $this->seatPool->take($inventory, $departureDate, $quantity);

                // 3. Create FlightHold entity
                $expiresAt = Carbon::now()->addSeconds($holdTtl);

                $hold = FlightHold::create([
                    'hold_id'             => 'HOLD-' . strtoupper(Str::random(10)),
                    'tenant_id'           => $tenant?->id ?? $inventory->tenant_id,
                    'user_id'             => $user?->id,
                    'flight_inventory_id' => $inventory->id,
                    'flight_fare_id'      => $fare?->id,
                    'supplier_code'       => $supplierCode,
                    'cabin_class'         => $cabin,
                    'quantity'            => $quantity,
                    'status'              => HoldStatus::ACTIVE,
                    'expires_at'          => $expiresAt,
                    'created_by'          => $user?->id,
                    'reference'           => $reference,
                    'idempotency_key'     => $idempotencyKey,
                    'reservation_id'      => $reservation?->id,
                    'meta'                => [
                        'session_token' => $sessionToken,
                        'flight_number' => $inventory->flight_number,
                        'origin'        => $inventory->originAirport?->iata_code,
                        'destination'   => $inventory->destinationAirport?->iata_code,
                        'departure'     => $inventory->departure_time,
                        'departure_date'=> $input['departure_date'] ?? null,
                        'fare_code'     => $fare?->fare_code,
                        'contact_email' => $input['contact_email'] ?? null,
                        'contact_phone' => $input['contact_phone'] ?? null,
                        'requester'     => $input['requester_hash'] ?? null,
                    ],
                ]);

                event(new \Modules\Flight\Events\FlightHoldCreated($hold));

                return $hold;
            });
        };

        // Try Redis lock if cache store supports it, otherwise run directly in DB transaction
        try {
            $lock = Cache::lock($lockKey, $lockTtl);
            return $lock->block(5, $callback);
        } catch (\BadMethodCallException | \Throwable $e) {
            // Driver does not support atomic locks or redis timeout; fallback to safe DB pessimistic lock
            return $callback();
        }
    }

    /**
     * Release an active hold and return seats to available inventory.
     */
    public function releaseHold(string|int $holdIdentifier, ?string $reason = 'Manual release', ?int $actorId = null): FlightHold
    {
        return DB::transaction(function () use ($holdIdentifier, $reason, $actorId) {
            $hold = FlightHold::where('id', $holdIdentifier)
                ->orWhere('hold_id', $holdIdentifier)
                ->lockForUpdate()
                ->firstOrFail();

            if ($hold->status !== HoldStatus::ACTIVE) {
                return $hold;
            }

            // Release balance in allocation engine
            if ($hold->reservation_id && $hold->reservation) {
                try {
                    $this->allocationEngine->releaseReservation(
                        reservation: $hold->reservation,
                        reason:      $reason ?? 'Hold released',
                        actorId:     $actorId,
                    );
                } catch (\Throwable $e) {
                    Log::warning('FlightHoldService: reservation release warning', ['error' => $e->getMessage()]);
                }
            }
            if ($hold->flight_inventory_id && $hold->flightInventory) {
                $this->seatPool->give($hold->flightInventory, $this->seatPool->holdDate($hold), (int) $hold->quantity);
            }

            $hold->update([
                'status' => HoldStatus::RELEASED,
            ]);

            return $hold->refresh();
        });
    }

    /**
     * A booking was paid: its seats stay taken for good. Payment can succeed after
     * the hold ended (timer ran out, or a failed attempt was retried), when its
     * seats have already gone back on sale, so those are taken again here.
     *
     * With $allOrNothing, seats that can't all be retaken are not taken at all
     * and false is returned: the payment can then be refunded instead of
     * confirming a booking the flight has no room for.
     */
    public function convertForPaidBooking(\Modules\Flight\Models\FlightBooking $booking, bool $allOrNothing = false): bool
    {
        if (! $booking->hold_id && ! $booking->hold_reference) {
            return true;
        }

        $hold = FlightHold::where('id', $booking->hold_id)
            ->orWhere('hold_id', $booking->hold_reference)
            ->lockForUpdate()
            ->first();
        if (! $hold || $hold->status === HoldStatus::CONVERTED) {
            return true;
        }

        if ($hold->status !== HoldStatus::ACTIVE) {
            $inventory = FlightInventory::lockForUpdate()->find($hold->flight_inventory_id);
            $date = $this->seatPool->holdDate($hold, $booking);
            $seats = $inventory ? min((int) $hold->quantity, $this->seatPool->available($inventory, $date)) : 0;
            if ($allOrNothing && $seats < (int) $hold->quantity) {
                return false;
            }
            if ($seats > 0) {
                $this->seatPool->take($inventory, $date, $seats);
            }
            if ($seats < (int) $hold->quantity) {
                Log::warning('FlightHoldService: paid booking could not retake all its seats', [
                    'booking' => $booking->booking_reference,
                    'hold_id' => $hold->hold_id,
                    'quantity' => $hold->quantity,
                    'seats_retaken' => $hold->reservation_id ? 0 : $seats,
                ]);
            }
        }

        $hold->status = HoldStatus::CONVERTED;
        $hold->save();

        return true;
    }

    /**
     * Auto-expire all active holds whose TTL has expired.
     */
    public function expireActiveHolds(): int
    {
        $expiredHolds = FlightHold::expired()->get();
        $count = 0;

        foreach ($expiredHolds as $hold) {
            try {
                // A hold whose booking is already paid is sold, not abandoned:
                // keep its seats instead of putting them back on sale.
                $paidBooking = \Modules\Flight\Models\FlightBooking::query()
                    ->withoutGlobalScopes()
                    ->where('hold_id', $hold->id)
                    ->where('payment_status', \Modules\Flight\Enums\PaymentStatus::PAID->value)
                    ->first();
                if ($paidBooking) {
                    DB::transaction(fn () => $this->convertForPaidBooking($paidBooking));
                    continue;
                }

                $this->releaseHold($hold->id, 'Automatic TTL Expiry');
                $hold->update(['status' => HoldStatus::EXPIRED]);
                event(new \Modules\Flight\Events\FlightHoldExpired($hold));
                $count++;
            } catch (\Throwable $e) {
                Log::error('FlightHoldService: failed to expire hold', [
                    'hold_id' => $hold->id,
                    'error'   => $e->getMessage(),
                ]);
            }
        }

        return $count;
    }

    /**
     * Create an immutable FareQuote.
     */
    public function createQuote(array $input, ?Tenant $tenant = null, ?User $user = null): FlightFareQuote
    {
        $idempotencyKey = $input['idempotency_key'] ?? null;
        if ($idempotencyKey) {
            $existingQuote = FlightFareQuote::where('idempotency_key', $idempotencyKey)
                // A retry of the same requester's own quote only.
                ->when($user, fn ($query) => $query->where('user_id', $user->id), fn ($query) => $query->whereNull('user_id'))
                ->where('status', 'ACTIVE')
                ->where('expires_at', '>', Carbon::now())
                ->first();

            if ($existingQuote) {
                return $existingQuote;
            }
        }

        // A quote is only ever priced for seats already held: the hold is what
        // takes them off sale, so a quote without one could sell seats the
        // flight doesn't have.
        $holdId = $input['hold_id'] ?? null;
        if (blank($holdId)) {
            throw new RuntimeException('Please select the flight again: its seats must be held before a price can be confirmed.');
        }
        // Only the requester's own hold, by its HOLD-… reference.
        try {
            $hold = $this->findHoldForRequester((string) $holdId, $user);
        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException) {
            throw new RuntimeException('The seat hold was not found. Please select the flight again.');
        }
        if (! $hold->isActive()) {
            throw new RuntimeException('The seat hold has ended. Please select the flight again.');
        }

        $fareId = $input['fare_id'] ?? ($input['flight_fare_id'] ?? ($hold->flight_fare_id ?? null));
        $fare = $fareId
            ? FlightFare::with(['fareFamily', 'flightInventory.airline', 'flightInventory.originAirport', 'flightInventory.destinationAirport'])->find($fareId)
            : null;
        if (! $fare) {
            throw new RuntimeException('The requested flight fare could not be found.');
        }
        if ($hold->flight_fare_id && (int) $hold->flight_fare_id !== (int) $fare->id) {
            throw new RuntimeException('The seat hold is for a different fare. Please select the flight again.');
        }
        // The held seats belong to one flight; the quote must be for that flight.
        if ((int) $hold->flight_inventory_id !== (int) $fare->flight_inventory_id) {
            throw new RuntimeException('The seat hold is for a different flight. Please select the flight again.');
        }

        // ...and for the date those seats were taken on.
        $heldDate = data_get($hold->meta, 'departure_date') ?: null;
        $requestedDate = filled($input['departure_date'] ?? null) ? (string) $input['departure_date'] : null;
        if ($requestedDate !== null && $heldDate !== null && Carbon::parse($requestedDate)->toDateString() !== Carbon::parse($heldDate)->toDateString()) {
            throw new RuntimeException('The seat hold is for a different travel date. Please select the flight again.');
        }
        if ($requestedDate !== null && $heldDate === null) {
            throw new RuntimeException('The seat hold has no travel date. Please select the flight again.');
        }
        $input['departure_date'] = $requestedDate ?? $heldDate;

        $inventory = $fare->flightInventory;

        // A past date, or one inside the agency's minimum notice, can't be sold.
        if ($inventory && ! $this->isBookingWindowOpen($inventory, $input['departure_date'])) {
            throw new RuntimeException('This travel date can no longer be booked. Please choose a later date.');
        }

        // With a passenger mix, seats = adults + children (infants sit on a
        // lap) and each type is priced at its own fare.
        $mix = self::passengerMix($input['passengers'] ?? null);
        if ($mix !== null) {
            if ($mix['adults'] < 1) {
                throw new RuntimeException('At least one adult is required.');
            }
            if ($mix['infants'] > $mix['adults']) {
                throw new RuntimeException('Each infant must travel with an adult.');
            }
            $quantity = $mix['adults'] + $mix['children'];
        } else {
            $quantity = max(1, (int) ($input['quantity'] ?? ($hold?->quantity ?? 1)));
        }
        if ($hold && (int) $hold->quantity < $quantity) {
            throw new RuntimeException("The seat hold covers {$hold->quantity} seat(s) but {$quantity} are needed. Please select the flight again.");
        }

        // Compute pricing
        $priceCheck = $this->revalidatePrice([
            'fare_id'        => $fare->id,
            'expected_price' => $input['expected_price'] ?? null,
            'quantity'       => $quantity,
            'passengers'     => $mix,
        ], $tenant);

        if (! $priceCheck['available']) {
            throw new RuntimeException($priceCheck['message'] ?? 'Fare is no longer available for quotation.');
        }

        $quoteTtl = (int) config('flight.quote_ttl', 900);
        $expiresAt = $hold?->expires_at ?? Carbon::now()->addSeconds($quoteTtl);

        $selectedItinerary = [
            'flight_number'   => $inventory?->flight_number,
            'airline'         => [
                'code' => $inventory?->airline?->iata_code,
                'name' => $inventory?->airline?->name,
            ],
            'origin'          => [
                'code' => $inventory?->originAirport?->iata_code,
                'name' => $inventory?->originAirport?->name,
                'city' => $inventory?->originAirport?->city,
            ],
            'destination'     => [
                'code' => $inventory?->destinationAirport?->iata_code,
                'name' => $inventory?->destinationAirport?->name,
                'city' => $inventory?->destinationAirport?->city,
            ],
            'departure_time'  => $inventory?->departure_time,
            'arrival_time'    => $inventory?->arrival_time,
            'departure_date'  => $input['departure_date'] ?? null,
            'departure'       => [
                'date' => $input['departure_date'] ?? null,
                'time' => $inventory?->departure_time,
            ],
            'cabin_class'     => $fare->cabin_class,
            'quantity'        => $quantity,
            // Present only for quotes priced per passenger type; booking must
            // then carry exactly these passengers.
            'passengers'      => $mix,
        ];

        $fareDetails = [
            'fare_id'       => $fare->id,
            'fare_code'     => $fare->fare_code,
            'fare_family'   => $priceCheck['fare_family'],
            'rules'         => $priceCheck['rules'],
        ];

        $quote = FlightFareQuote::create([
            'quote_id'            => 'QUOTE-' . strtoupper(Str::random(10)),
            'hold_id'             => $hold?->id,
            'hold_reference'      => $hold?->hold_id,
            'tenant_id'           => $tenant?->id ?? $fare->tenant_id,
            'user_id'             => $user?->id,
            'supplier_code'       => $fare->supplier_code ?? 'INTERNAL',
            'flight_inventory_id' => $inventory?->id,
            'flight_fare_id'      => $fare->id,
            'currency'            => $fare->currency ?? 'INR',
            'selected_itinerary'  => $selectedItinerary,
            'fare_details'        => $fareDetails,
            'pricing_breakdown'   => $priceCheck['pricing_breakdown'],
            'customer_price'      => $priceCheck['total_price'],
            'search_context'      => $input['search_context'] ?? null,
            'expires_at'          => $expiresAt,
            'status'              => 'ACTIVE',
            'idempotency_key'     => $idempotencyKey,
        ]);

        return $quote;
    }

    /**
     * Retrieve a quote and verify its active status.
     */
    public function getQuote(string $quoteIdentifier, $user = null): FlightFareQuote
    {
        // QUOTE-… reference only (never the row id), and only for its owner.
        $quote = FlightFareQuote::where('quote_id', $quoteIdentifier)->first();
        if (! $quote || ! self::canUseRecord($quote->user_id ? (int) $quote->user_id : null, $quote->tenant_id, $user)) {
            throw (new \Illuminate\Database\Eloquent\ModelNotFoundException())->setModel(FlightFareQuote::class);
        }

        if ($quote->status === 'ACTIVE' && $quote->expires_at->isPast()) {
            $quote->update(['status' => 'EXPIRED']);
        }

        return $quote;
    }
}
