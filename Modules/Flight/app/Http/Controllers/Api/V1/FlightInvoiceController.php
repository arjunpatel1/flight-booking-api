<?php

namespace Modules\Flight\Http\Controllers\Api\V1;

use DomainException;
use Illuminate\Http\Request;
use Modules\Core\Http\Controllers\Controller;
use Modules\Flight\Http\Middleware\EnsureFlightBookingAccess;
use Modules\Flight\Models\FlightBooking;
use Modules\Flight\Models\FlightCustomer;
use Modules\Flight\Services\Customer\FlightCustomerOtpService;
use Modules\Flight\Services\Invoice\FlightInvoiceService;
use Modules\Support\ApiResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * The GST invoice of a paid booking, as a print-ready page or a PDF.
 *
 * GET /api/v1/flight/bookings/{identifier}/invoice                (staff, owner, or guest token)
 * GET /api/v1/flight/customer-auth/bookings/{identifier}/invoice  (signed-in customer)
 *     ?format=pdf|html  &gstin=&company=  (a business GSTIN, the first time only)
 */
class FlightInvoiceController extends Controller
{
    public function __construct(private readonly FlightInvoiceService $invoices) {}

    public function show(Request $request, string $identifier): Response
    {
        // The booking EnsureFlightBookingAccess cleared this request for.
        $booking = $request->attributes->get(EnsureFlightBookingAccess::ATTRIBUTE);
        abort_unless($booking instanceof FlightBooking, 404, 'Booking not found.');

        return $this->respond($request, $booking);
    }

    public function showForCustomer(Request $request, string $identifier, FlightCustomerOtpService $customers): Response
    {
        $customer = $request->user('sanctum');
        abort_unless($customer instanceof FlightCustomer, 401);

        $booking = $customers->ownedBy(FlightBooking::query(), $customer)
            ->where('booking_reference', $identifier)
            ->first();
        abort_unless($booking, 404, 'Booking not found.');

        return $this->respond($request, $booking);
    }

    private function respond(Request $request, FlightBooking $booking): Response
    {
        $data = $request->validate([
            'format'  => ['nullable', 'in:pdf,html'],
            'gstin'   => ['nullable', 'string', 'max:15'],
            'company' => ['nullable', 'string', 'max:150'],
        ]);

        try {
            $invoice = $this->invoices->issue($booking, $data['gstin'] ?? null, $data['company'] ?? null);
        } catch (DomainException $error) {
            return ApiResponse::errors(null, $error->getMessage(), 422);
        }

        $file = 'invoice-' . preg_replace('/[^A-Za-z0-9-]/', '-', $invoice->invoice_number);
        if (($data['format'] ?? 'pdf') === 'pdf' && ($pdf = $this->invoices->renderPdf($invoice))) {
            return response($pdf, 200, [
                'Content-Type'        => 'application/pdf',
                'Content-Disposition' => "attachment; filename=\"{$file}.pdf\"",
                'Cache-Control'       => 'no-cache, private',
            ]);
        }

        // No PDF engine on this server: the print-ready page (Print → Save as PDF).
        return response($this->invoices->renderHtml($invoice), 200, [
            'Content-Type'   => 'text/html; charset=UTF-8',
            'Cache-Control'  => 'no-cache, private',
            'X-Invoice-Number' => $invoice->invoice_number,
        ]);
    }
}
