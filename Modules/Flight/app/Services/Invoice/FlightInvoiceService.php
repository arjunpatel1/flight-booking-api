<?php

namespace Modules\Flight\Services\Invoice;

use Carbon\Carbon;
use DomainException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Modules\Flight\Enums\PaymentStatus;
use Modules\Flight\Models\FlightBooking;
use Modules\Flight\Models\FlightInvoice;
use Modules\Flight\Support\FlightBookingAmounts;
use Modules\Saas\Models\Tenant;

/**
 * GST invoices for paid flight bookings.
 *
 * The agency sells the ticket as the airline's agent: the air fare and the
 * airline's taxes are collected on the airline's behalf (shown, not taxed
 * again). The agency's own service is its convenience fee, which includes GST
 * at the agency's rate (18% by default, SAC 998551): CGST + SGST when the
 * place of supply is the agency's state, IGST otherwise. Place of supply is the
 * customer's GSTIN state when they give one, else the agency's state.
 *
 * An invoice is issued once per booking, numbered PREFIX/FY/0001 in an
 * unbroken sequence per agency and financial year (April–March), and kept
 * exactly as issued.
 */
class FlightInvoiceService
{
    public const DEFAULT_SAC = '998551';
    public const DEFAULT_RATE = 18.0;

    /** GST state and union territory codes. */
    public const STATES = [
        '01' => 'Jammu and Kashmir', '02' => 'Himachal Pradesh', '03' => 'Punjab', '04' => 'Chandigarh', '05' => 'Uttarakhand',
        '06' => 'Haryana', '07' => 'Delhi', '08' => 'Rajasthan', '09' => 'Uttar Pradesh', '10' => 'Bihar', '11' => 'Sikkim',
        '12' => 'Arunachal Pradesh', '13' => 'Nagaland', '14' => 'Manipur', '15' => 'Mizoram', '16' => 'Tripura', '17' => 'Meghalaya',
        '18' => 'Assam', '19' => 'West Bengal', '20' => 'Jharkhand', '21' => 'Odisha', '22' => 'Chhattisgarh', '23' => 'Madhya Pradesh',
        '24' => 'Gujarat', '26' => 'Dadra and Nagar Haveli and Daman and Diu', '27' => 'Maharashtra', '29' => 'Karnataka', '30' => 'Goa',
        '31' => 'Lakshadweep', '32' => 'Kerala', '33' => 'Tamil Nadu', '34' => 'Puducherry', '35' => 'Andaman and Nicobar Islands',
        '36' => 'Telangana', '37' => 'Andhra Pradesh', '38' => 'Ladakh', '97' => 'Other Territory',
    ];

    /** The agency's invoice details (Booking Settings → GST invoice). */
    public function sellerDetails(?Tenant $tenant): array
    {
        $saved = (array) data_get($tenant?->settings, 'flight_booking.invoice', []);
        $gstin = strtoupper(trim((string) ($saved['gstin'] ?? '')));
        $stateCode = (string) ($saved['state_code'] ?? '') ?: ($gstin !== '' ? substr($gstin, 0, 2) : '');

        return [
            'legal_name'       => trim((string) ($saved['legal_name'] ?? '')) ?: (string) ($tenant?->legal_name ?: $tenant?->name ?: config('app.name')),
            'gstin'            => $gstin ?: null,
            'address'          => trim((string) ($saved['address'] ?? '')) ?: null,
            'state_code'       => $stateCode ?: null,
            'state'            => self::STATES[$stateCode] ?? null,
            'email'            => $tenant?->contact_email,
            'phone'            => $tenant?->contact_phone,
            'invoice_prefix'   => trim((string) ($saved['invoice_prefix'] ?? '')) ?: 'INV',
            'sac_code'         => (string) ($saved['sac_code'] ?? '') ?: self::DEFAULT_SAC,
            'service_gst_rate' => isset($saved['service_gst_rate']) && $saved['service_gst_rate'] !== '' ? (float) $saved['service_gst_rate'] : self::DEFAULT_RATE,
        ];
    }

    /** The agency has entered what a GST invoice needs. */
    public function sellerReady(array $seller): bool
    {
        return filled($seller['gstin']) && filled($seller['address']) && filled($seller['state_code']);
    }

    /**
     * The booking's invoice, issued on first request. A customer GSTIN can be
     * given only the first time; after that the invoice never changes.
     */
    public function issue(FlightBooking $booking, ?string $customerGstin = null, ?string $customerCompany = null): FlightInvoice
    {
        if ($existing = FlightInvoice::query()->where('flight_booking_id', $booking->id)->first()) {
            return $existing;
        }
        if (! in_array($booking->payment_status, [PaymentStatus::PAID, PaymentStatus::REFUNDED], true)) {
            throw new DomainException('An invoice is issued once the booking is paid.');
        }

        $tenant = Tenant::query()->withoutGlobalScopes()->find($booking->tenant_id);
        $seller = $this->sellerDetails($tenant);
        if (! $this->sellerReady($seller)) {
            throw new DomainException('The agency has not added its GST details yet (Booking & Ticket Settings → GST invoice).');
        }

        $customerGstin = $customerGstin ? strtoupper(trim($customerGstin)) : null;
        if ($customerGstin && ! preg_match('/^[0-9]{2}[A-Z]{5}[0-9]{4}[A-Z][1-9A-Z]Z[0-9A-Z]$/', $customerGstin)) {
            throw new DomainException('Enter a valid 15-character GSTIN.');
        }

        return DB::transaction(function () use ($booking, $tenant, $seller, $customerGstin, $customerCompany) {
            // One numbering sequence per agency: lock the agency while numbering.
            Tenant::query()->withoutGlobalScopes()->whereKey($tenant->id)->lockForUpdate()->first();
            if ($existing = FlightInvoice::query()->where('flight_booking_id', $booking->id)->first()) {
                return $existing;
            }

            $issuedAt = now();
            $fy = $this->financialYear($issuedAt);
            $sequence = (int) FlightInvoice::query()->where('tenant_id', $tenant->id)->where('financial_year', $fy)->max('sequence') + 1;
            $placeOfSupply = $customerGstin ? substr($customerGstin, 0, 2) : $seller['state_code'];
            [$lines, $totals] = $this->amounts($booking, $seller, $placeOfSupply);

            return FlightInvoice::query()->create([
                'tenant_id'         => $tenant->id,
                'flight_booking_id' => $booking->id,
                'invoice_number'    => sprintf('%s/%s/%04d', $seller['invoice_prefix'], $fy, $sequence),
                'financial_year'    => $fy,
                'sequence'          => $sequence,
                'issued_at'         => $issuedAt,
                'customer_name'     => $booking->contact_name,
                'customer_gstin'    => $customerGstin,
                'customer_company'  => $customerCompany ? mb_substr(trim($customerCompany), 0, 150) : null,
                'place_of_supply'   => $placeOfSupply,
                'seller'            => $seller,
                'lines'             => $lines,
                'totals'            => $totals,
                'currency'          => $booking->currency ?: 'INR',
            ]);
        });
    }

    /** "2026-27" for any date from 1 April 2026 to 31 March 2027. */
    public function financialYear(Carbon $date): string
    {
        $start = $date->month >= 4 ? $date->year : $date->year - 1;

        return sprintf('%d-%02d', $start, ($start + 1) % 100);
    }

    /** @return array{0: array, 1: array} */
    private function amounts(FlightBooking $booking, array $seller, ?string $placeOfSupply): array
    {
        $parts = FlightBookingAmounts::components($booking);
        $fee = round($parts['convenience_fee'], 2);
        $taxes = round($parts['taxes'], 2);
        $fare = FlightBookingAmounts::fare($booking);
        $rate = max(0.0, (float) $seller['service_gst_rate']);

        // The fee includes GST: taxable value = fee / (1 + rate).
        $taxable = $rate > 0 ? round($fee / (1 + $rate / 100), 2) : $fee;
        $gst = round($fee - $taxable, 2);
        $intraState = $placeOfSupply !== null && $placeOfSupply === $seller['state_code'];
        $cgst = $intraState ? round($gst / 2, 2) : 0.0;
        $sgst = $intraState ? round($gst - $cgst, 2) : 0.0;
        $igst = $intraState ? 0.0 : $gst;

        $passengers = (int) $booking->pax_count_adult + (int) $booking->pax_count_child + (int) $booking->pax_count_infant;
        $route = $this->route($booking);

        $lines = [
            ['description' => "Air fare{$route} — {$passengers} passenger(s), collected on behalf of the airline", 'sac' => null, 'taxable_value' => 0.0, 'amount' => $fare, 'kind' => 'pure_agent'],
            ['description' => 'Airline taxes and fees, collected on behalf of the airline', 'sac' => null, 'taxable_value' => 0.0, 'amount' => $taxes, 'kind' => 'pure_agent'],
        ];
        if ($fee > 0) {
            $lines[] = ['description' => 'Booking service (convenience) fee', 'sac' => $seller['sac_code'], 'taxable_value' => $taxable, 'amount' => $taxable, 'kind' => 'service'];
        }

        $total = round($fare + $taxes + $fee, 2);

        return [$lines, [
            'pure_agent_amount' => round($fare + $taxes, 2),
            'taxable_value'     => $taxable,
            'gst_rate'          => $rate,
            'cgst'              => $cgst,
            'sgst'              => $sgst,
            'igst'              => $igst,
            'total_gst'         => $gst,
            'invoice_total'     => $total,
            'booking_total'     => round((float) $booking->total_amount, 2),
            'intra_state'       => $intraState,
        ]];
    }

    private function route(FlightBooking $booking): string
    {
        $code = fn ($point) => is_array($point) ? ($point['code'] ?? null) : $point;
        $from = $code(data_get($booking->itinerary, 'origin'));
        $to = $code(data_get($booking->itinerary, 'destination'));
        $date = data_get($booking->itinerary, 'departure_date') ?: data_get($booking->itinerary, 'departure.date');

        return $from && $to ? ' ' . strtoupper("{$from}–{$to}") . ($date ? " on {$date}" : '') : '';
    }

    // ── output ──────────────────────────────────────────────────────────────

    /** A print-ready A4 invoice page. */
    public function renderHtml(FlightInvoice $invoice): string
    {
        $booking = $invoice->booking;
        $seller = $invoice->seller;
        $t = $invoice->totals;
        $e = fn ($value) => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
        $money = fn ($value) => '₹' . number_format((float) $value, 2);
        $state = fn (?string $code) => $code ? (self::STATES[$code] ?? $code) . " ({$code})" : '—';

        $rows = '';
        foreach ($invoice->lines as $index => $line) {
            $rows .= '<tr><td>' . ($index + 1) . '</td><td>' . $e($line['description']) . '</td><td>' . $e($line['sac'] ?? '—')
                . '</td><td class="r">' . $money($line['amount']) . '</td></tr>';
        }
        $gstRows = $t['intra_state']
            ? '<tr><td colspan="3" class="r">CGST @ ' . ($t['gst_rate'] / 2) . '%</td><td class="r">' . $money($t['cgst']) . '</td></tr>'
              . '<tr><td colspan="3" class="r">SGST @ ' . ($t['gst_rate'] / 2) . '%</td><td class="r">' . $money($t['sgst']) . '</td></tr>'
            : '<tr><td colspan="3" class="r">IGST @ ' . $t['gst_rate'] . '%</td><td class="r">' . $money($t['igst']) . '</td></tr>';

        $buyer = $e($invoice->customer_company ?: $invoice->customer_name ?: 'Customer')
            . ($invoice->customer_gstin ? '<br>GSTIN: ' . $e($invoice->customer_gstin) : '')
            . ($booking?->contact_email ? '<br>' . $e($booking->contact_email) : '')
            . ($booking?->contact_phone ? '<br>' . $e($booking->contact_phone) : '');

        return '<!doctype html><html><head><meta charset="utf-8"><title>Tax invoice ' . $e($invoice->invoice_number) . '</title><style>
            @page { size: A4; margin: 16mm; }
            body { font-family: Arial, Helvetica, sans-serif; color: #111827; font-size: 12px; margin: 0; }
            h1 { font-size: 20px; margin: 0 0 4px; } .muted { color: #6b7280; }
            .head { display: flex; justify-content: space-between; gap: 24px; border-bottom: 2px solid #111827; padding-bottom: 12px; margin-bottom: 16px; }
            .grid { display: flex; gap: 24px; margin-bottom: 16px; } .grid > div { flex: 1; }
            .label { font-size: 10px; text-transform: uppercase; letter-spacing: .05em; color: #6b7280; margin-bottom: 4px; }
            table { width: 100%; border-collapse: collapse; } th, td { border: 1px solid #d1d5db; padding: 6px 8px; text-align: left; vertical-align: top; }
            th { background: #f3f4f6; } .r { text-align: right; } .total td { font-weight: bold; background: #f9fafb; }
            .note { margin-top: 16px; font-size: 11px; color: #4b5563; } .print { margin: 16px 0; } @media print { .print { display: none; } }
        </style></head><body>
        <div class="print"><button onclick="window.print()">Print / Save as PDF</button></div>
        <div class="head"><div><h1>' . $e($seller['legal_name']) . '</h1><div>' . nl2br($e($seller['address'] ?? '')) . '</div>
            <div>GSTIN: <strong>' . $e($seller['gstin']) . '</strong> · State: ' . $e($state($seller['state_code'])) . '</div>
            <div class="muted">' . $e(implode(' · ', array_filter([$seller['email'] ?? null, $seller['phone'] ?? null]))) . '</div></div>
            <div style="text-align:right"><h1>TAX INVOICE</h1><div>Invoice no. <strong>' . $e($invoice->invoice_number) . '</strong></div>
            <div>Date: ' . $e($invoice->issued_at->format('d M Y')) . '</div><div class="muted">Original for recipient</div></div></div>
        <div class="grid"><div><div class="label">Billed to</div>' . $buyer . '</div>
            <div><div class="label">Booking</div>' . $e($booking?->booking_reference) . ($booking?->pnr ? '<br>PNR: ' . $e($booking->pnr) : '')
            . '<br>Place of supply: ' . $e($state($invoice->place_of_supply)) . '</div></div>
        <table><thead><tr><th style="width:32px">#</th><th>Description</th><th style="width:70px">SAC</th><th class="r" style="width:110px">Amount</th></tr></thead>
        <tbody>' . $rows . '
            <tr><td colspan="3" class="r">Taxable value of service</td><td class="r">' . $money($t['taxable_value']) . '</td></tr>' . $gstRows . '
            <tr class="total"><td colspan="3" class="r">Invoice total</td><td class="r">' . $money($t['invoice_total']) . '</td></tr>
        </tbody></table>
        <p class="note">Air fare and airline taxes are collected as a pure agent on behalf of the airline and are not part of our taxable value;
        the airline\'s GST on the fare, where charged, is included in the airline taxes. GST shown is on our booking service fee only.
        This is a computer-generated invoice.</p>
        </body></html>';
    }

    /** The invoice as a PDF, when a headless Chrome/Edge is available; else null (serve the HTML page). */
    public function renderPdf(FlightInvoice $invoice): ?string
    {
        $browser = collect([
            env('FLIGHT_PDF_BROWSER'),
            'C:\\Program Files\\Google\\Chrome\\Application\\chrome.exe',
            'C:\\Program Files (x86)\\Microsoft\\Edge\\Application\\msedge.exe',
            '/usr/bin/google-chrome', '/usr/bin/chromium', '/usr/bin/chromium-browser',
        ])->filter()->first(fn ($path) => is_file((string) $path));
        if (! $browser) {
            return null;
        }

        $html = tempnam(sys_get_temp_dir(), 'finv_h_') . '.html';
        $pdf = tempnam(sys_get_temp_dir(), 'finv_p_') . '.pdf';
        try {
            file_put_contents($html, str_replace('<div class="print"><button onclick="window.print()">Print / Save as PDF</button></div>', '', $this->renderHtml($invoice)));
            exec(sprintf('"%s" --headless=new --disable-gpu --no-pdf-header-footer --print-to-pdf="%s" "%s" 2>&1', $browser, $pdf, $html), $output, $code);

            return $code === 0 && is_file($pdf) && filesize($pdf) > 1000 ? (string) file_get_contents($pdf) : null;
        } catch (\Throwable $error) {
            Log::warning('Flight invoice PDF could not be made', ['invoice' => $invoice->invoice_number, 'error' => $error->getMessage()]);

            return null;
        } finally {
            @unlink($html);
            @unlink($pdf);
        }
    }
}
