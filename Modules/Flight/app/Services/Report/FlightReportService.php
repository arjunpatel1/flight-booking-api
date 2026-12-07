<?php

namespace Modules\Flight\Services\Report;

use Carbon\Carbon;
use Carbon\CarbonPeriod;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Modules\Flight\Enums\BookingStatus;
use Modules\Flight\Models\FlightAgent;
use Modules\Flight\Models\FlightBooking;

/**
 * Flight sales reports for one agency (or every agency, for the platform
 * Super Admin with no agency chosen), over a date range.
 *
 * Money is counted when it actually moved:
 *  - sales: completed payments, on the day the money was received;
 *  - refunds: refunds processed (paid back), on the day they were paid;
 *  - bookings: bookings created in the period, whatever happened later.
 * So "net" is the money the agency kept in the period.
 */
class FlightReportService
{
    /** Sales channels a booking can come from. */
    public const CHANNEL_LABELS = [
        'B2C'    => 'Website customers',
        'B2B'    => 'B2B agents',
        'AGENCY' => 'Booked by agency staff',
    ];

    public function build(?int $tenantId, Carbon $from, Carbon $to): array
    {
        $from = $from->copy()->startOfDay();
        $to = $to->copy()->endOfDay();

        $payments = $this->payments($tenantId, $from, $to);
        $bookingIds = $payments->pluck('flight_booking_id')->unique()->values();
        $bookings = $this->bookings($bookingIds);
        $refunds = $this->refunds($tenantId, $from, $to);
        $created = $this->createdBookings($tenantId, $from, $to);

        // A booking's sale is the money taken for it in the period.
        $paidByBooking = $payments->groupBy('flight_booking_id')->map(fn (Collection $rows) => round((float) $rows->sum('amount'), 2));
        $processed = $refunds->where('status', 'PROCESSED');
        $refundedByBooking = $processed->groupBy('flight_booking_id')->map(fn (Collection $rows) => round((float) $rows->sum('refund_amount'), 2));

        $gross = round((float) $payments->sum('amount'), 2);
        $refunded = round((float) $processed->sum('refund_amount'), 2);
        $paidBookings = $bookings->count();

        $summary = [
            'gross_sales'        => $gross,
            'refunds_paid'       => $refunded,
            'net_sales'          => round($gross - $refunded, 2),
            'refunds_pending'    => round((float) $refunds->where('status', 'PENDING')->sum('refund_amount'), 2),
            'paid_bookings'      => $paidBookings,
            'passengers'         => (int) $bookings->sum(fn ($b) => $this->passengerCount($b)),
            'average_booking'    => $paidBookings ? round($gross / $paidBookings, 2) : 0.0,
            'agent_commission'   => round((float) $bookings->sum(fn ($b) => $this->agentId($b) ? (float) data_get($b->meta, 'agent_commission', 0) : 0), 2),
            'bookings_created'   => $created->count(),
            'bookings_cancelled' => $created->where('booking_status', BookingStatus::CANCELLED)->count(),
            'bookings_unpaid'    => $created->filter(fn ($b) => ! in_array($b->payment_status?->value, ['PAID', 'REFUNDED'], true) && $b->booking_status !== BookingStatus::CANCELLED)->count(),
        ];

        return [
            'period'   => ['from' => $from->toDateString(), 'to' => $to->toDateString()],
            'currency' => (string) ($payments->first()->currency ?? $bookings->first()?->currency ?? 'INR'),
            'summary'  => $summary,
            'daily'    => $this->daily($from, $to, $payments, $processed, $created),
            'channels' => $this->channels($bookings, $paidByBooking, $refundedByBooking),
            'tax'      => $this->tax($bookings, $paidByBooking),
            'agents'   => $this->agents($bookings, $paidByBooking, $refundedByBooking),
            'routes'   => $this->routes($bookings, $paidByBooking),
            'refunds'  => $this->refundRows($refunds),
        ];
    }

    // ── sources ─────────────────────────────────────────────────────────────

    private function payments(?int $tenantId, Carbon $from, Carbon $to): Collection
    {
        return DB::table('flight_payments as p')
            ->join('flight_bookings as b', 'b.id', '=', 'p.flight_booking_id')
            ->whereNull('p.deleted_at')
            ->whereNull('b.deleted_at')
            ->where('p.status', 'COMPLETED')
            ->when($tenantId, fn ($q) => $q->where('b.tenant_id', $tenantId))
            ->whereBetween(DB::raw('COALESCE(p.completed_at, p.updated_at)'), [$from, $to])
            ->get(['p.id', 'p.flight_booking_id', 'p.amount', 'p.currency', 'p.payment_method', DB::raw('COALESCE(p.completed_at, p.updated_at) as paid_at')]);
    }

    private function refunds(?int $tenantId, Carbon $from, Carbon $to): Collection
    {
        // Processed refunds by the day they were paid; others by the day raised.
        return DB::table('flight_refunds as r')
            ->join('flight_bookings as b', 'b.id', '=', 'r.flight_booking_id')
            ->whereNull('r.deleted_at')
            ->when($tenantId, fn ($q) => $q->where('b.tenant_id', $tenantId))
            ->where(function ($q) use ($from, $to): void {
                $q->where(fn ($done) => $done->where('r.status', 'PROCESSED')
                    ->whereBetween(DB::raw('COALESCE(r.processed_at, r.updated_at)'), [$from, $to]))
                    ->orWhere(fn ($open) => $open->where('r.status', '!=', 'PROCESSED')
                        ->whereBetween('r.created_at', [$from, $to]));
            })
            ->orderByDesc('r.id')
            ->get([
                'r.id', 'r.flight_booking_id', 'r.refund_reference', 'r.refund_type', 'r.refund_method', 'r.status',
                'r.refund_amount', 'r.cancellation_penalty', 'r.reason', 'r.created_at', 'r.processed_at',
                'b.booking_reference', 'b.contact_name', 'b.meta',
            ]);
    }

    private function createdBookings(?int $tenantId, Carbon $from, Carbon $to): Collection
    {
        return FlightBooking::query()
            ->when($tenantId, fn ($q) => $q->where('tenant_id', $tenantId))
            ->whereBetween('created_at', [$from, $to])
            ->get(['id', 'booking_status', 'payment_status', 'created_at']);
    }

    private function bookings(Collection $ids): Collection
    {
        if ($ids->isEmpty()) {
            return collect();
        }

        return $ids->chunk(500)->flatMap(fn (Collection $chunk) => FlightBooking::query()
            // The flight and its airports exactly as booked (not narrowed by catalogue filters).
            ->with([
                'flightInventory' => fn ($q) => $q->withoutGlobalScopes(),
                'flightInventory.originAirport' => fn ($q) => $q->withoutGlobalScopes()->select(['id', 'iata_code', 'city']),
                'flightInventory.destinationAirport' => fn ($q) => $q->withoutGlobalScopes()->select(['id', 'iata_code', 'city']),
            ])
            ->whereIn('id', $chunk->all())
            ->get())
            ->keyBy('id');
    }

    // ── sections ────────────────────────────────────────────────────────────

    private function daily(Carbon $from, Carbon $to, Collection $payments, Collection $processed, Collection $created): array
    {
        $day = fn ($value) => Carbon::parse($value)->toDateString();
        $sales = $payments->groupBy(fn ($p) => $day($p->paid_at));
        $paidBack = $processed->groupBy(fn ($r) => $day($r->processed_at ?? $r->created_at));
        $made = $created->groupBy(fn ($b) => $b->created_at->toDateString());

        $rows = [];
        foreach (CarbonPeriod::create($from->copy()->startOfDay(), $to->copy()->startOfDay()) as $date) {
            $key = $date->toDateString();
            $gross = round((float) ($sales->get($key)?->sum('amount') ?? 0), 2);
            $refunds = round((float) ($paidBack->get($key)?->sum('refund_amount') ?? 0), 2);
            $rows[] = [
                'date'             => $key,
                'bookings_created' => $made->get($key)?->count() ?? 0,
                'paid_bookings'    => $sales->get($key)?->pluck('flight_booking_id')->unique()->count() ?? 0,
                'gross_sales'      => $gross,
                'refunds_paid'     => $refunds,
                'net_sales'        => round($gross - $refunds, 2),
            ];
        }

        return $rows;
    }

    private function channels(Collection $bookings, Collection $paid, Collection $refunded): array
    {
        return $bookings->groupBy(fn ($b) => $this->channel($b))
            ->map(fn (Collection $rows, string $channel) => [
                'channel'       => $channel,
                'label'         => self::CHANNEL_LABELS[$channel] ?? $channel,
                'paid_bookings' => $rows->count(),
                'passengers'    => (int) $rows->sum(fn ($b) => $this->passengerCount($b)),
                'gross_sales'   => round((float) $rows->sum(fn ($b) => $paid->get($b->id, 0)), 2),
                'refunds_paid'  => round((float) $rows->sum(fn ($b) => $refunded->get($b->id, 0)), 2),
            ])
            ->sortByDesc('gross_sales')->values()->all();
    }

    /**
     * What the paid bookings were made of. "Taxes" are the airline taxes and
     * fees charged on the fare (GST included where the fare carries it).
     */
    private function tax(Collection $bookings, Collection $paid): array
    {
        $rows = $bookings->map(function (FlightBooking $booking) use ($paid) {
            [$listPrice, $taxes, $fee] = $this->bookingComponents($booking);
            $charged = round((float) $booking->total_amount, 2);
            $discount = round(max(0, $listPrice - $charged), 2);

            return [
                'booking_reference' => $booking->booking_reference,
                'date'              => optional($booking->confirmed_at ?? $booking->created_at)->toDateString(),
                'passengers'        => $this->passengerCount($booking),
                'base_fare'         => round(max(0, $charged - $taxes - $fee), 2),
                'taxes'             => $taxes,
                'convenience_fee'   => $fee,
                'discount'          => $discount,
                'booking_total'     => $charged,
                'amount_received'   => (float) $paid->get($booking->id, 0),
            ];
        })->sortBy('date')->values();

        $sum = fn (string $key) => round((float) $rows->sum($key), 2);

        return [
            'totals' => [
                'base_fare'       => $sum('base_fare'),
                'taxes'           => $sum('taxes'),
                'convenience_fee' => $sum('convenience_fee'),
                'discount'        => $sum('discount'),
                'booking_total'   => $sum('booking_total'),
                'amount_received' => $sum('amount_received'),
            ],
            'rows' => $rows->all(),
        ];
    }

    private function agents(Collection $bookings, Collection $paid, Collection $refunded): array
    {
        $byAgent = $bookings->filter(fn ($b) => $this->agentId($b))->groupBy(fn ($b) => $this->agentId($b));
        if ($byAgent->isEmpty()) {
            return [];
        }

        $agents = FlightAgent::query()->withoutGlobalScopes()->whereIn('id', $byAgent->keys()->all())->get(['id', 'name', 'code', 'agency_name', 'commission_rate'])->keyBy('id');

        return $byAgent->map(function (Collection $rows, $agentId) use ($agents, $paid, $refunded) {
            $agent = $agents->get($agentId);

            return [
                'agent_id'        => (int) $agentId,
                'agent'           => $agent?->agency_name ?: ($agent?->name ?? data_get($rows->first()->meta, 'agent_name', "Agent #{$agentId}")),
                'code'            => $agent?->code,
                'commission_rate' => $agent ? (float) $agent->commission_rate : null,
                'paid_bookings'   => $rows->count(),
                'passengers'      => (int) $rows->sum(fn ($b) => $this->passengerCount($b)),
                'gross_sales'     => round((float) $rows->sum(fn ($b) => $paid->get($b->id, 0)), 2),
                'commission'      => round((float) $rows->sum(fn ($b) => (float) data_get($b->meta, 'agent_commission', 0)), 2),
                'refunds_paid'    => round((float) $rows->sum(fn ($b) => $refunded->get($b->id, 0)), 2),
                'cancelled'       => $rows->where('booking_status', BookingStatus::CANCELLED)->count(),
            ];
        })->sortByDesc('gross_sales')->values()->all();
    }

    private function routes(Collection $bookings, Collection $paid): array
    {
        return $bookings->groupBy(fn ($b) => $this->routeKey($b))
            ->map(function (Collection $rows, string $route) use ($paid) {
                $first = $rows->first();
                $passengers = (int) $rows->sum(fn ($b) => $this->passengerCount($b));
                $gross = round((float) $rows->sum(fn ($b) => $paid->get($b->id, 0)), 2);

                return [
                    'route'               => $route,
                    'from_city'           => $first->flightInventory?->originAirport?->city,
                    'to_city'             => $first->flightInventory?->destinationAirport?->city,
                    'paid_bookings'       => $rows->count(),
                    'passengers'          => $passengers,
                    'gross_sales'         => $gross,
                    'average_per_passenger' => $passengers ? round($gross / $passengers, 2) : 0.0,
                ];
            })
            ->sortByDesc('gross_sales')->values()->all();
    }

    private function refundRows(Collection $refunds): array
    {
        return $refunds->map(fn ($r) => [
            'refund_reference'  => $r->refund_reference,
            'booking_reference' => $r->booking_reference,
            'customer'          => $r->contact_name,
            'type'              => $r->refund_type,
            'method'            => $r->refund_method,
            'status'            => $r->status,
            'amount'            => round((float) $r->refund_amount, 2),
            'charge_kept'       => round((float) $r->cancellation_penalty, 2),
            'reason'            => $r->reason,
            'raised_on'         => Carbon::parse($r->created_at)->toDateString(),
            'paid_on'           => $r->processed_at ? Carbon::parse($r->processed_at)->toDateString() : null,
        ])->values()->all();
    }

    // ── helpers ─────────────────────────────────────────────────────────────

    private function passengerCount(FlightBooking $booking): int
    {
        return (int) $booking->pax_count_adult + (int) $booking->pax_count_child + (int) $booking->pax_count_infant;
    }

    private function agentId(FlightBooking $booking): ?int
    {
        $id = (int) data_get($booking->meta, 'agent_id', 0);

        return $id > 0 ? $id : null;
    }

    private function channel(FlightBooking $booking): string
    {
        if ($this->agentId($booking)) {
            return 'B2B';
        }

        return data_get($booking->meta, 'b2b_channel') === 'TENANT_DIRECT' ? 'AGENCY' : 'B2C';
    }

    private function routeKey(FlightBooking $booking): string
    {
        $from = $booking->flightInventory?->originAirport?->iata_code
            ?? data_get($booking->itinerary, 'origin.code') ?? data_get($booking->itinerary, 'origin');
        $to = $booking->flightInventory?->destinationAirport?->iata_code
            ?? data_get($booking->itinerary, 'destination.code') ?? data_get($booking->itinerary, 'destination');

        return strtoupper(is_string($from) ? $from : '???') . ' → ' . strtoupper(is_string($to) ? $to : '???');
    }

    /**
     * [list price before discounts, taxes, convenience fee] for the whole
     * booking. The quote's breakdown holds one traveller's amounts per type.
     *
     * @return array{0: float, 1: float, 2: float}
     */
    private function bookingComponents(FlightBooking $booking): array
    {
        $parts = \Modules\Flight\Support\FlightBookingAmounts::components($booking);

        return [$parts['list_price'], $parts['taxes'], $parts['convenience_fee']];
    }
}
