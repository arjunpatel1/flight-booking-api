<?php

namespace Tests\Unit\Flight;

use Modules\Flight\Support\FlightDuration;
use Tests\TestCase;

class FlightDurationTest extends TestCase
{
    public function test_each_time_is_read_in_its_own_airports_time_zone(): void
    {
        // Bengaluru 02:10 IST to Kuwait 05:30 AST is 5h 50m.
        $this->assertSame(350, FlightDuration::minutes('02:10:00', '05:30:00', 'Asia/Kolkata', 'Asia/Kuwait'));
        $this->assertSame(350, FlightDuration::minutes('2026-12-24 02:10:00', '2026-12-24 05:30:00', 'Asia/Kolkata', 'Asia/Kuwait'));
    }

    public function test_same_zone_and_overnight_flights(): void
    {
        $this->assertSame(135, FlightDuration::minutes('06:00', '08:15', 'Asia/Kolkata', 'Asia/Kolkata'));
        $this->assertSame(150, FlightDuration::minutes('23:00', '01:30', 'Asia/Kolkata', 'Asia/Kolkata'));
        $this->assertSame(135, FlightDuration::minutes('06:00', '08:15'));
        $this->assertNull(FlightDuration::minutes(null, '08:15'));
    }
}
