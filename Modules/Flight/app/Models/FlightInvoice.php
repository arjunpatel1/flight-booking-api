<?php

namespace Modules\Flight\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Modules\Support\Eloquent\Model;

/** A GST invoice issued for a paid flight booking (kept exactly as issued). */
class FlightInvoice extends Model
{
    protected $table = 'flight_invoices';

    protected $fillable = [
        'tenant_id', 'flight_booking_id', 'invoice_number', 'financial_year', 'sequence', 'issued_at',
        'customer_name', 'customer_gstin', 'customer_company', 'place_of_supply', 'seller', 'lines', 'totals', 'currency',
    ];

    protected function casts(): array
    {
        return [
            'issued_at' => 'datetime',
            'seller'    => 'array',
            'lines'     => 'array',
            'totals'    => 'array',
        ];
    }

    public function booking(): BelongsTo
    {
        return $this->belongsTo(FlightBooking::class, 'flight_booking_id');
    }
}
