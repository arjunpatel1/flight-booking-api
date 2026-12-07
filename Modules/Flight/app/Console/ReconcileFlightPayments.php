<?php

namespace Modules\Flight\Console;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Modules\Flight\Enums\BookingStatus;
use Modules\Flight\Enums\FlightPaymentStatus;
use Modules\Flight\Enums\PaymentStatus;
use Modules\Flight\Models\FlightBooking;
use Modules\Flight\Models\FlightPayment;
use Modules\Flight\Services\Payment\FlightPaymentService;

/**
 * Finishes online payments the customer completed but the site never heard
 * about (browser closed before returning, webhook lost or not set up).
 *
 * For each booking still waiting on a recent gateway payment, it asks the
 * agency's own gateway, whichever one that agency enabled (its Direct UPI QR
 * or its own Razorpay account), whether the money really arrived. Only the
 * gateway's own answer marks a booking paid; nothing from the browser is used.
 */
class ReconcileFlightPayments extends Command
{
    protected $signature = 'flight:reconcile-payments
        {--minutes=1440 : How far back to look for unfinished payments}
        {--grace=2 : Minutes to leave a new payment alone (the customer may still be paying)}';

    protected $description = 'Ask each agency\'s payment gateway about unfinished flight payments and complete the paid ones.';

    public function handle(FlightPaymentService $payments): int
    {
        $since = now()->subMinutes(max(1, (int) $this->option('minutes')));
        $settled = now()->subMinutes(max(0, (int) $this->option('grace')));

        $bookingIds = FlightPayment::query()
            ->whereIn('gateway', ['direct_upi', 'razorpay'])
            ->whereNotNull('gateway_order_id')
            ->whereIn('status', [FlightPaymentStatus::INITIATED->value, FlightPaymentStatus::PENDING->value, FlightPaymentStatus::AUTHORIZED->value])
            ->whereBetween('created_at', [$since, $settled])
            ->distinct()
            ->pluck('flight_booking_id');

        $paid = 0;
        $checked = 0;
        foreach ($bookingIds as $bookingId) {
            $booking = FlightBooking::query()->find($bookingId);
            if (! $booking
                || $booking->payment_status === PaymentStatus::PAID
                || in_array($booking->booking_status, [BookingStatus::CANCELLED, BookingStatus::FAILED, BookingStatus::COMPLETED], true)) {
                continue;
            }

            $checked++;
            try {
                if ($payments->confirmFromGateway($booking)['paid']) {
                    $paid++;
                    Log::info('Flight payment reconciled from the gateway', ['booking' => $booking->booking_reference]);
                }
            } catch (\Throwable $error) {
                // One gateway being unreachable must not stop the others.
                Log::warning('Flight payment reconciliation could not check a booking', [
                    'booking' => $booking->booking_reference,
                    'error'   => $error->getMessage(),
                ]);
            }
        }

        $this->info("Checked {$checked} booking(s); {$paid} confirmed as paid.");

        return self::SUCCESS;
    }
}
