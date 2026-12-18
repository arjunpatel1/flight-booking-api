<?php

namespace Modules\Flight\Http\Controllers\Api\V1;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Core\Http\Controllers\Controller;
use Modules\Flight\Http\Middleware\EnsureFlightAgencyAdmin;
use Modules\Flight\Services\Booking\FlightPnrAllocationService;
use Modules\Flight\Services\Notification\FlightAlertRecipients;
use Modules\Flight\Services\Pricing\FlightConvenienceFee;
use Modules\Flight\Services\Servicing\FlightRefundPolicyService;
use Modules\Saas\Models\Tenant;
use Modules\Support\ApiResponse;

class FlightBookingSettingsController extends Controller
{
    private const FLIGHT_CONFIGURATION_KEYS = [
        'route_catalog',
        'route_pnrs',
        'inventory_overrides',
        'ancillaries_catalog',
        'fare_family_overrides',
    ];

    private const DEFAULT_TICKET_ADVISORY = "Passengers should arrive at the departure terminal at least 2 hours before domestic flights and 3 hours before international flights.\nCarry valid government-issued photo identification for airport entry and security clearance.\nCheck-in counters close 60 minutes before departure and boarding gates close 20 minutes before departure.\nBaggage allowances, changes, cancellations, and refunds are subject to the selected fare family and the operating carrier's conditions of carriage.";

    public function show(Request $request): JsonResponse
    {
        $tenant = $this->tenantFor($request);

        return ApiResponse::success($this->bookingSettings($tenant));
    }

    /** Public calendar hint; staff notification recipients remain private. */
    public function showPublicBookingWindow(Request $request): JsonResponse
    {
        $tenant = $this->tenantForRead($request);

        return ApiResponse::success([
            'minimum_advance_booking_days' => (int) data_get($tenant?->settings, 'flight_booking.minimum_advance_booking_days', 0),
        ]);
    }

    public function update(Request $request): JsonResponse
    {
        if (filled($request->input('invoice.gstin'))) {
            $request->merge(['invoice' => array_replace((array) $request->input('invoice'), [
                'gstin' => strtoupper(preg_replace('/\s+/', '', (string) $request->input('invoice.gstin'))),
            ])]);
        }
        $data = $request->validate([
            'minimum_advance_booking_days' => ['required', 'integer', 'min:0', 'max:365'],
            // Optional so older admin screens that only send the booking window keep saving.
            'pnr_confirmation_timeout_minutes' => ['sometimes', 'integer', 'min:0', 'max:10080'],
            'booking_alert_emails' => ['sometimes', 'array', 'max:10'],
            'booking_alert_emails.*' => ['email', 'max:190'],
            // Owner WhatsApp numbers (with country code) for alerts such as
            // extra baggage requests.
            'booking_alert_whatsapp_numbers' => ['sometimes', 'array', 'max:5'],
            'booking_alert_whatsapp_numbers.*' => ['string', 'regex:/^\+?[0-9 ()-]{10,20}$/'],
            'convenience_fee_per_passenger' => ['sometimes', 'numeric', 'min:0', 'max:100000'],
            // Details printed on the agency's GST invoices.
            'invoice' => ['sometimes', 'array'],
            'invoice.legal_name' => ['nullable', 'string', 'max:150'],
            'invoice.gstin' => ['nullable', 'string', 'regex:/^[0-9]{2}[A-Z]{5}[0-9]{4}[A-Z][1-9A-Z]Z[0-9A-Z]$/'],
            'invoice.address' => ['nullable', 'string', 'max:500'],
            'invoice.state_code' => ['nullable', 'string', 'regex:/^[0-9]{2}$/'],
            'invoice.invoice_prefix' => ['nullable', 'string', 'max:12', 'regex:/^[A-Za-z0-9\/-]+$/'],
            'invoice.sac_code' => ['nullable', 'string', 'regex:/^[0-9]{6}$/'],
            'invoice.service_gst_rate' => ['nullable', 'numeric', 'min:0', 'max:28'],
            // What each payment gateway takes from the agency, for Profit & Loss.
            'gateway_charges' => ['sometimes', 'array'],
            'gateway_charges.*.percent' => ['nullable', 'numeric', 'min:0', 'max:20'],
            'gateway_charges.*.fixed' => ['nullable', 'numeric', 'min:0', 'max:1000'],
            'gateway_charges.*.gst_on_fee' => ['nullable', 'boolean'],
            // Where B2B agents send money for a wallet top-up by bank transfer or UPI.
            'offline_payment' => ['sometimes', 'array'],
            'offline_payment.account_name' => ['nullable', 'string', 'max:120'],
            'offline_payment.bank_name' => ['nullable', 'string', 'max:120'],
            'offline_payment.account_number' => ['nullable', 'string', 'regex:/^[0-9 ]{6,24}$/'],
            'offline_payment.ifsc' => ['nullable', 'string', 'regex:/^[A-Za-z]{4}0[A-Za-z0-9]{6}$/'],
            'offline_payment.upi_id' => ['nullable', 'string', 'max:100', 'regex:/^[A-Za-z0-9._-]{2,}@[A-Za-z]{2,}$/'],
            'offline_payment.instructions' => ['nullable', 'string', 'max:500'],
        ], [
            'offline_payment.account_number.regex' => 'Enter the bank account number (digits only).',
            'offline_payment.ifsc.regex' => 'Enter a valid 11-character IFSC (e.g. HDFC0001234).',
            'offline_payment.upi_id.regex' => 'Enter a valid UPI ID (e.g. balajitravels@okhdfc).',
            'invoice.gstin.regex' => 'Enter a valid 15-character GSTIN (e.g. 36ABCDE1234F1Z5).',
            'invoice.state_code.regex' => 'Enter the 2-digit GST state code (e.g. 36 for Telangana).',
        ]);

        $tenant = $this->tenantFor($request);
        $settings = (array) ($tenant->settings ?? []);
        $flightSettings = (array) ($settings['flight_booking'] ?? []);
        $flightSettings['minimum_advance_booking_days'] = (int) $data['minimum_advance_booking_days'];
        if (array_key_exists('pnr_confirmation_timeout_minutes', $data)) {
            $flightSettings['pnr_confirmation_timeout_minutes'] = (int) $data['pnr_confirmation_timeout_minutes'];
        }
        if (array_key_exists('booking_alert_emails', $data)) {
            // Agency alerts list every agent's customers: never send them to an agent.
            foreach ($data['booking_alert_emails'] as $index => $email) {
                if (FlightAlertRecipients::isAgentEmail((int) $tenant->id, (string) $email)) {
                    throw ValidationException::withMessages([
                        "booking_alert_emails.{$index}" => "{$email} belongs to a B2B agent. Agency alerts include every agent's customers, so use the agency's own email here.",
                    ]);
                }
            }
            $flightSettings['booking_alert_emails'] = array_values(array_unique(array_map(
                fn ($email) => strtolower(trim((string) $email)),
                $data['booking_alert_emails'],
            )));
        }
        if (array_key_exists('booking_alert_whatsapp_numbers', $data)) {
            $flightSettings['booking_alert_whatsapp_numbers'] = array_values(array_unique(array_filter(array_map(
                fn ($number) => preg_replace('/\D+/', '', (string) $number),
                $data['booking_alert_whatsapp_numbers'],
            ))));
        }
        // Saving this page sends 0 for a tenant that never set a fee; that must
        // not count as setting one, or fares with their own fee would be reset.
        $currentFee = $flightSettings['convenience_fee_per_passenger'] ?? null;
        $newFee = array_key_exists('convenience_fee_per_passenger', $data) ? round((float) $data['convenience_fee_per_passenger'], 2) : null;
        $feeChanged = $newFee !== null && $newFee !== round((float) ($currentFee ?? 0), 2);
        if ($feeChanged) {
            $flightSettings['convenience_fee_per_passenger'] = $newFee;
        }
        if (array_key_exists('invoice', $data)) {
            $invoice = collect((array) $data['invoice'])->map(fn ($value) => is_string($value) ? trim($value) : $value)->all();
            if (filled($invoice['gstin'] ?? null)) {
                $invoice['gstin'] = strtoupper($invoice['gstin']);
                // The GSTIN starts with its state's code.
                $invoice['state_code'] = substr($invoice['gstin'], 0, 2);
            }
            $flightSettings['invoice'] = array_replace((array) ($flightSettings['invoice'] ?? []), $invoice);
        }
        if (array_key_exists('offline_payment', $data)) {
            $offline = (array) $data['offline_payment'];
            $flightSettings['offline_payment'] = [
                'account_name' => trim((string) ($offline['account_name'] ?? '')),
                'bank_name' => trim((string) ($offline['bank_name'] ?? '')),
                'account_number' => preg_replace('/\s+/', '', (string) ($offline['account_number'] ?? '')),
                'ifsc' => strtoupper(trim((string) ($offline['ifsc'] ?? ''))),
                'upi_id' => strtolower(trim((string) ($offline['upi_id'] ?? ''))),
                'instructions' => trim((string) ($offline['instructions'] ?? '')),
            ];
        }
        if (array_key_exists('gateway_charges', $data)) {
            $charges = [];
            foreach (['razorpay', 'direct_upi'] as $gateway) {
                $row = (array) ($data['gateway_charges'][$gateway] ?? []);
                $charges[$gateway] = [
                    'percent' => round((float) ($row['percent'] ?? 0), 3),
                    'fixed' => round((float) ($row['fixed'] ?? 0), 2),
                    'gst_on_fee' => (bool) ($row['gst_on_fee'] ?? true),
                ];
            }
            $flightSettings['gateway_charges'] = $charges;
        }
        $settings['flight_booking'] = $flightSettings;
        DB::transaction(function () use ($tenant, $settings, $feeChanged, $newFee) {
            $tenant->forceFill(['settings' => $settings])->save();
            if ($feeChanged) {
                app(FlightConvenienceFee::class)->applyToFares((int) $tenant->id, $newFee);
            }
        });

        return ApiResponse::updated($this->bookingSettings($tenant->fresh()), 'Flight booking settings saved.');
    }

    private function bookingSettings(Tenant $tenant): array
    {
        return [
            'minimum_advance_booking_days' => (int) data_get($tenant->settings, 'flight_booking.minimum_advance_booking_days', 0),
            'pnr_confirmation_timeout_minutes' => FlightPnrAllocationService::timeoutMinutes($tenant),
            'booking_alert_emails' => array_values((array) data_get($tenant->settings, 'flight_booking.booking_alert_emails', [])),
            'booking_alert_whatsapp_numbers' => array_values((array) data_get($tenant->settings, 'flight_booking.booking_alert_whatsapp_numbers', [])),
            'convenience_fee_per_passenger' => (float) data_get($tenant->settings, 'flight_booking.convenience_fee_per_passenger', 0),
            'invoice' => app(\Modules\Flight\Services\Invoice\FlightInvoiceService::class)->sellerDetails($tenant),
            'gateway_charges' => \Modules\Flight\Services\Report\FlightProfitService::gatewayCharges($tenant),
            'offline_payment' => self::offlinePaymentDetails($tenant),
        ];
    }

    /**
     * The agency's bank account and UPI ID for B2B wallet top-ups by transfer
     * (empty strings when not set).
     *
     * @return array{account_name: string, bank_name: string, account_number: string, ifsc: string, upi_id: string, instructions: string}
     */
    public static function offlinePaymentDetails(?Tenant $tenant): array
    {
        $saved = (array) data_get($tenant?->settings, 'flight_booking.offline_payment', []);
        $details = [];
        foreach (['account_name', 'bank_name', 'account_number', 'ifsc', 'upi_id', 'instructions'] as $key) {
            $details[$key] = trim((string) ($saved[$key] ?? ''));
        }

        return $details;
    }

    /** Tenant cancellation & refund policy (defaults until the tenant saves its own). */
    public function showRefundPolicy(Request $request, FlightRefundPolicyService $policies): JsonResponse
    {
        $tenant = $this->tenantFor($request);

        return ApiResponse::success([
            'policy' => $policies->policyFor($tenant),
            'defaults' => $policies->normalize(FlightRefundPolicyService::DEFAULT_POLICY),
            'is_customised' => data_get($tenant->settings, 'flight_booking.refund_policy') !== null,
        ]);
    }

    /**
     * Customer-facing copy of the policy for the results page's "Fare Summary &
     * Rules" tab. Read-only; the tenant comes from the storefront domain like
     * the public configuration endpoint.
     */
    public function showPublicRefundPolicy(Request $request, FlightRefundPolicyService $policies): JsonResponse
    {
        $tenant = $this->tenantForRead($request);
        $policy = $tenant ? $policies->policyFor($tenant) : null;
        // Travellers read the settings-based facts followed by the agency's own notes.
        if ($policy !== null) {
            $policy['policy_notes'] = $policies->policyText($policy);
        }

        return ApiResponse::success(['policy' => $policy]);
    }

    public function updateRefundPolicy(Request $request, FlightRefundPolicyService $policies): JsonResponse
    {
        $data = $request->validate(FlightRefundPolicyService::rules());
        $policy = $policies->normalize($data);

        $tenant = $this->tenantFor($request);
        $settings = (array) ($tenant->settings ?? []);
        $flightSettings = (array) ($settings['flight_booking'] ?? []);
        $flightSettings['refund_policy'] = $policy;
        $settings['flight_booking'] = $flightSettings;
        $tenant->forceFill(['settings' => $settings])->save();

        return ApiResponse::updated(['policy' => $policy, 'is_customised' => true], 'Refund policy saved.');
    }

    public function showTicketAdvisory(Request $request): JsonResponse
    {
        $tenant = $this->tenantFor($request);

        return ApiResponse::success([
            'ticket_advisory' => (string) data_get(
                $tenant->settings,
                'flight_booking.ticket_advisory',
                self::DEFAULT_TICKET_ADVISORY
            ),
        ]);
    }

    public function updateTicketAdvisory(Request $request): JsonResponse
    {
        $data = $request->validate([
            'ticket_advisory' => ['required', 'string', 'max:12000'],
        ]);

        $tenant = $this->tenantFor($request);
        $settings = (array) ($tenant->settings ?? []);
        $flightSettings = (array) ($settings['flight_booking'] ?? []);
        $flightSettings['ticket_advisory'] = trim($data['ticket_advisory']);
        $settings['flight_booking'] = $flightSettings;
        $tenant->forceFill(['settings' => $settings])->save();

        return ApiResponse::updated([
            'ticket_advisory' => $flightSettings['ticket_advisory'],
        ], 'E-ticket travel advisory saved.');
    }

    /** Read tenant-scoped flight configuration used by legacy flight screens. */
    public function showConfiguration(Request $request, string $key): JsonResponse
    {
        abort_unless(in_array($key, self::FLIGHT_CONFIGURATION_KEYS, true), 404);
        $tenant = $this->tenantForRead($request);
        $value = data_get($tenant?->settings, "flight_booking.configurations.{$key}");

        // This read is public (the storefront needs routes and prices), so
        // anyone who is not an agency administrator gets only what a customer
        // may see: no PNRs, purchase details or seat-load figures.
        $viewer = $request->user();
        if (! EnsureFlightAgencyAdmin::allows($viewer)) {
            $value = $this->publicConfigurationValue($key, $value);
        }

        return ApiResponse::success([
            'key' => $key,
            'value' => $value,
            'exists' => $value !== null,
        ]);
    }

    /** Route fields that describe the agency's purchase, never shown to the public. */
    private const PRIVATE_ROUTE_FIELDS = [
        'pnr', 'pnr_number', 'pnrs', 'pnr_list', 'purchase_date', 'purchase_price',
        'purchase_cost', 'cost_price', 'total_seats_price', 'supplier', 'supplier_notes', 'notes',
        'total_seats', 'total_adult_seats', 'total_child_seats',
        'consumed_seats', 'consumed_adult_seats', 'consumed_child_seats',
    ];

    private function publicConfigurationValue(string $key, mixed $value): mixed
    {
        if ($key === 'route_pnrs') {
            return null;
        }
        if ($key !== 'route_catalog' || ! is_array($value)) {
            return $value;
        }

        return array_values(array_map(function ($route) {
            if (! is_array($route)) {
                return $route;
            }
            $adultTotal = (int) ($route['total_adult_seats'] ?? 0);
            $childTotal = (int) ($route['total_child_seats'] ?? 0);
            $total = (int) ($route['total_seats'] ?? 0) ?: $adultTotal + $childTotal;
            $consumed = (int) ($route['consumed_seats'] ?? 0)
                ?: (int) ($route['consumed_adult_seats'] ?? 0) + (int) ($route['consumed_child_seats'] ?? 0);
            if ($total > 0) {
                $route['available_seats'] = max(0, $total - $consumed);
                if ($adultTotal > 0 || $childTotal > 0) {
                    $route['available_adult_seats'] = max(0, $adultTotal - (int) ($route['consumed_adult_seats'] ?? 0));
                    $route['available_child_seats'] = max(0, $childTotal - (int) ($route['consumed_child_seats'] ?? 0));
                }
            }

            return array_diff_key($route, array_flip(self::PRIVATE_ROUTE_FIELDS));
        }, $value));
    }

    /** Persist tenant-scoped flight configuration in the database. */
    public function updateConfiguration(Request $request, string $key): JsonResponse
    {
        abort_unless(in_array($key, self::FLIGHT_CONFIGURATION_KEYS, true), 404);
        $validated = $request->validate(['value' => ['present', 'array', 'max:10000']]);
        $tenant = $this->tenantFor($request);
        $savedValue = DB::transaction(function () use ($tenant, $key, $validated) {
            $lockedTenant = Tenant::query()->withoutGlobalScopes()->lockForUpdate()->findOrFail($tenant->id);
            $settings = (array) ($lockedTenant->settings ?? []);
            $flightSettings = (array) ($settings['flight_booking'] ?? []);
            $configurations = (array) ($flightSettings['configurations'] ?? []);
            $configurations[$key] = $validated['value'];
            $flightSettings['configurations'] = $configurations;
            $settings['flight_booking'] = $flightSettings;
            $lockedTenant->forceFill(['settings' => $settings])->save();

            return $configurations[$key];
        });

        return ApiResponse::success([
            'key' => $key,
            'value' => $savedValue,
            'exists' => true,
        ], 'Flight configuration saved.');
    }

    public static function defaultTicketAdvisory(): string
    {
        return self::DEFAULT_TICKET_ADVISORY;
    }

    private function tenantFor(Request $request): Tenant
    {
        $tenantId = $request->user()?->tenant_id
            ?? $request->attributes->get('tenant_id')
            ?? $request->attributes->get('tenant')?->id;

        abort_unless($tenantId, 403, 'A tenant admin account is required to manage flight booking settings.');

        return Tenant::query()->withoutGlobalScopes()->findOrFail($tenantId);
    }

    private function tenantForRead(Request $request): ?Tenant
    {
        $tenantId = $request->user()?->tenant_id
            ?? $request->attributes->get('tenant_id')
            ?? $request->attributes->get('tenant')?->id
            ?? $request->header('X-Tenant-ID')
            ?? $request->query('tenant_id');

        // The central storefront searches across tenants and has no single
        // configuration or refund policy until an agency has been selected.
        if ($tenantId === null) {
            return null;
        }

        abort_unless(filter_var($tenantId, FILTER_VALIDATE_INT) !== false && (int) $tenantId > 0, 400, 'Invalid tenant identifier.');

        return Tenant::query()->withoutGlobalScopes()->where('is_active', true)->findOrFail((int) $tenantId);
    }
}
