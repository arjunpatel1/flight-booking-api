<?php

namespace Modules\Flight\Support;

use Carbon\CarbonImmutable;
use Throwable;

/**
 * Flight time between take-off and landing. Both times are the local clock
 * time at their own airport, so each is read in that airport's time zone:
 * Bengaluru 02:10 to Kuwait 05:30 is 5h 50m, not 3h 20m.
 */
final class FlightDuration
{
    public static function minutes(?string $departure, ?string $arrival, ?string $originTimezone = null, ?string $destinationTimezone = null): ?int
    {
        if (blank($departure) || blank($arrival)) {
            return null;
        }

        try {
            $dep = self::parse((string) $departure, $originTimezone);
            $arr = self::parse((string) $arrival, $destinationTimezone);
            $minutes = (int) round(($arr->getTimestamp() - $dep->getTimestamp()) / 60);
            // Landing "earlier" than take-off means the next day.
            if ($minutes <= 0) {
                $minutes += 1440;
            }

            return $minutes > 0 ? $minutes : null;
        } catch (Throwable) {
            return null;
        }
    }

    private static function parse(string $value, ?string $timezone): CarbonImmutable
    {
        $zone = self::zone($timezone);
        $value = trim($value);
        // A bare clock time is placed on a fixed day so both ends compare.
        if (! self::hasDate($value)) {
            $value = CarbonImmutable::now($zone)->toDateString() . ' ' . $value;
        }

        return CarbonImmutable::parse($value, $zone);
    }

    private static function hasDate(string $value): bool
    {
        return (bool) preg_match('/\d{4}-\d{2}-\d{2}/', $value);
    }

    private static function zone(?string $timezone): string
    {
        $timezone = trim((string) $timezone);

        return $timezone !== '' && in_array($timezone, timezone_identifiers_list(), true)
            ? $timezone
            : (string) config('app.timezone', 'UTC');
    }
}
