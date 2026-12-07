<?php

namespace Modules\Flight\Support;

use Modules\Flight\Models\FlightBooking;

/**
 * How a booking's total splits into fare, taxes and convenience fee.
 *
 * The quote's breakdown holds one traveller's amounts per passenger type
 * (passenger_prices); older quotes priced by seat count hold one traveller's
 * amounts, paid once per seat. The booking total is for everyone, after any
 * discount.
 */
final class FlightBookingAmounts
{
    /** @return array{taxes: float, convenience_fee: float, list_price: float} for the whole booking */
    public static function components(FlightBooking $booking): array
    {
        $pricing = (array) ($booking->pricing_breakdown ?? []);
        $byType = array_filter((array) ($pricing['passenger_prices'] ?? []), 'is_array');

        if ($byType !== []) {
            $list = $taxes = $fee = 0.0;
            foreach ($byType as $type) {
                $count = max(0, (int) ($type['count'] ?? 0));
                $list += (float) ($type['subtotal'] ?? ($count * (float) ($type['unit'] ?? 0)));
                $taxes += $count * (float) ($type['taxes'] ?? 0);
                $fee += $count * (float) ($type['convenience_fee'] ?? 0);
            }

            return ['taxes' => round($taxes, 2), 'convenience_fee' => round($fee, 2), 'list_price' => round($list, 2)];
        }

        $passengers = (int) $booking->pax_count_adult + (int) $booking->pax_count_child + (int) $booking->pax_count_infant;
        $seats = (int) data_get($booking->itinerary, 'quantity', 0) ?: max(1, $passengers);
        $unit = (float) ($pricing['final_customer_price'] ?? 0);

        return [
            'taxes'           => round($seats * ((float) ($pricing['taxes'] ?? 0) + (float) ($pricing['gst'] ?? 0)), 2),
            'convenience_fee' => round($seats * (float) ($pricing['convenience_fee'] ?? 0), 2),
            'list_price'      => round($unit > 0 ? $unit * $seats : (float) $booking->total_amount, 2),
        ];
    }

    /**
     * The fare the traveller paid: the booking total less taxes and the
     * convenience fee (a discount lowers it). Agent commission is a share of
     * this, never of the taxes or fees.
     */
    public static function fare(FlightBooking $booking): float
    {
        $parts = self::components($booking);

        return round(max(0.0, (float) $booking->total_amount - $parts['taxes'] - $parts['convenience_fee']), 2);
    }

    /** An agent's commission at $ratePercent of the fare. */
    public static function commission(FlightBooking $booking, float $ratePercent): float
    {
        return round(self::fare($booking) * max(0.0, $ratePercent) / 100, 2);
    }
}
