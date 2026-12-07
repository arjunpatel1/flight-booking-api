<?php

namespace Modules\Flight\Http\Controllers\Api\V1;

use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\Core\Http\Controllers\Controller;
use Modules\Flight\Services\Report\FlightProfitService;
use Modules\Flight\Services\Report\FlightReportService;
use Modules\Saas\Support\TenantContext;
use Modules\Support\ApiResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Flight sales reports for agency administrators.
 *
 * GET /api/v1/flight/reports?from=YYYY-MM-DD&to=YYYY-MM-DD
 * GET /api/v1/flight/reports/export/{section}?from=&to=   (CSV)
 */
class FlightReportController extends Controller
{
    /** CSV columns per section: header => row key. */
    private const EXPORTS = [
        'daily' => [
            'Date' => 'date', 'Bookings created' => 'bookings_created', 'Paid bookings' => 'paid_bookings',
            'Gross sales' => 'gross_sales', 'Refunds paid' => 'refunds_paid', 'Net sales' => 'net_sales',
        ],
        'channels' => [
            'Channel' => 'label', 'Paid bookings' => 'paid_bookings', 'Passengers' => 'passengers',
            'Gross sales' => 'gross_sales', 'Refunds paid' => 'refunds_paid',
        ],
        'tax' => [
            'Booking' => 'booking_reference', 'Date' => 'date', 'Passengers' => 'passengers', 'Base fare' => 'base_fare',
            'Taxes & fees' => 'taxes', 'Convenience fee' => 'convenience_fee', 'Discount' => 'discount',
            'Booking total' => 'booking_total', 'Amount received' => 'amount_received',
        ],
        'agents' => [
            'Agent' => 'agent', 'Code' => 'code', 'Commission rate %' => 'commission_rate', 'Paid bookings' => 'paid_bookings',
            'Passengers' => 'passengers', 'Gross sales' => 'gross_sales', 'Commission' => 'commission',
            'Refunds paid' => 'refunds_paid', 'Cancelled' => 'cancelled',
        ],
        'routes' => [
            'Route' => 'route', 'From' => 'from_city', 'To' => 'to_city', 'Paid bookings' => 'paid_bookings',
            'Passengers' => 'passengers', 'Gross sales' => 'gross_sales', 'Average per passenger' => 'average_per_passenger',
        ],
        'profit' => [
            'Flight' => 'flight_number', 'Route' => 'route', 'Flight date' => 'flight_date', 'Purchased on' => 'purchase_date',
            'Seats bought' => 'seats_bought', 'Seats sold' => 'seats_sold', 'Seats unsold' => 'seats_unsold',
            'Invested' => 'cost', 'Income' => 'income', 'Refunds' => 'refunds', 'Agent commission' => 'agent_commission',
            'Gateway charges' => 'gateway_fees', 'Net income' => 'net_income', 'Profit / loss' => 'profit',
            'Margin %' => 'margin_percent', 'Unsold seat cost' => 'unsold_seat_cost', 'Status' => 'status',
            'Seats to break even' => 'seats_to_break_even',
        ],
        'refunds' => [
            'Refund' => 'refund_reference', 'Booking' => 'booking_reference', 'Customer' => 'customer', 'Type' => 'type',
            'Method' => 'method', 'Status' => 'status', 'Amount' => 'amount', 'Charge kept' => 'charge_kept',
            'Reason' => 'reason', 'Raised on' => 'raised_on', 'Paid on' => 'paid_on',
        ],
    ];

    public function __construct(
        private readonly FlightReportService $reports,
        private readonly FlightProfitService $profits,
    ) {}

    /** Profit and loss on purchased seat blocks, by flight date. GET /api/v1/flight/reports/profit */
    public function profit(Request $request): JsonResponse
    {
        [$from, $to] = $this->period($request);

        return ApiResponse::success($this->profits->build($this->tenantId($request), $from, $to));
    }

    public function index(Request $request): JsonResponse
    {
        [$from, $to] = $this->period($request);

        return ApiResponse::success($this->reports->build($this->tenantId($request), $from, $to));
    }

    public function export(Request $request, string $section): StreamedResponse
    {
        abort_unless(isset(self::EXPORTS[$section]), 404);
        [$from, $to] = $this->period($request);

        if ($section === 'profit') {
            $report = $this->profits->build($this->tenantId($request), $from, $to);
            $rows = $report['flights'];
        } else {
            $report = $this->reports->build($this->tenantId($request), $from, $to);
            $rows = $section === 'tax' ? $report['tax']['rows'] : $report[$section];
        }
        $columns = self::EXPORTS[$section];
        $name = "flight-{$section}-report-{$report['period']['from']}-to-{$report['period']['to']}.csv";

        return response()->streamDownload(function () use ($rows, $columns): void {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF"); // Excel opens UTF-8 (₹) correctly
            fputcsv($out, array_keys($columns));
            // Cells starting with = + - @ would run as formulas in Excel.
            $safe = fn ($value) => is_string($value) && preg_match('/^[=+\-@\t\r]/', $value) ? "'" . $value : $value;
            foreach ($rows as $row) {
                fputcsv($out, array_map(fn (string $key) => $safe($row[$key] ?? ''), array_values($columns)));
            }
            fclose($out);
        }, $name, ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    /** From / to dates (default: the last 30 days), at most a year apart. */
    private function period(Request $request): array
    {
        $data = $request->validate([
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to'   => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
        ]);

        $to = isset($data['to']) ? Carbon::parse($data['to']) : Carbon::today();
        $from = isset($data['from']) ? Carbon::parse($data['from']) : $to->copy()->subDays(29);
        abort_if($from->diffInDays($to) > 366, 422, 'Choose a period of at most one year.');

        return [$from, $to];
    }

    /**
     * The agency the report is for: always the admin's own. The platform Super
     * Admin sees the agency chosen in the Tenant filter, or all agencies.
     */
    private function tenantId(Request $request): ?int
    {
        $user = $request->user();
        if ($user && method_exists($user, 'isSuperAdmin') && $user->isSuperAdmin()) {
            return app(TenantContext::class)->id();
        }

        $tenantId = $user && method_exists($user, 'tenantId') ? $user->tenantId() : null;
        abort_unless($tenantId, 403, 'Reports are available to agency administrators.');

        return (int) $tenantId;
    }
}
