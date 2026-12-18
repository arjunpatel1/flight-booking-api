<?php

namespace Modules\Flight\Services\Ticketing;

use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Modules\Flight\Enums\FlightPaymentMethod;
use Modules\Flight\Enums\FlightPaymentStatus;
use Modules\Flight\Models\FlightAgent;
use Modules\Flight\Models\FlightBooking;
use Modules\Flight\Services\Branding\FlightTenantBrand;
use Modules\Saas\Models\Tenant;
use Throwable;

class FlightEticketPdfService
{
    /**
     * Ticket sections a B2B agent can switch off before viewing or downloading.
     * Flight, passenger, PNR and ticket number always print.
     */
    public const HIDEABLE_SECTIONS = ['logo', 'fare', 'payment', 'baggage_meal', 'dangerous_goods', 'travel_notes', 'agency_contact'];

    /**
     * Saved with the switches above but turns something on: the ticket names the
     * B2B agent's own agency (name, phone, email) as the issuer instead of the
     * agency the agent buys from, so the agent can hand it to their customer.
     */
    public const ISSUE_AS_AGENT = 'issue_as_agent';

    private const DEFAULT_TICKET_ADVISORY ="Passengers should arrive at the departure terminal at least 2 hours before domestic flights and 3 hours before international flights.\nCarry valid government-issued photo identification for airport entry and security clearance.\nCheck-in counters close 60 minutes before departure and boarding gates close 20 minutes before departure.\nBaggage allowances, changes, cancellations, and refunds are subject to the selected fare family and the operating carrier's conditions of carriage.";

    /**
     * Generate E-Ticket PDF binary for a confirmed and ticketed booking.
     */
    public function generate(FlightBooking $booking, array $hide = []): string
    {
        $hide = $this->hideableSections($hide);
        $booking->loadMissing(['passengers.ticket', 'tickets', 'ancillaries', 'flightInventory.airline', 'flightInventory.originAirport', 'flightInventory.destinationAirport']);

        $html = $this->renderHtml($booking, $hide);

        // 1. Headless Chrome / Chromium / Edge: the full ticket layout as a PDF.
        $chromePath = $this->pdfBrowserPath();

        if ($chromePath !== null) {
            $workDir = rtrim(sys_get_temp_dir(), '/\\') . DIRECTORY_SEPARATOR . 'etkt_' . bin2hex(random_bytes(8));
            try {
                @mkdir($workDir, 0700, true);
                $tempHtml = $workDir . DIRECTORY_SEPARATOR . 'ticket.html';
                $tempPdf = $workDir . DIRECTORY_SEPARATOR . 'ticket.pdf';
                file_put_contents($tempHtml, $html);

                $args = ['--headless=new', '--disable-gpu', '--no-pdf-header-footer',
                    // Its own profile folder: a server account often has no home folder to write to.
                    '--user-data-dir=' . $workDir . DIRECTORY_SEPARATOR . 'profile'];
                if (DIRECTORY_SEPARATOR === '/') {
                    // Linux servers (and containers) usually can't run Chrome's sandbox.
                    $args[] = '--no-sandbox';
                    $args[] = '--disable-dev-shm-usage';
                }
                $args[] = '--print-to-pdf=' . $tempPdf;
                $cmd = escapeshellarg($chromePath) . ' ' . implode(' ', array_map('escapeshellarg', $args)) . ' ' . escapeshellarg($tempHtml) . ' 2>&1';
                exec($cmd, $output, $returnCode);

                if ($returnCode === 0 && file_exists($tempPdf) && filesize($tempPdf) > 1000) {
                    $pdfContent = file_get_contents($tempPdf);
                    if ($hide === []) {
                        $this->storePdfIfConfigured($booking, $pdfContent);
                    }
                    return $pdfContent;
                }
                Log::warning('Browser PDF generation gave no PDF; using the plain PDF instead.', [
                    'browser' => $chromePath,
                    'exit_code' => $returnCode,
                    'output' => implode("\n", array_slice((array) $output, -5)),
                ]);
            } catch (Throwable $e) {
                Log::warning('Chrome CLI PDF generation failed: ' . $e->getMessage());
            } finally {
                $this->removeDirectory($workDir);
            }
        }

        // Pure PHP PDF-1.4 Standard Generation Fallback (Guaranteed to produce valid PDF bytes)
        $pdfContent = $this->generatePurePdf($booking, $hide);
        // Only the full ticket is archived; a trimmed copy is made for one download.
        if ($hide === []) {
            $this->storePdfIfConfigured($booking, $pdfContent);
        }

        return $pdfContent;
    }

    /**
     * Render authentic, professional 2-page E-Ticket layout.
     */
    public function renderHtml(FlightBooking $booking, array $hide = []): string
    {
        $hide = $this->hideableSections($hide);
        $show = fn (string $section): bool => ! in_array($section, $hide, true);
        $asAgent = in_array(self::ISSUE_AS_AGENT, $hide, true) && $this->bookingAgent($booking) !== null;
        $advisoryLines = $this->ticketAdvisory($booking);
        $advisoryHtml = implode("\n", array_map(
            fn (string $line): string => '<p>' . htmlspecialchars($line, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</p>',
            $advisoryLines
        ));
        // The logo the agency uploaded in System Settings → Logo. Without one, the
        // agency's name is printed as text (set below, once the name is known).
        // Issued as the agent's agency: never the selling agency's logo; the
        // agent's agency name is printed as text instead.
        $brandLogo = $asAgent ? null : app(FlightTenantBrand::class)->logoDataUri($booking->tenant_id ? (int) $booking->tenant_id : null);
        // Escaped: it can be a URL typed in at tenant creation, not only a data URI.
        $brandLogo = $brandLogo ? htmlspecialchars($brandLogo, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') : null;
        $brandLogoPage1 = $brandLogo ? '<img src="' . $brandLogo . '" alt="Logo" style="height:56px;width:56px;object-fit:contain;border-radius:50%;">' : null;
        $brandLogoPage2 = $brandLogo ? '<img src="' . $brandLogo . '" alt="Logo" style="height:44px;width:44px;object-fit:contain;border-radius:50%;">' : null;
        // Every value on the ticket comes from the booking itself (ticketData).
        // Nothing is invented: a missing value shows as "Not assigned",
        // "Not yet issued" or similar instead of a made-up seat, time or price.
        $t = array_map(
            fn ($value) => is_string($value)
                ? htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')
                : (is_array($value) ? array_map(fn ($row) => array_map(fn ($cell) => htmlspecialchars((string) $cell, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'), (array) $row), $value) : $value),
            $this->ticketData($booking, $asAgent)
        );

        $pnr = $t['pnr'];
        $bookingRef = $t['booking_reference'];
        $originCode = $t['origin_code'];
        $originCity = $t['origin_city'];
        $originName = $t['origin_name'];
        $destCode = $t['dest_code'];
        $destCity = $t['dest_city'];
        $destName = $t['dest_name'];
        $destTerminalHtml = $t['dest_terminal'] !== '' ? '<div class="airport-title">Terminal: ' . $t['dest_terminal'] . '</div>' : '';
        $originTerminalHtml = $t['origin_terminal'] !== '' ? '<div class="airport-title">Terminal: ' . $t['origin_terminal'] . '</div>' : '';
        $flightNumber = $t['flight_number'];
        $airlineName = $t['airline_name'];
        $cabin = $t['cabin'];
        $currency = $t['currency'];
        $totalAmount = $t['total_amount'];
        $baseFare = $t['base_fare'];
        $taxes = $t['taxes'];
        $issueDate = $t['issue_date'];
        $depTime = $t['dep_time'];
        $arrTime = $t['arr_time'];
        $depDate = $t['dep_date'];
        $arrDate = $t['arr_date'];
        $flightDurationHtml = $t['duration'] !== '—' ? '<div><span class="sub-lbl">Flight duration:</span> ' . $t['duration'] . '</div>' : '';
        $paxFullName = $t['passenger_name'];
        $paxType = $t['passenger_type'];
        $ticketNumber = $t['ticket_number'];
        $seatNum = $t['seat'];
        $mealPref = $t['meal'];
        $baggageText = $t['baggage'];
        $fareBasisHtml = $t['fare_basis'] !== '—' ? '<div><span class="sub-lbl">Fare:</span> ' . $t['fare_basis'] . '</div>' : '';
        $bookingStatus = $t['booking_status'];
        $paymentMode = $t['payment_mode'];
        $agencyName = $t['agency_name'];
        $agencyNameUpper = mb_strtoupper($t['agency_name']);
        $agencyContactHtml = implode('', array_filter([
            $t['agency_phone'] !== '' ? '<div>Phone: ' . $t['agency_phone'] . '</div>' : '',
            $t['agency_email'] !== '' ? '<div>Email: ' . $t['agency_email'] . '</div>' : '',
        ]));
        $brandLogoPage1 ??= '<div style="font-family:Segoe UI,Arial,sans-serif;font-size:20px;font-weight:900;color:#0369a1;">' . $agencyName . '</div>';
        $brandLogoPage2 ??= '<div style="font-family:Segoe UI,Arial,sans-serif;font-size:17px;font-weight:900;color:#0369a1;">' . $agencyName . '</div>';
        // "Agency details" off removes the agency entirely: issuing office, "Issued
        // by", the My Bookings link, the closing banner and its phone/email, and the
        // agency name standing in for a missing logo.
        $agencyShown = $show('agency_contact');
        if (! $show('logo') || (! $agencyShown && $brandLogo === null)) {
            $brandLogoPage1 = $brandLogoPage2 = '';
        }
        $wishText = $agencyShown
            ? "Thank you for choosing {$agencyName}. We wish you a safe and pleasant flight!"
            : 'We wish you a safe and pleasant flight!';
        $baggageLineHtml = $show('baggage_meal') ? '<div><span class="sub-lbl">Baggage:</span> ' . $baggageText . '</div>' : '';
        $mealLineHtml = $show('baggage_meal')
            ? '<div class="ssr-line"><span class="sub-lbl">Meal request:</span> ' . $mealPref . '</div>'
            : '';

        // More than one traveller: each gets a row with their own ticket number,
        // seat and meal, and the header names the party instead of one person.
        $travellers = (array) ($t['travellers'] ?? []);
        $travellersHtml = '';
        $paxHeaderHtml = '<div><span>PASSENGER:</span> <span class="bold">' . $paxFullName . ' (' . $paxType . ')</span></div>';
        $ticketHeaderHtml = '<div><span>TICKET NUMBER:</span> <span class="bold">' . $ticketNumber . '</span></div>';
        if (count($travellers) > 1) {
            $mealColumn = $show('baggage_meal');
            $rows = '';
            foreach (array_values($travellers) as $i => $row) {
                $rows .= '<tr><td>' . ($i + 1) . '</td><td class="bold">' . $row['name'] . '</td><td>' . $row['type'] . '</td><td class="bold">'
                    . $row['ticket_number'] . '</td><td>' . $row['seat'] . '</td>' . ($mealColumn ? '<td>' . $row['meal'] . '</td>' : '') . '</tr>';
            }
            $travellersHtml = '<table class="pax-table"><thead><tr><th style="width:5%;">#</th><th>Passenger</th><th>Type</th><th>Ticket number</th><th>Seat</th>'
                . ($mealColumn ? '<th>Meal</th>' : '') . '</tr></thead><tbody>' . $rows . '</tbody></table>';
            $paxHeaderHtml = '<div><span>PASSENGERS:</span> <span class="bold">' . count($travellers) . ' travellers (listed below)</span></div>';
            $ticketHeaderHtml = '';
            $seatNum = 'See travellers below';
            $mealLineHtml = '';
        }
        // A switched-off section sits inside <template>, which browsers never render or print.
        $off = [];
        foreach (['payment', 'fare', 'dangerous_goods', 'travel_notes'] as $section) {
            $off[$section] = $show($section) ? ['', ''] : ['<template>', '</template>'];
        }
        $off['agency'] = $agencyShown ? ['', ''] : ['<template>', '</template>'];
        $off['finance'] = ($show('payment') || $show('fare')) ? ['', ''] : ['<template>', '</template>'];
        $manageBookingHtml = $agencyShown && $t['manage_url'] !== ''
            ? '<p>View or download this ticket any time under My Bookings at <a href="' . $t['manage_url'] . '" target="_blank">' . $t['manage_label'] . '</a>.</p>'
            : '';

        return <<<HTML
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <title>ELECTRONIC TICKET ITINERARY / RECEIPT - {$pnr}</title>
    <style>
        /* The sheet margin applies on every printed page, so content that runs
           onto a new page starts below the edge like the first one. */
        @page {
            size: A4;
            margin: 12mm 0;
        }
        * {
            box-sizing: border-box;
            -webkit-print-color-adjust: exact !important;
            print-color-adjust: exact !important;
        }
        body {
            font-family: Arial, Helvetica, sans-serif;
            color: #111827;
            margin: 0;
            padding: 0;
            background: #ffffff;
            font-size: 11px;
            line-height: 1.4;
        }
        /* Fits the A4 sheet in the PDF and shrinks to a narrower preview
           window instead of running off its right edge. The two parts flow:
           the travel notes follow straight on when they fit on the first page
           and move to a new page only when they don't, so switching sections
           off or on never leaves a half-empty page. */
        .page {
            width: 100%;
            max-width: 210mm;
            padding: 0 16mm;
            overflow-wrap: break-word;
            margin: 0 auto;
            background: #ffffff;
            position: relative;
        }
        .page-2 {
            margin-top: 8mm;
            break-inside: avoid;
            page-break-inside: avoid;
        }
        @media screen {
            .page:first-child {
                padding-top: 14mm;
            }
            .page:last-of-type {
                padding-bottom: 14mm;
            }
        }
        .header-top {
            display: flex;
            justify-content: space-between;
            align-items: center;
            margin-bottom: 12px;
            border-bottom: 2px solid #0284c7;
            padding-bottom: 10px;
        }
        .crt-logo-wrap {
            display: flex;
            align-items: center;
        }
        .alliance-header {
            text-align: right;
        }
        .alliance-title {
            font-size: 11.5px;
            font-weight: bold;
            color: #0369a1;
            letter-spacing: 0.5px;
        }
        .alliance-sub {
            font-size: 10px;
            color: #475569;
            font-weight: 600;
            margin-top: 2px;
        }
        .meta-grid {
            display: flex;
            justify-content: space-between;
            font-size: 10.5px;
            line-height: 1.5;
            margin-bottom: 8px;
            color: #1f2937;
        }
        .meta-col {
            display: flex;
            flex-direction: column;
        }
        .meta-col.right {
            text-align: right;
        }
        .bold {
            font-weight: bold;
            color: #0f172a;
        }
        .grey-banner {
            background-color: #e2e8f0 !important;
            color: #0f172a;
            font-weight: bold;
            font-size: 12.5px;
            padding: 6px 10px;
            margin: 8px 0 10px;
            letter-spacing: 0.5px;
            border-top: 1px solid #cbd5e1;
            border-bottom: 1px solid #cbd5e1;
            text-align: center;
        }
        .advisory {
            font-size: 9.5px;
            color: #475569;
            margin-bottom: 10px;
            line-height: 1.4;
        }
        .advisory p {
            margin: 2px 0;
        }
        .advisory a, .notes-body a {
            color: #0284c7;
            text-decoration: underline;
        }
        .flight-table {
            width: 100%;
            border-collapse: collapse;
            margin-bottom: 4px;
            border: 1px solid #cbd5e1;
        }
        .flight-table th {
            background-color: #f1f5f9 !important;
            text-align: left;
            padding: 7px 10px;
            font-size: 11px;
            font-weight: bold;
            color: #1e293b;
            border-bottom: 1px solid #cbd5e1;
        }
        .flight-row td {
            padding: 8px 10px 4px;
            vertical-align: top;
            background: #ffffff;
        }
        .city-title {
            font-weight: bold;
            font-size: 11.5px;
            color: #0f172a;
        }
        .airport-title {
            font-size: 10px;
            color: #334155;
        }
        .flight-code {
            font-weight: bold;
            font-size: 12px;
            color: #0284c7;
        }
        .time-bold {
            font-weight: bold;
            font-size: 11.5px;
            color: #0f172a;
        }
        .date-sub {
            font-size: 9.5px;
            color: #475569;
        }
        .sub-details-cell {
            padding: 6px 10px 10px;
            border-bottom: 1px dashed #cbd5e1;
            background: #fafafa;
        }
        .sub-grid {
            display: grid;
            grid-template-columns: 1.2fr 1fr 1fr;
            font-size: 10px;
            line-height: 1.55;
            color: #1e293b;
        }
        .sub-lbl {
            color: #475569;
            font-weight: 600;
        }
        .ssr-line {
            margin-top: 6px;
            padding-top: 6px;
            border-top: 1px dotted #cbd5e1;
            font-size: 10px;
            color: #0f172a;
            font-weight: 500;
        }
        .table-footnotes {
            font-size: 8.5px;
            color: #64748b;
            margin: 4px 0 12px;
        }
        .pax-table {
            width: 100%;
            border-collapse: collapse;
            border: 1px solid #cbd5e1;
            margin-bottom: 12px;
            break-inside: avoid;
        }
        .pax-table th {
            background-color: #f1f5f9 !important;
            text-align: left;
            padding: 6px 10px;
            font-size: 10.5px;
            border-bottom: 1px solid #cbd5e1;
        }
        .pax-table td {
            padding: 5px 10px;
            font-size: 10.5px;
            border-bottom: 1px solid #e2e8f0;
        }
        .finance-grid {
            display: grid;
            grid-template-columns: 1.1fr 1fr;
            gap: 20px;
            margin-bottom: 12px;
            border-top: 1px solid #e2e8f0;
            padding-top: 8px;
        }
        .finance-h4 {
            font-weight: bold;
            font-size: 11px;
            color: #0f172a;
            margin: 0 0 6px;
            letter-spacing: 0.4px;
        }
        .finance-row {
            display: flex;
            justify-content: space-between;
            font-size: 10px;
            line-height: 1.5;
            color: #334155;
        }
        .total-row {
            border-top: 1.5px solid #0f172a;
            margin-top: 6px;
            padding-top: 4px;
            font-size: 12px;
            font-weight: bold;
            color: #0f172a;
        }
        .hazard-box {
            border: 1px solid #cbd5e1;
            padding: 8px 10px;
            margin-top: 8px;
            background-color: #ffffff;
            border-radius: 4px;
        }
        .hazard-p {
            font-size: 9px;
            margin: 0 0 6px;
            line-height: 1.35;
            color: #334155;
        }
        .hazard-icons {
            display: flex;
            flex-wrap: wrap;
            justify-content: space-between;
            gap: 4px;
            margin-top: 4px;
        }
        .icon-item {
            display: flex;
            flex-direction: column;
            align-items: center;
            text-align: center;
            width: 48px;
        }
        .icon-circle {
            width: 26px;
            height: 26px;
            border-radius: 50%;
            border: 1.5px solid #dc2626;
            display: flex;
            align-items: center;
            justify-content: center;
            margin-bottom: 2px;
            position: relative;
        }
        .icon-circle::after {
            content: '';
            position: absolute;
            width: 100%;
            height: 1.5px;
            background: #dc2626;
            transform: rotate(-45deg);
        }
        .icon-circle svg {
            width: 14px;
            height: 14px;
        }
        .icon-label {
            font-size: 7.5px;
            line-height: 1.1;
            color: #475569;
        }
        /* PAGE 2 */
        .notes-body {
            font-size: 9.5px;
            line-height: 1.45;
            color: #1e293b;
        }
        .configured-advisory p {
            margin: 0 0 8px;
            white-space: pre-wrap;
        }
        .notes-h4 {
            font-weight: bold;
            font-size: 11px;
            margin: 8px 0 4px;
            color: #0f172a;
        }
        .notes-ul {
            padding-left: 16px;
            margin: 4px 0;
        }
        .notes-ul li {
            margin-bottom: 4px;
        }
        .closing-box {
            border: 1px solid #0284c7;
            background: #f0f9ff;
            padding: 8px 12px;
            margin: 10px 0;
            max-width: 480px;
            font-size: 10px;
            border-radius: 4px;
        }
        .closing-row {
            display: flex;
            justify-content: space-between;
            line-height: 1.5;
        }
        .closure-bold {
            border-top: 1px dashed #0284c7;
            margin-top: 4px;
            padding-top: 3px;
            font-weight: bold;
            color: #0369a1;
        }
        .wish-text {
            margin: 12px 0 6px;
            font-weight: bold;
            font-size: 10.5px;
            color: #0369a1;
        }
        .sys-disclaimer {
            font-size: 8.5px;
            font-weight: bold;
            color: #64748b;
            margin-bottom: 14px;
        }
        .alliance-bottom-banner {
            border: 1px solid #cbd5e1;
            display: flex;
            justify-content: space-between;
            align-items: center;
            padding: 10px 16px;
            background: #f8fafc !important;
            margin-top: 14px;
            border-radius: 4px;
        }
        .banner-slogan {
            font-size: 12px;
            font-weight: 700;
            line-height: 1.25;
        }
        .banner-credits {
            text-align: right;
            font-size: 9px;
            color: #64748b;
        }
    </style>
</head>
<body>
    <!-- ================= PAGE 1 ================= -->
    <div class="page">
        <!-- Top Branding Header -->
        <div class="header-top">
            <div class="crt-logo-wrap">
                {$brandLogoPage1}
            </div>
            <div class="alliance-header">
                <div class="alliance-title">ELECTRONIC TICKET RECEIPT</div>
                <div class="alliance-sub">OPERATED BY: {$airlineName}</div>
            </div>
        </div>

        <!-- Passenger & Meta Info -->
        <div class="meta-grid">
            <div class="meta-col">
                {$paxHeaderHtml}
                <div><span>PNR / AIRLINE REF:</span> <span class="bold">{$pnr}</span></div>
                {$ticketHeaderHtml}
            </div>
            <div class="meta-col right">
                {$off['agency'][0]}
                <div><span>Issuing office:</span></div>
                <div><span class="bold">{$agencyNameUpper}</span></div>
                {$off['agency'][1]}
                <div style="margin-top: 3px;"><span>Date of issue:</span> <span class="bold">{$issueDate}</span></div>
            </div>
        </div>

        <!-- Title Banner -->
        <div class="grey-banner">
            ELECTRONIC TICKET ITINERARY / RECEIPT
        </div>

        <!-- Advisory -->
        <div class="advisory">
            <p>You must present this receipt along with a valid government photo identification (Passport / Aadhaar / National ID) to enter the airport.</p>
            {$manageBookingHtml}
        </div>

        <!-- Flight Itinerary Table -->
        <table class="flight-table">
            <thead>
                <tr>
                    <th style="width: 28%;">From</th>
                    <th style="width: 32%;">To</th>
                    <th style="width: 14%;">Flight</th>
                    <th style="width: 13%;">Departure</th>
                    <th style="width: 13%;">Arrival</th>
                </tr>
            </thead>
            <tbody>
                <tr class="flight-row">
                    <td>
                        <div class="city-title">{$originCity}</div>
                        <div class="airport-title">{$originName} ({$originCode})</div>
                        {$originTerminalHtml}
                    </td>
                    <td>
                        <div class="city-title">{$destCity}</div>
                        <div class="airport-title">{$destName} ({$destCode})</div>
                        {$destTerminalHtml}
                    </td>
                    <td>
                        <div class="flight-code">{$flightNumber}</div>
                        <div class="airport-title">{$airlineName}</div>
                    </td>
                    <td>
                        <div class="time-bold">{$depTime}</div>
                        <div class="date-sub">{$depDate}</div>
                    </td>
                    <td>
                        <div class="time-bold">{$arrTime}</div>
                        <div class="date-sub">{$arrDate}</div>
                    </td>
                </tr>
                <tr>
                    <td colspan="5" class="sub-details-cell">
                        <div class="sub-grid">
                            <div>
                                <div><span class="sub-lbl">Class:</span> {$cabin}</div>
                                {$baggageLineHtml}
                                {$fareBasisHtml}
                            </div>
                            <div>
                                <div><span class="sub-lbl">Operated by:</span> {$airlineName}</div>
                                {$off['agency'][0]}<div><span class="sub-lbl">Issued by:</span> {$agencyNameUpper}</div>{$off['agency'][1]}
                            </div>
                            <div>
                                <div><span class="sub-lbl">Booking status:</span> {$bookingStatus}</div>
                                <div><span class="sub-lbl">Seat:</span> {$seatNum}</div>
                                {$flightDurationHtml}
                            </div>
                        </div>
                        {$mealLineHtml}
                    </td>
                </tr>
            </tbody>
        </table>
        <div class="table-footnotes">
            Seats are allocated at check-in unless a seat number is shown above. Baggage allowance is as per the fare rules of this booking.
        </div>
        {$travellersHtml}

        <!-- Payment & Fare Breakdown -->
        {$off['finance'][0]}
        <div class="finance-grid">
            {$off['payment'][0]}
            <div>
                <div class="finance-h4">PAYMENT DETAILS</div>
                <div class="finance-row">
                    <span>Payment Mode:</span>
                    <span>{$paymentMode}</span>
                </div>
                <div class="finance-row">
                    <span>Booking reference:</span>
                    <span>{$bookingRef}</span>
                </div>
            </div>
            {$off['payment'][1]}
            {$off['fare'][0]}
            <div>
                <div class="finance-h4">FARE DETAILS</div>
                <div class="finance-row">
                    <span>Base Fare:</span>
                    <span>{$currency} {$baseFare}</span>
                </div>
                <div class="finance-row">
                    <span>Taxes & Airport Surcharges:</span>
                    <span>{$currency} {$taxes}</span>
                </div>
                <div class="finance-row total-row">
                    <span>Total Amount:</span>
                    <span>{$currency} {$totalAmount}</span>
                </div>
            </div>
            {$off['fare'][1]}
        </div>
        {$off['finance'][1]}

        <!-- Dangerous Goods Advisory -->
        {$off['dangerous_goods'][0]}
        <div class="hazard-box">
            <div class="hazard-p">
                <strong>DANGEROUS GOODS PROHIBITION:</strong> The carriage of certain hazardous materials, such as aerosols, fireworks, flammable liquids, and toxic items aboard the aircraft is forbidden by international civil aviation regulations.
            </div>
            <div class="hazard-icons">
                <div class="icon-item">
                    <div class="icon-circle">
                        <svg viewBox="0 0 24 24" fill="none" stroke="#dc2626" stroke-width="2"><path d="M12 2L2 22h20L12 2z"/></svg>
                    </div>
                    <span class="icon-label">Explosives</span>
                </div>
                <div class="icon-item">
                    <div class="icon-circle">
                        <svg viewBox="0 0 24 24" fill="none" stroke="#dc2626" stroke-width="2"><path d="M12 3v18M3 12h18"/></svg>
                    </div>
                    <span class="icon-label">Gases</span>
                </div>
                <div class="icon-item">
                    <div class="icon-circle">
                        <svg viewBox="0 0 24 24" fill="none" stroke="#dc2626" stroke-width="2"><path d="M8.5 14.5A2.5 2.5 0 0 0 11 12c0-1.38-.5-2-1-3-1.072-2.143-.224-4.054 2-6 .5 2.5 2 4.9 4 6.5 2 1.6 3 3.5 3 5.5a7 7 0 1 1-14 0c0-1.153.433-2.294 1-3a2.5 2.5 0 0 0 2.5 2.5z"/></svg>
                    </div>
                    <span class="icon-label">Flammable</span>
                </div>
                <div class="icon-item">
                    <div class="icon-circle">
                        <svg viewBox="0 0 24 24" fill="none" stroke="#dc2626" stroke-width="2"><circle cx="12" cy="12" r="9"/></svg>
                    </div>
                    <span class="icon-label">Oxidizers</span>
                </div>
                <div class="icon-item">
                    <div class="icon-circle">
                        <svg viewBox="0 0 24 24" fill="none" stroke="#dc2626" stroke-width="2"><path d="M9 12l2 2 4-4"/></svg>
                    </div>
                    <span class="icon-label">Toxic</span>
                </div>
                <div class="icon-item">
                    <div class="icon-circle">
                        <svg viewBox="0 0 24 24" fill="none" stroke="#dc2626" stroke-width="2"><path d="M12 2v20"/></svg>
                    </div>
                    <span class="icon-label">Radioactive</span>
                </div>
                <div class="icon-item">
                    <div class="icon-circle">
                        <svg viewBox="0 0 24 24" fill="none" stroke="#dc2626" stroke-width="2"><path d="M3 12h18"/></svg>
                    </div>
                    <span class="icon-label">Corrosive</span>
                </div>
                <div class="icon-item">
                    <div class="icon-circle">
                        <svg viewBox="0 0 24 24" fill="none" stroke="#dc2626" stroke-width="2"><rect x="4" y="6" width="16" height="12" rx="2"/></svg>
                    </div>
                    <span class="icon-label">Lithium Batt</span>
                </div>
            </div>
        </div>
        {$off['dangerous_goods'][1]}
    </div>

    <!-- ================= PAGE 2 ================= -->
    {$off['travel_notes'][0]}
    <div class="page page-2">
        <!-- Top Page 2 Header -->
        <div class="header-top">
            <div class="crt-logo-wrap">
                {$brandLogoPage2}
            </div>
            <div class="alliance-header">
                <div class="alliance-title">TRAVEL REGULATIONS & NOTES</div>
                <div class="alliance-sub">PNR: {$pnr}</div>
            </div>
        </div>

        <div class="grey-banner">
            IMPORTANT TRAVEL ADVISORY & CARRIER CONDITIONS
        </div>

        <div class="notes-body">
            <div class="configured-advisory">{$advisoryHtml}</div>

            <div class="wish-text">
                {$wishText}
            </div>

            <div class="sys-disclaimer">
                THIS IS A COMPUTER-GENERATED ELECTRONIC TICKET RECEIPT. NO PHYSICAL SIGNATURE IS REQUIRED.
            </div>

            {$off['agency'][0]}
            <div class="alliance-bottom-banner">
                <div class="banner-slogan" style="color: #0369a1;">
                    {$agencyNameUpper}<br><span style="font-size: 10px; color: #64748b; font-weight: normal;">Issued by {$agencyName}</span>
                </div>
                <div class="banner-credits">
                    {$agencyContactHtml}
                </div>
            </div>
            {$off['agency'][1]}
        </div>
    </div>
    {$off['travel_notes'][1]}
</body>
</html>
HTML;
    }

    /**
     * Everything printed on the e-ticket, read from the booking, its fare,
     * inventory, passengers and tickets, plus the agency's name and onboarding
     * contact. Values are raw (not HTML-escaped). When something is genuinely
     * unknown it is labelled as such ("Not assigned", "Not yet issued", "—")
     * instead of being filled with a sample value.
     *
     * Every value is a string except 'travellers': one row per passenger
     * (name, type, ticket_number, seat, meal).
     *
     * @return array<string, mixed>
     */
    public function ticketData(FlightBooking $booking, bool $asAgent = false): array
    {
        $booking->loadMissing(['passengers.ticket', 'tickets', 'flightFare.fareFamily', 'flightInventory.airline', 'flightInventory.originAirport', 'flightInventory.destinationAirport']);

        $itinerary = $booking->itinerary ?? [];
        if (is_string($itinerary)) {
            $itinerary = json_decode($itinerary, true) ?? [];
        }
        $fareSnapshot = $booking->fare_snapshot ?? [];
        if (is_string($fareSnapshot)) {
            $fareSnapshot = json_decode($fareSnapshot, true) ?? [];
        }
        $pricing = $booking->pricing_breakdown ?? [];
        if (is_string($pricing)) {
            $pricing = json_decode($pricing, true) ?? [];
        }
        $inventory = $booking->flightInventory;
        $dash = '—';

        $upper = fn ($value): string => mb_strtoupper(trim((string) $value));
        $first = function (...$values): string {
            foreach ($values as $value) {
                if (is_scalar($value) && trim((string) $value) !== '') {
                    return trim((string) $value);
                }
            }

            return '';
        };

        // Route
        // Itineraries store the route either as origin/destination objects or as
        // flat departure_airport / arrival_airport codes.
        $place = function (string $key, string $flatKey, $airport) use ($itinerary, $first, $upper): array {
            $node = $itinerary[$key] ?? ($itinerary[$flatKey] ?? null);
            if (is_string($node)) {
                $node = ['code' => $node];
            }
            $node = is_array($node) ? $node : [];

            return [
                'code' => $upper($first($node['code'] ?? null, $node['iata_code'] ?? null, $airport?->iata_code)),
                'city' => $upper($first($node['city'] ?? null, $airport?->city)),
                'name' => $upper($first($node['name'] ?? null, $airport?->name)),
                'terminal' => $first($node['terminal'] ?? null),
            ];
        };
        $origin = $place('origin', 'departure_airport', $inventory?->originAirport);
        $dest = $place('destination', 'arrival_airport', $inventory?->destinationAirport);

        $airline = $itinerary['airline'] ?? null;
        $airlineName = $upper($first(is_array($airline) ? ($airline['name'] ?? null) : $airline, $itinerary['airline_name'] ?? null, $inventory?->airline?->name));
        $flightNumber = $first($itinerary['flight_number'] ?? null, $inventory?->flight_number);

        // Dates and times (H:i), with the arrival date rolled to the next day for
        // overnight flights when no arrival date is stored.
        $clock = function ($value): string {
            $value = trim((string) $value);
            if ($value === '') {
                return '';
            }
            if (preg_match('/(\d{1,2}):(\d{2})/', $value, $m)) {
                return sprintf('%02d:%s', (int) $m[1], $m[2]);
            }

            return '';
        };
        $depTime = $clock($first($itinerary['departure_time'] ?? null, $itinerary['departure']['time'] ?? null, $inventory?->departure_time));
        $arrTime = $clock($first($itinerary['arrival_time'] ?? null, $itinerary['arrival']['time'] ?? null, $inventory?->arrival_time));
        $depDateRaw = $first($itinerary['departure_date'] ?? null, $itinerary['departure']['date'] ?? null, data_get($booking->meta, 'departure_date'), data_get($booking->hold?->meta, 'departure_date'));
        $arrDateRaw = $first($itinerary['arrival_date'] ?? null, $itinerary['arrival']['date'] ?? null);
        $depTs = $depDateRaw !== '' ? strtotime(substr($depDateRaw, 0, 10)) : false;
        $arrTs = $arrDateRaw !== '' ? strtotime(substr($arrDateRaw, 0, 10)) : false;
        if (! $arrTs && $depTs) {
            $arrTs = ($depTime !== '' && $arrTime !== '' && $arrTime < $depTime) ? strtotime('+1 day', $depTs) : $depTs;
        }
        $fmtDate = fn ($ts): string => $ts ? date('d M Y', $ts) : '';

        // Only a stored duration: departure and arrival are local times in
        // different time zones, so subtracting them would give a wrong figure.
        $duration = $first($itinerary['duration'] ?? null);

        $issuedAt = $booking->ticketed_at ?: $booking->confirmed_at ?: $booking->created_at;

        // Passenger and ticket
        $pax = $booking->passengers->first();
        $paxType = $pax?->passenger_type;
        $paxType = $upper(is_object($paxType) && property_exists($paxType, 'value') ? $paxType->value : $paxType);
        $ticketNumber = $first($pax?->ticket?->ticket_number, $booking->tickets->first()?->ticket_number);
        $seat = $first($pax?->ticket?->seat_number, $pax?->seat_preference);
        $meal = $first($pax?->meal_preference);

        // Every traveller on the booking, each with their own ticket number,
        // seat and meal (one ticket covers the whole party).
        $travellers = $booking->passengers->values()->map(function ($passenger, int $index) use ($booking, $first, $upper) {
            $type = $passenger->passenger_type;
            $type = $upper(is_object($type) && property_exists($type, 'value') ? $type->value : $type);
            $number = $first($passenger->ticket?->ticket_number, $booking->tickets->get($index)?->ticket_number);
            $seat = $first($passenger->ticket?->seat_number, $passenger->seat_preference);
            $meal = $first($passenger->meal_preference);

            return [
                'name' => $upper($first($passenger->full_name, trim(($passenger->first_name ?? '') . ' ' . ($passenger->last_name ?? '')))) ?: '—',
                'type' => $type ?: 'ADULT',
                'ticket_number' => $number !== '' ? str_replace('-', ' ', $number) : 'Pending',
                'seat' => $seat !== '' ? $upper($seat) : 'At check-in',
                'meal' => $meal !== '' ? $upper($meal) : 'None requested',
            ];
        })->all();

        // Baggage: the booked fare family's allowance, then the fare, then the snapshot.
        $familyBaggage = (array) ($booking->flightFare?->fareFamily?->baggage_allowance ?? []);
        $fareBaggage = (array) ($booking->flightFare?->baggage ?? []);
        $rules = (array) ($fareSnapshot['rules'] ?? []);
        $inventoryBaggage = (array) ($inventory?->baggage_policy ?? []);
        $kgOrNull = function (...$values): ?float {
            foreach ($values as $value) {
                if ($value !== null && $value !== '' && is_numeric($value)) {
                    return (float) $value;
                }
            }

            return null;
        };
        $checkinKg = $kgOrNull($familyBaggage['checkin_kg'] ?? null, $fareBaggage['checkin_kg'] ?? null, $rules['checkin_kg'] ?? null, $rules['baggage_kg'] ?? null, $inventoryBaggage['checkin_kg'] ?? null);
        $cabinKg = $kgOrNull($familyBaggage['cabin_kg'] ?? null, $fareBaggage['cabin_kg'] ?? null, $rules['cabin_kg'] ?? null, $inventoryBaggage['cabin_kg'] ?? null);
        $kgText = fn (?float $kg): string => $kg === null ? '' : ($kg <= 0 ? 'None' : rtrim(rtrim(number_format($kg, 1, '.', ''), '0'), '.') . ' kg');
        $baggageParts = array_filter([
            $checkinKg !== null ? 'Check-in: ' . $kgText($checkinKg) : '',
            $cabinKg !== null ? 'Cabin: ' . $kgText($cabinKg) : '',
        ]);

        $fareFamilyName = $first($booking->flightFare?->fareFamily?->name, $fareSnapshot['fare_family']['name'] ?? null);
        $fareBasis = $first($fareSnapshot['fare_code'] ?? null, $booking->flightFare?->fare_basis_code, $fareFamilyName);

        // Prices: only what the booking recorded; no invented base/tax split.
        $currency = $first($booking->currency, 'INR');
        $money = fn ($amount): string => number_format((float) $amount, 0, '.', ',');
        $total = (float) ($booking->total_amount ?? 0);
        $baseFare = $pricing['base_fare'] ?? null;
        $taxAmount = isset($pricing['total_taxes'])
            ? (float) $pricing['total_taxes']
            : (isset($pricing['taxes']) || isset($pricing['gst']) ? (float) ($pricing['taxes'] ?? 0) + (float) ($pricing['gst'] ?? 0) : null);

        // Statuses as recorded
        $statusValue = fn ($status): string => is_object($status) && property_exists($status, 'value') ? (string) $status->value : (string) $status;
        $bookingStatus = str_replace('_', ' ', $upper($statusValue($booking->booking_status)));
        // Same wording as the bookings list: a paid booking whose ticket is issued is "Ticketed".
        if (in_array($bookingStatus, ['BOOKED', 'CONFIRMED', 'COMPLETED'], true) && $upper($statusValue($booking->ticket_status)) === 'ISSUED') {
            $bookingStatus = 'TICKETED';
        }
        $paymentStatus = $upper($statusValue($booking->payment_status));

        $agency = $this->agencyDetails($booking, $asAgent);

        return [
            'pnr' => $first($booking->pnr, $booking->supplier_pnr, $itinerary['pnr'] ?? null, $itinerary['pnr_number'] ?? null) ?: 'Pending',
            'booking_reference' => $first($booking->booking_reference) ?: $dash,
            'origin_code' => $origin['code'] ?: $dash,
            'origin_city' => $origin['city'] ?: ($origin['code'] ?: $dash),
            'origin_name' => $origin['name'] ?: ($origin['code'] ?: $dash),
            'origin_terminal' => $origin['terminal'],
            'dest_code' => $dest['code'] ?: $dash,
            'dest_city' => $dest['city'] ?: ($dest['code'] ?: $dash),
            'dest_name' => $dest['name'] ?: ($dest['code'] ?: $dash),
            'dest_terminal' => $dest['terminal'],
            'flight_number' => $flightNumber ?: $dash,
            'airline_name' => $airlineName ?: $dash,
            'cabin' => $upper($first($itinerary['cabin_class'] ?? null, $rules['cabin_class'] ?? null, $inventory?->cabin_class)) ?: $dash,
            'currency' => $currency,
            'total_amount' => $money($total),
            'base_fare' => $baseFare !== null ? $money($baseFare) : $dash,
            'taxes' => $taxAmount !== null ? $money($taxAmount) : $dash,
            'issue_date' => $issuedAt ? date('d M Y', strtotime((string) $issuedAt)) : $dash,
            'dep_time' => $depTime ?: $dash,
            'arr_time' => $arrTime ?: $dash,
            'dep_date' => $fmtDate($depTs),
            'arr_date' => $fmtDate($arrTs),
            'duration' => $duration ?: $dash,
            'travellers' => $travellers,
            'passenger_name' => $upper($first($pax?->full_name, $booking->contact_name)) ?: $dash,
            'passenger_type' => $paxType ?: 'ADULT',
            'ticket_number' => $ticketNumber !== '' ? str_replace('-', ' ', $ticketNumber) : 'Pending',
            'seat' => $seat !== '' ? $upper($seat) : 'Not assigned (at check-in)',
            'meal' => $meal !== '' ? $upper($meal) : 'None requested',
            'baggage' => $baggageParts ? implode(' / ', $baggageParts) : 'As per fare rules',
            'fare_basis' => $fareBasis !== '' ? $upper($fareBasis) : $dash,
            'booking_status' => $bookingStatus ?: $dash,
            'payment_mode' => $paymentStatus === 'PAID'
                ? $this->paidVia($booking)
                : ($paymentStatus !== '' ? ucfirst(strtolower($paymentStatus)) : $dash),
            'agency_name' => $agency['name'],
            'agency_email' => $agency['email'],
            'agency_phone' => $agency['phone'],
            'manage_url' => $agency['manage_url'],
            'manage_label' => $agency['manage_label'],
        ];
    }

    /**
     * How a paid booking was paid, from its latest completed payment, e.g. a
     * B2B agent's wallet is "B2B wallet", not "Paid online".
     */
    private function paidVia(FlightBooking $booking): string
    {
        try {
            $payment = $booking->payments()
                ->where('status', FlightPaymentStatus::COMPLETED->value)
                ->latest('id')
                ->first();
        } catch (Throwable) {
            $payment = null;
        }

        $method = strtoupper((string) ($payment?->payment_method ?? ''));
        $gateway = strtolower((string) ($payment?->gateway ?? ''));

        return match (true) {
            $method === FlightPaymentMethod::WALLET->value || $gateway === 'wallet' => 'B2B wallet',
            $method === FlightPaymentMethod::UPI->value || $gateway === 'direct_upi' => 'UPI',
            $method === FlightPaymentMethod::CARD->value => 'Card',
            $gateway === 'razorpay' => 'Online (Razorpay)',
            default => 'Paid online',
        };
    }

    /**
     * The issuing agency: its App Name setting (falls back to the onboarding
     * name), onboarding contact email/phone, and its customer site's My Bookings
     * link when it has its own domain.
     *
     * @return array{name: string, email: string, phone: string, manage_url: string, manage_label: string}
     */
    private function agencyDetails(FlightBooking $booking, bool $asAgent = false): array
    {
        $agent = $this->bookingAgent($booking);
        if ($asAgent && $agent !== null) {
            $name = trim((string) ($agent->agency_name ?: $agent->name));

            return [
                'name' => $name !== '' ? $name : 'Travel agent',
                'email' => trim((string) ($agent->email ?? '')),
                'phone' => trim((string) ($agent->phone ?? '')),
                'manage_url' => '',
                'manage_label' => '',
            ];
        }

        $tenant = $booking->tenant_id
            ? Tenant::query()->withoutGlobalScopes()->find($booking->tenant_id, ['id', 'name', 'domain', 'contact_email', 'contact_phone'])
            : null;

        $name = $tenant ? $this->tenantAppName((int) $tenant->id) : '';
        if ($name === '') {
            $name = trim((string) ($tenant?->name ?? ''));
        }
        if ($name === '') {
            $name = trim((string) config('app.name', 'Flight Booking'));
        }

        $domain = trim((string) ($tenant?->domain ?? ''));
        $domain = preg_replace('#^https?://#i', '', rtrim($domain, '/')) ?? '';

        // A B2B agent's traveller has no account on the agency's site, so their
        // ticket never points them to its My Bookings page.
        $linkToSite = $domain !== '' && $agent === null;

        return [
            'name' => $name,
            'email' => trim((string) ($tenant?->contact_email ?? '')),
            'phone' => trim((string) ($tenant?->contact_phone ?? '')),
            'manage_url' => $linkToSite ? (request()?->isSecure() ? 'https' : 'http') . '://' . $domain . '/customer/bookings' : '',
            'manage_label' => $linkToSite ? $domain : '',
        ];
    }

    /** The B2B agent who made the booking, or null for the agency's own customers. */
    private function bookingAgent(FlightBooking $booking): ?FlightAgent
    {
        $agentId = (int) data_get($booking->meta, 'agent_id', 0);
        if ($agentId < 1) {
            return null;
        }

        try {
            return FlightAgent::query()->withoutGlobalScopes()->find($agentId, ['id', 'name', 'agency_name', 'email', 'phone']);
        } catch (Throwable) {
            return null;
        }
    }

    /** The tenant's App Name setting as plain text ('' when unset). */
    private function tenantAppName(int $tenantId): string
    {
        try {
            $context = app(\Modules\Saas\Support\TenantContext::class);
            $settings = app(\Modules\Setting\Services\Setting\SettingServiceInterface::class);
            $previous = $context->id();
            $switch = (int) $previous !== $tenantId;
            if ($switch) {
                $context->setId($tenantId);
                $settings->refreshSettingBinding();
            }
            try {
                $value = setting('app_name');
            } finally {
                if ($switch) {
                    $context->setId($previous);
                    $settings->refreshSettingBinding();
                }
            }
        } catch (Throwable) {
            return '';
        }

        if (is_array($value)) {
            $value = $value[app()->getLocale()]
                ?? $value[(string) config('app.fallback_locale')]
                ?? collect($value)->first(fn ($text) => is_string($text) && trim($text) !== '');
        }

        return is_scalar($value) ? trim((string) $value) : '';
    }

    /**
     * Pure PHP standard PDF-1.4 generator fallback.
     */
    public function generatePurePdf(FlightBooking $booking, array $hide = []): string
    {
        $hide = $this->hideableSections($hide);
        // Same booking data as the HTML ticket; nothing invented.
        $asAgent = in_array(self::ISSUE_AS_AGENT, $hide, true) && $this->bookingAgent($booking) !== null;
        $d = array_map(fn ($value) => is_string($value) ? $this->pdfEscape($value) : $value, $this->ticketData($booking, $asAgent));
        $agency = mb_strtoupper($d['agency_name']);
        $travellerLines = [];
        foreach (array_values((array) ($d['travellers'] ?? [])) as $i => $row) {
            $row = array_map(fn ($cell) => $this->pdfEscape((string) $cell), (array) $row);
            $travellerLines[] = [10, ($i + 1) . ". {$row['name']} ({$row['type']})   |   Ticket: {$row['ticket_number']}   |   Seat: {$row['seat']}"];
        }
        $lines = array_values(array_filter([
            [16, in_array('agency_contact', $hide, true) ? 'ELECTRONIC TICKET ITINERARY / RECEIPT' : "{$agency} - ELECTRONIC TICKET ITINERARY / RECEIPT"],
            [11, "PNR: {$d['pnr']}   |   Reference: {$d['booking_reference']}"],
            [11, "Flight: {$d['flight_number']} {$d['airline_name']}   |   {$d['origin_city']} ({$d['origin_code']}) to {$d['dest_city']} ({$d['dest_code']})"],
            [11, "Departs: {$d['dep_date']} {$d['dep_time']}   |   Arrives: {$d['arr_date']} {$d['arr_time']}"],
            count($travellerLines) > 1 ? [11, 'Passengers: ' . count($travellerLines)] : [11, "Passenger: {$d['passenger_name']}   |   Ticket: {$d['ticket_number']}   |   Seat: {$d['seat']}"],
            ...(count($travellerLines) > 1 ? $travellerLines : []),
            in_array('baggage_meal', $hide, true) ? [11, "Class: {$d['cabin']}"] : [11, "Baggage: {$d['baggage']}   |   Class: {$d['cabin']}"],
            in_array('fare', $hide, true) ? [11, "Status: {$d['booking_status']}"] : [11, "Total: {$d['currency']} {$d['total_amount']}   |   Status: {$d['booking_status']}"],
            in_array('dangerous_goods', $hide, true) ? null : [8, 'Carriage of hazardous materials aboard aircraft is forbidden by civil aviation regulations.'],
        ]));
        $textStream1 = '';
        $y = 800;
        foreach ($lines as [$size, $text]) {
            $textStream1 .= "BT /F1 {$size} Tf 50 {$y} Td ({$text}) Tj ET\n";
            $y -= $size >= 16 ? 40 : 25;
        }

        $textStream2 = "BT /F1 14 Tf 50 800 Td (IMPORTANT TRAVEL ADVISORY & CARRIER CONDITIONS) Tj ET\n";
        $lineY = 765;
        foreach (array_slice($this->ticketAdvisory($booking), 0, 28) as $line) {
            foreach (explode("\n", wordwrap($line, 88, "\n", true)) as $wrappedLine) {
                if ($lineY < 70) {
                    break 2;
                }
                $safeLine = $this->pdfEscape($wrappedLine);
                $textStream2 .= "BT /F1 10 Tf 50 {$lineY} Td ({$safeLine}) Tj ET\n";
                $lineY -= 22;
            }
            $lineY -= 6;
        }

        $objects = [
            1 => '<</Type /Catalog /Pages 2 0 R>>',
            // Without the notes page, page 2 is left out of the page tree.
            2 => in_array('travel_notes', $hide, true)
                ? '<</Type /Pages /Kids [3 0 R] /Count 1>>'
                : '<</Type /Pages /Kids [3 0 R 4 0 R] /Count 2>>',
            3 => '<</Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] /Contents 5 0 R /Resources <</Font <</F1 7 0 R>>>>>>',
            4 => '<</Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] /Contents 6 0 R /Resources <</Font <</F1 7 0 R>>>>>>',
            5 => '<< /Length ' . strlen($textStream1) . " >>\nstream\n{$textStream1}endstream",
            6 => '<< /Length ' . strlen($textStream2) . " >>\nstream\n{$textStream2}endstream",
            7 => '<</Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold>>',
        ];

        $pdf = "%PDF-1.4\n";
        $offsets = [0];
        foreach ($objects as $number => $object) {
            $offsets[$number] = strlen($pdf);
            $pdf .= "{$number} 0 obj\n{$object}\nendobj\n";
        }
        $xrefOffset = strlen($pdf);
        $pdf .= "xref\n0 8\n0000000000 65535 f \n";
        for ($number = 1; $number <= 7; $number++) {
            $pdf .= sprintf("%010d 00000 n \n", $offsets[$number]);
        }
        $pdf .= "trailer <</Size 8 /Root 1 0 R>>\nstartxref\n{$xrefOffset}\n%%EOF\n";

        return $pdf;
    }

    /**
     * The browser used to print tickets: the configured path, else the first
     * Chrome / Chromium / Edge found in the usual Windows and Linux places.
     * Null when none is installed (the plain PDF is used instead).
     */
    public function pdfBrowserPath(): ?string
    {
        $configured = trim((string) config('flight.pdf_browser_path', ''));
        $candidates = array_filter([
            $configured,
            'C:\\Program Files\\Google\\Chrome\\Application\\chrome.exe',
            'C:\\Program Files (x86)\\Google\\Chrome\\Application\\chrome.exe',
            'C:\\Program Files (x86)\\Microsoft\\Edge\\Application\\msedge.exe',
            'C:\\Program Files\\Microsoft\\Edge\\Application\\msedge.exe',
            '/usr/bin/google-chrome',
            '/usr/bin/google-chrome-stable',
            '/usr/bin/chromium',
            '/usr/bin/chromium-browser',
            '/snap/bin/chromium',
            '/usr/bin/microsoft-edge',
            '/opt/google/chrome/chrome',
        ]);

        foreach ($candidates as $path) {
            if (@is_file($path)) {
                return $path;
            }
        }

        return null;
    }

    /** Delete a temporary folder made for one PDF, with everything in it. */
    private function removeDirectory(string $dir): void
    {
        if (! is_dir($dir)) {
            return;
        }
        $items = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($items as $item) {
            $item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
        }
        @rmdir($dir);
    }

    /**
     * The known section names from $hide (anything else is ignored), unique and sorted.
     *
     * @param  array<int, mixed>  $hide
     * @return list<string>
     */
    public function hideableSections(array $hide): array
    {
        $allowed = [...self::HIDEABLE_SECTIONS, self::ISSUE_AS_AGENT];
        $sections = array_values(array_unique(array_intersect($allowed, array_map(fn ($value) => is_scalar($value) ? strtolower(trim((string) $value)) : '', $hide))));
        sort($sections);

        return $sections;
    }

    protected function storePdfIfConfigured(FlightBooking $booking, string $pdfBinary): void
    {
        try {
            $disk = config('filesystems.default', 'local');
            $ref = preg_replace('/[^A-Za-z0-9_-]/', '', $booking->booking_reference ?: 'REF');
            $path = "flight-etickets/{$ref}.pdf";
            Storage::disk($disk)->put($path, $pdfBinary);
        } catch (Throwable $e) {
            Log::info('E-ticket PDF archive store skipped: ' . $e->getMessage());
        }
    }

    public function ticketAdvisory(FlightBooking $booking): array
    {
        $tenant = $booking->tenant_id
            ? Tenant::query()->withoutGlobalScopes()->find($booking->tenant_id)
            : null;
        $text = trim((string) data_get(
            $tenant?->settings,
            'flight_booking.ticket_advisory',
            self::DEFAULT_TICKET_ADVISORY
        ));

        $lines = array_values(array_filter(array_map('trim', preg_split('/\r\n|\r|\n/', $text) ?: []), fn ($line) => $line !== ''));

        // The agency types this text; "1 hours" / "1 minutes" read as typos on a ticket.
        return array_map(fn (string $line): string => preg_replace('/(?<![\d.,])\b1 (hour|minute|day)s\b/i', '1 $1', $line) ?? $line, $lines);
    }

    private function pdfEscape(string $text): string
    {
        $text = iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $text) ?: $text;
        return str_replace(['\\', '(', ')'], ['\\\\', '\\(', '\\)'], $text);
    }
}
