<?php

namespace Modules\Flight\Http\Controllers\Api\V1;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\Core\Http\Controllers\Controller;
use Modules\Flight\Services\Customer\FlightCustomerDirectoryService;
use Modules\Saas\Support\TenantContext;
use Modules\Support\ApiResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * The agency's customers (everyone who booked with it), for its administrators.
 *
 * GET /api/v1/flight/customers?search=&page=&per_page=
 * GET /api/v1/flight/customers/export          (CSV)
 * GET /api/v1/flight/customers/{key}
 */
class FlightCustomerAdminController extends Controller
{
    public function __construct(private readonly FlightCustomerDirectoryService $directory) {}

    public function index(Request $request): JsonResponse
    {
        $data = $request->validate([
            'search'   => ['nullable', 'string', 'max:120'],
            'page'     => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        return ApiResponse::success($this->directory->list(
            $this->tenantId($request), $data['search'] ?? null, (int) ($data['page'] ?? 1), (int) ($data['per_page'] ?? 20),
        ));
    }

    public function show(Request $request, string $key): JsonResponse
    {
        abort_unless((bool) preg_match('/^(account|phone|email)-[A-Za-z0-9]{1,40}$/', $key), 404);
        $customer = $this->directory->show($this->tenantId($request), $key);
        abort_unless($customer, 404, 'Customer not found.');

        return ApiResponse::success($customer);
    }

    public function export(Request $request): StreamedResponse
    {
        $rows = $this->directory->all($this->tenantId($request));
        $columns = [
            'Name' => 'name', 'Email' => 'email', 'Mobile' => 'phone', 'Type' => 'type', 'Frequent flyer no.' => 'frequent_flyer_number',
            'Bookings' => 'bookings', 'Paid bookings' => 'paid_bookings', 'Cancelled' => 'cancelled', 'Total spent' => 'total_spent',
            'First booking' => 'first_booking_at', 'Last booking' => 'last_booking_at',
        ];

        return response()->streamDownload(function () use ($rows, $columns): void {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF");
            fputcsv($out, array_keys($columns));
            $safe = fn ($value) => is_string($value) && preg_match('/^[=+\-@\t\r]/', $value) ? "'" . $value : $value;
            foreach ($rows as $row) {
                fputcsv($out, array_map(fn (string $key) => $safe($row[$key] ?? ''), array_values($columns)));
            }
            fclose($out);
        }, 'flight-customers-' . now()->toDateString() . '.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    /** The admin's own agency; for the Super Admin, the one chosen in the Tenant filter (or all). */
    private function tenantId(Request $request): ?int
    {
        $user = $request->user();
        if ($user && method_exists($user, 'isSuperAdmin') && $user->isSuperAdmin()) {
            return app(TenantContext::class)->id();
        }

        $tenantId = $user && method_exists($user, 'tenantId') ? $user->tenantId() : null;
        abort_unless($tenantId, 403, 'Customers are available to agency administrators.');

        return (int) $tenantId;
    }
}
