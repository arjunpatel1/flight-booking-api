<?php

namespace Modules\Flight\Services\Ancillary;

use Modules\Saas\Models\Tenant;

/**
 * What an add-on costs, decided by the server. The agency's own catalogue
 * (Flight → Ancillaries, saved in its settings) wins; until it saves one, the
 * website shows the built-in catalogue below, so the same prices apply here.
 * Keep DEFAULTS in step with DEFAULT_ANCILLARIES_CATALOG in the web app
 * (src/contracts/types/flight.ts).
 */
class FlightAncillaryCatalog
{
    /** A meal chosen from the onboard menu and paid to the cabin crew. */
    public const PAY_ONBOARD_MEAL = 'MEAL-ONBOARD';

    /** code => price (INR), from the web app's built-in catalogue. */
    private const DEFAULTS = [
        'BAG-ECO-15KG' => 0, 'BAG-ECO-5KG' => 650, 'BAG-ECO-10KG' => 1200, 'BAG-ECO-20KG' => 2300,
        'BAG-PE-20KG' => 0, 'BAG-PE-5KG' => 550, 'BAG-PE-10KG' => 1000, 'BAG-PE-20KG-ADD' => 1900,
        'BAG-BIZ-30KG' => 0, 'BAG-BIZ-10KG' => 800, 'BAG-BIZ-20KG' => 1500,
        'BAG-FIRST-40KG' => 0, 'BAG-FIRST-15KG' => 900,
        'MEAL-ECO-BEV' => 0, 'MEAL-ECO-THALI' => 350, 'MEAL-ECO-BIRYANI' => 450, 'MEAL-ECO-PANEER' => 250,
        'MEAL-PE-BENTO' => 280, 'MEAL-PE-GRILLED' => 380, 'MEAL-PE-BARISTA' => 180,
        'MEAL-BIZ-CHEF' => 0, 'MEAL-BIZ-BUBBLES' => 750, 'MEAL-BIZ-SALMON' => 0,
        'MEAL-FIRST-FEAST' => 0, 'MEAL-FIRST-CAVIAR' => 1200,
        'SRV-ECO-LOUNGE' => 1400, 'SRV-PE-LOUNGE' => 1100, 'SRV-BIZ-LOUNGE' => 0, 'SRV-FIRST-SUITE' => 0,
        'SRV-ECO-PRIORITY' => 400, 'SRV-PE-BAGGAGE' => 250, 'SRV-BIZ-LIMO' => 1600, 'SRV-FIRST-ESCORT' => 0,
    ];

    /**
     * The price of an add-on by its code, or null when the agency doesn't
     * offer it (unknown, or switched off in its catalogue).
     */
    public function priceFor(?int $tenantId, string $code): ?float
    {
        $code = strtoupper(trim($code));
        if ($code === self::PAY_ONBOARD_MEAL) {
            return 0.0;
        }

        $saved = $tenantId
            ? data_get(Tenant::query()->withoutGlobalScopes()->find($tenantId)?->settings, 'flight_booking.configurations.ancillaries_catalog')
            : null;

        if (is_array($saved)) {
            foreach (['baggage', 'meals', 'lounge', 'special'] as $group) {
                foreach ((array) ($saved[$group] ?? []) as $item) {
                    if (is_array($item) && strtoupper((string) ($item['code'] ?? '')) === $code) {
                        if (array_key_exists('is_active', $item) && ! $item['is_active']) {
                            return null;
                        }

                        return max(0.0, round((float) ($item['price'] ?? 0), 2));
                    }
                }
            }

            return null;
        }

        return array_key_exists($code, self::DEFAULTS) ? (float) self::DEFAULTS[$code] : null;
    }
}
