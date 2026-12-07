<?php

namespace Modules\Flight\Services\Report;

use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Modules\Flight\Enums\BookingStatus;
use Modules\Flight\Enums\PaymentStatus;
use Modules\Flight\Models\FlightBooking;
use Modules\Flight\Models\FlightInventory;
use Modules\Flight\Models\FlightRoute;
use Modules\Flight\Services\Inventory\FlightSeatPool;
use Modules\Flight\Support\FlightBookingAmounts;
use Modules\Saas\Models\Tenant;

/**
 * Profit and loss on the seats an agency buys from airlines.
 *
 * A route with a capacity is a block of seats bought for one flight and date;
 * its "Total Seats Price" is what the agency paid (excluding GST). The airline
 * does not refund seats, so the whole price is the cost whatever is sold.
 *
 * What the agency keeps from a booking is the fare plus its convenience fee
 * without GST: taxes and GST collected are passed on, not income. Refunds,
 * agent commission and the agency's payment gateway charges come off that.
 * A flight's result is final once it has departed; until then it is "still
 * selling", with the seats still needed to break even.
 */
class FlightProfitService
{
    public function __construct(private readonly FlightSeatPool $seatPool) {}

    /** The agency's gateway charges (Booking Settings), per gateway. */
    public static function gatewayCharges(?Tenant $tenant): array
    {
        $saved = (array) data_get($tenant?->settings, 'flight_booking.gateway_charges', []);
        $charges = [];
        foreach (['razorpay', 'direct_upi'] as $gateway) {
            $row = (array) ($saved[$gateway] ?? []);
            $charges[$gateway] = [
                'percent'   => max(0.0, min(100.0, (float) ($row['percent'] ?? 0))),
                'fixed'     => max(0.0, (float) ($row['fixed'] ?? 0)),
                'gst_on_fee' => (bool) ($row['gst_on_fee'] ?? true),
            ];
        }

        return $charges;
    }

    public function build(?int $tenantId, Carbon $from, Carbon $to): array
    {
        $from = $from->copy()->startOfDay();
        $to = $to->copy()->endOfDay();
        $today = Carbon::today();

        $tenants = Tenant::query()->withoutGlobalScopes()->when($tenantId, fn ($q) => $q->whereKey($tenantId))->get()->keyBy('id');
        $flights = $this->flightsFor($tenantId, $tenants, $from, $to);

        // Money at risk is about the future, so it always covers the next six
        // months of flights, whatever period the report is showing.
        $upcoming = $this->flightsFor($tenantId, $tenants, $today->copy(), $today->copy()->addDays(180)->endOfDay());
        $atRisk = $upcoming->where('departed', false)->where('profit', '<', 0)->sortBy('days_left')->values();

        $summary = $this->summary($flights);
        $summary['money_at_risk'] = round(abs((float) $atRisk->sum('profit')), 2);
        $summary['still_selling'] = $atRisk->count();

        return [
            'period'    => ['from' => $from->toDateString(), 'to' => $to->toDateString()],
            'currency'  => 'INR',
            'summary'   => $summary,
            'flights'   => $flights->all(),
            'at_risk'   => $atRisk->all(),
            'routes'    => $this->groupBy($flights, 'route'),
            'months'    => $this->groupBy($flights, fn ($f) => substr($f['flight_date'], 0, 7)),
            'charges'   => $tenantId ? self::gatewayCharges($tenants->get($tenantId)) : null,
        ];
    }

    /** One row per purchased block of seats flying between $from and $to. */
    private function flightsFor(?int $tenantId, Collection $tenants, Carbon $from, Carbon $to): Collection
    {
        $today = Carbon::today();
        $routes = FlightRoute::query()->withoutGlobalScopes()
            ->with(['originAirport:id,iata_code,city', 'destinationAirport:id,iata_code,city'])
            ->when($tenantId, fn ($q) => $q->where('tenant_id', $tenantId))
            ->where('total_seats', '>', 0)
            ->whereBetween('flight_date', [$from->toDateString(), $to->toDateString()])
            ->orderBy('flight_date')->orderBy('flight_time')
            ->get();

        $bookingsByRoute = $this->bookingsByRoute($routes, $tenantId);
        $paymentsByBooking = $this->gatewayPayments($bookingsByRoute->flatten(1)->pluck('id'));

        return $routes->map(function (FlightRoute $route) use ($bookingsByRoute, $paymentsByBooking, $tenants, $today) {
            $bookings = $bookingsByRoute->get($route->id, collect());
            $charges = self::gatewayCharges($tenants->get($route->tenant_id));
            $feeRate = (float) data_get($tenants->get($route->tenant_id)?->settings, 'flight_booking.invoice.service_gst_rate', 18);

            $income = $refunds = $commission = $gatewayFees = 0.0;
            $seatsSold = 0;
            foreach ($bookings as $booking) {
                $paid = in_array($booking->payment_status, [PaymentStatus::PAID, PaymentStatus::REFUNDED], true);
                if (! $paid) {
                    continue;
                }
                $total = max(0.0, (float) $booking->total_amount);
                $parts = FlightBookingAmounts::components($booking);
                $kept = FlightBookingAmounts::fare($booking) + ($feeRate > 0 ? $parts['convenience_fee'] / (1 + $feeRate / 100) : $parts['convenience_fee']);
                $share = $total > 0 ? min(1.0, $kept / $total) : 0.0;
                $refunded = min($total, (float) $booking->refunded_amount);

                $income += $kept;
                $refunds += $refunded * $share;
                $cancelled = $booking->booking_status === BookingStatus::CANCELLED;
                // A cancellation takes the agent's commission back.
                if (! $cancelled) {
                    $commission += (float) data_get($booking->meta, 'agent_commission', 0);
                    $seatsSold += (int) $booking->pax_count_adult + (int) $booking->pax_count_child;
                }
                foreach ($paymentsByBooking->get($booking->id, collect()) as $payment) {
                    $gatewayFees += $this->fee((float) $payment->amount, $charges[strtolower((string) $payment->gateway)] ?? null);
                }
            }

            $cost = round((float) $route->total_seats_price, 2);
            $net = round($income - $refunds - $commission - $gatewayFees, 2);
            $profit = round($net - $cost, 2);
            $seats = (int) $route->total_seats;
            $unsold = max(0, $seats - $seatsSold);
            $departed = $route->flight_date && Carbon::parse($route->flight_date)->lt($today);
            // Income one more seat brings at today's adult price (before GST).
            $perSeat = max(0.0, (float) $route->adult_price);
            $seatsToBreakEven = $profit >= 0 ? 0 : ($perSeat > 0 ? (int) ceil(abs($profit) / $perSeat) : null);
            $costPerSeat = $seats > 0 ? round($cost / $seats, 2) : 0.0;

            return [
                'route_id'           => $route->id,
                'flight_number'      => $route->flight_number,
                'route'              => strtoupper(($route->originAirport?->iata_code ?? '?') . ' → ' . ($route->destinationAirport?->iata_code ?? '?')),
                'from_city'          => $route->originAirport?->city,
                'to_city'            => $route->destinationAirport?->city,
                'flight_date'        => Carbon::parse($route->flight_date)->toDateString(),
                'purchase_date'      => $route->purchase_date ? Carbon::parse($route->purchase_date)->toDateString() : null,
                'seats_bought'       => $seats,
                'seats_sold'         => $seatsSold,
                'seats_unsold'       => $unsold,
                'cost'               => $cost,
                'cost_per_seat'      => $costPerSeat,
                'selling_price'      => round($perSeat, 2),
                'income'             => round($income, 2),
                'refunds'            => round($refunds, 2),
                'agent_commission'   => round($commission, 2),
                'gateway_fees'       => round($gatewayFees, 2),
                'net_income'         => $net,
                'profit'             => $profit,
                'margin_percent'     => $cost > 0 ? round($profit / $cost * 100, 1) : null,
                'unsold_seat_cost'   => round($unsold * $costPerSeat, 2),
                'status'             => $departed ? ($profit >= 0 ? 'PROFIT' : 'LOSS') : ($profit >= 0 ? 'PROFIT' : 'SELLING'),
                'departed'           => $departed,
                'days_left'          => $departed ? 0 : (int) $today->diffInDays(Carbon::parse($route->flight_date)),
                'seats_to_break_even'=> $seatsToBreakEven,
                'break_even_possible'=> $seatsToBreakEven === null ? false : $seatsToBreakEven <= $unsold,
            ];
        })->values();
    }

    private function fee(float $amount, ?array $charge): float
    {
        if (! $charge || $amount <= 0) {
            return 0.0;
        }
        $fee = $amount * $charge['percent'] / 100 + $charge['fixed'];

        return round($charge['gst_on_fee'] ? $fee * 1.18 : $fee, 2);
    }

    private function summary(Collection $flights): array
    {
        $sum = fn (string $key) => round((float) $flights->sum($key), 2);
        $cost = $sum('cost');
        $profit = $sum('profit');

        return [
            'flights'          => $flights->count(),
            'invested'         => $cost,
            'income'           => $sum('income'),
            'refunds'          => $sum('refunds'),
            'agent_commission' => $sum('agent_commission'),
            'gateway_fees'     => $sum('gateway_fees'),
            'net_income'       => $sum('net_income'),
            'profit'           => $profit,
            'margin_percent'   => $cost > 0 ? round($profit / $cost * 100, 1) : null,
            'seats_bought'     => (int) $flights->sum('seats_bought'),
            'seats_sold'       => (int) $flights->sum('seats_sold'),
            'seats_unsold'     => (int) $flights->sum('seats_unsold'),
            'unsold_seat_cost' => $sum('unsold_seat_cost'),
            'final_profit'     => round((float) $flights->where('departed', true)->sum('profit'), 2),
            'money_at_risk'    => round(abs((float) $flights->where('departed', false)->where('profit', '<', 0)->sum('profit')), 2),
            'profitable'       => $flights->where('status', 'PROFIT')->count(),
            'loss_making'      => $flights->where('status', 'LOSS')->count(),
            'still_selling'    => $flights->where('status', 'SELLING')->count(),
        ];
    }

    private function groupBy(Collection $flights, string|callable $key): array
    {
        return $flights->groupBy($key)->map(fn (Collection $rows, string $group) => [
            'group'        => $group,
            'flights'      => $rows->count(),
            'seats_bought' => (int) $rows->sum('seats_bought'),
            'seats_sold'   => (int) $rows->sum('seats_sold'),
            'invested'     => round((float) $rows->sum('cost'), 2),
            'net_income'   => round((float) $rows->sum('net_income'), 2),
            'profit'       => round((float) $rows->sum('profit'), 2),
        ])->sortByDesc('profit')->values()->all();
    }

    /** Each route's bookings, matched the way seats are counted (FlightSeatPool). */
    private function bookingsByRoute(Collection $routes, ?int $tenantId): Collection
    {
        if ($routes->isEmpty()) {
            return collect();
        }

        $inventories = FlightInventory::query()->withoutGlobalScopes()
            ->when($tenantId, fn ($q) => $q->where('tenant_id', $tenantId))
            ->whereIn('flight_number', $routes->pluck('flight_number')->unique()->all())
            ->get()->keyBy('id');
        if ($inventories->isEmpty()) {
            return collect();
        }

        $bookings = FlightBooking::query()
            ->whereIn('flight_inventory_id', $inventories->keys()->all())
            ->get(['id', 'tenant_id', 'flight_inventory_id', 'itinerary', 'meta', 'pricing_breakdown', 'total_amount', 'refunded_amount',
                'booking_status', 'payment_status', 'pax_count_adult', 'pax_count_child', 'pax_count_infant']);

        $routeCache = [];

        return $bookings->groupBy(function (FlightBooking $booking) use ($inventories, &$routeCache) {
            $inventory = $inventories->get($booking->flight_inventory_id);
            $date = $this->seatPool->bookingDate($booking);
            if (! $inventory || ! $date) {
                return 0;
            }
            $key = $inventory->id . '|' . $date;

            return $routeCache[$key] ??= ($this->seatPool->routeFor($inventory, $date)?->id ?? 0);
        })->forget(0);
    }

    /** Completed gateway payments per booking (wallet payments carry no gateway fee). */
    private function gatewayPayments(Collection $bookingIds): Collection
    {
        if ($bookingIds->isEmpty()) {
            return collect();
        }

        return DB::table('flight_payments')
            ->whereIn('flight_booking_id', $bookingIds->all())
            ->where('status', 'COMPLETED')
            ->whereNull('deleted_at')
            ->whereIn(DB::raw('LOWER(gateway)'), ['razorpay', 'direct_upi'])
            ->get(['flight_booking_id', 'gateway', 'amount'])
            ->groupBy('flight_booking_id');
    }
}
