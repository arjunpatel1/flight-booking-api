<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The agency enters adult, child and infant prices for each fare family on a
 * route, but only the adult price used to reach the bookable fare, so children
 * and lap infants were charged the adult fare. Route saves now copy the child
 * and infant prices onto the fare (metadata.pax_prices); this fills them in for
 * fares saved before that, matching each route to its flight the same way the
 * route screen does (flight number, airports, departure time, fare family).
 * Fares that already have pax_prices are left alone.
 */
return new class extends Migration
{
    public function up(): void
    {
        $routes = DB::table('flight_routes')
            ->whereNotNull('fare_family_pax_prices')
            ->whereNotNull('flight_number')
            ->get(['id', 'tenant_id', 'flight_number', 'origin_airport_id', 'destination_airport_id', 'flight_time', 'child_price', 'infant_price', 'fare_family_pax_prices']);

        foreach ($routes as $route) {
            $paxPrices = json_decode((string) $route->fare_family_pax_prices, true);
            if (! is_array($paxPrices) || $paxPrices === []) {
                continue;
            }

            $flightNumber = strtoupper(trim((string) $route->flight_number));
            $inventoryIds = DB::table('flight_inventories')
                ->where('tenant_id', $route->tenant_id)
                ->whereRaw('UPPER(TRIM(flight_number)) = ?', [$flightNumber])
                ->where('origin_airport_id', $route->origin_airport_id)
                ->where('destination_airport_id', $route->destination_airport_id)
                ->when($route->flight_time, fn ($query) => $query->whereRaw('LEFT(departure_time, 5) = ?', [substr((string) $route->flight_time, 0, 5)]))
                ->pluck('id');
            if ($inventoryIds->isEmpty()) {
                continue;
            }

            foreach ($paxPrices as $familyCode => $prices) {
                if (! is_array($prices)) {
                    continue;
                }

                $fares = DB::table('flight_fares')
                    ->whereIn('flight_inventory_id', $inventoryIds)
                    ->whereRaw('UPPER(fare_family_code) = ?', [strtoupper((string) $familyCode)])
                    ->get(['id', 'supplier_fare', 'metadata']);

                foreach ($fares as $fare) {
                    $metadata = json_decode((string) $fare->metadata, true) ?: [];
                    if (isset($metadata['pax_prices'])) {
                        continue;
                    }

                    $adult = (float) $fare->supplier_fare;
                    $pick = function (string $type) use ($prices, $route, $adult): float {
                        $value = $prices[$type] ?? $route->{"{$type}_price"} ?? null;

                        return is_numeric($value) && (float) $value >= 0 ? (float) $value : $adult;
                    };

                    $metadata['pax_prices'] = ['child' => $pick('child'), 'infant' => $pick('infant')];
                    DB::table('flight_fares')->where('id', $fare->id)->update(['metadata' => json_encode($metadata)]);
                }
            }
        }
    }

    public function down(): void
    {
        DB::table('flight_fares')->whereNotNull('metadata')->orderBy('id')->each(function ($fare) {
            $metadata = json_decode((string) $fare->metadata, true);
            if (is_array($metadata) && array_key_exists('pax_prices', $metadata)) {
                unset($metadata['pax_prices']);
                DB::table('flight_fares')->where('id', $fare->id)->update(['metadata' => $metadata ? json_encode($metadata) : null]);
            }
        });
    }
};
