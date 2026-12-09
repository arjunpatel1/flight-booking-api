<?php

use Illuminate\Support\Facades\Route;
use Modules\Flight\Http\Controllers\Api\V1\FlightAircraftController;
use Modules\Flight\Http\Controllers\Api\V1\FlightAirlineController;
use Modules\Flight\Http\Controllers\Api\V1\FlightAirportController;
use Modules\Flight\Http\Controllers\Api\V1\FlightFareController;
use Modules\Flight\Http\Controllers\Api\V1\FlightFareFamilyController;
use Modules\Flight\Http\Controllers\Api\V1\FlightCabinClassController;
use Modules\Flight\Http\Controllers\Api\V1\FlightInventoryController;
use Modules\Flight\Http\Controllers\Api\V1\FlightInventoryLedgerController;
use Modules\Flight\Http\Controllers\Api\V1\FlightMetaController;
use Modules\Flight\Http\Controllers\Api\V1\FlightRouteController;
use Modules\Flight\Http\Controllers\Api\V1\FlightScheduleController;
use Modules\Flight\Http\Controllers\Api\V1\FlightSupplierController;
use Modules\Flight\Http\Controllers\Api\V1\FlightCommissionRuleController;
use Modules\Flight\Http\Controllers\Api\V1\FlightB2BController;
use Modules\Flight\Http\Controllers\Api\V1\FlightWalletController;
use Modules\Flight\Http\Controllers\Api\V1\FlightSubscriptionController;
use Modules\Flight\Http\Controllers\Api\V1\FlightWalletTopUpController;
use Modules\Flight\Http\Controllers\Api\V1\FlightSearchController;
use Modules\Flight\Http\Controllers\Api\V1\FlightBookingSettingsController;
use Modules\Flight\Http\Controllers\Api\V1\FlightHoldController;
use Modules\Flight\Http\Controllers\Api\V1\FlightBookingController;
use Modules\Flight\Http\Controllers\Api\V1\FlightAncillaryController;
use Modules\Flight\Http\Controllers\Api\V1\FlightPaymentController;
use Modules\Flight\Http\Controllers\Api\V1\FlightReportController;
use Modules\Flight\Http\Controllers\Api\V1\FlightCustomerAdminController;
use Modules\Flight\Http\Controllers\Api\V1\FlightInvoiceController;
use Modules\Flight\Http\Controllers\Api\V1\FlightOfferController;
use Modules\Flight\Http\Controllers\Api\V1\FlightTicketController;
use Modules\Flight\Http\Controllers\Api\V1\FlightServicingController;
use Modules\Flight\Http\Controllers\Api\V1\FlightSettlementController;
use Modules\Flight\Http\Controllers\Api\V1\FlightNotificationController;
use Modules\Flight\Http\Controllers\Api\V1\FlightWebhookController;
use Modules\Flight\Http\Controllers\Api\V1\FlightCustomerAuthController;
use Modules\Flight\Http\Middleware\EnsureFlightAgencyAdmin;
use Modules\Flight\Http\Middleware\EnsureFlightBookingAccess;
use Modules\Flight\Http\Middleware\RestrictB2BPartnerAccess;
use Modules\Saas\Http\Middleware\ApplyActingTenant;
use Modules\Saas\Http\Middleware\EnsureAuthenticatedTenant;

// RestrictB2BPartnerAccess: B2B partner logins may only reach the public
// endpoints and their own /b2b workspace endpoints.
Route::prefix('flight')->middleware(RestrictB2BPartnerAccess::class)->group(function () {
    // Public reference metadata, directory lookups, customer flight search.
    // Admin pages use these too, so the platform Super Admin's chosen tenant
    // (Tenant filter) applies here as well; guests are unaffected.
    Route::withoutMiddleware(['auth', EnsureAuthenticatedTenant::class])->middleware(ApplyActingTenant::class)->group(function () {
        // Separate budgets: mistakes on the sign-up form never block logging in.
        Route::post('/customer-auth/register', [FlightCustomerAuthController::class, 'register'])->middleware('throttle:flight-customer-register');
        Route::post('/customer-auth/login', [FlightCustomerAuthController::class, 'login'])->middleware('throttle:flight-customer-login');
        // Send/verify/resend happen within a minute, so the 3/min login limiter
        // is too tight. FlightCustomerOtpService also caps sends per number and
        // wrong guesses per code.
        Route::post('/customer-auth/otp/request', [FlightCustomerAuthController::class, 'requestOtp'])->middleware('throttle:10,1');
        Route::post('/customer-auth/otp/verify', [FlightCustomerAuthController::class, 'verifyOtp'])->middleware('throttle:10,1');
        // Forgot password: a code from /otp/request proves the mobile number.
        Route::post('/customer-auth/password/reset', [FlightCustomerAuthController::class, 'resetPassword'])->middleware('throttle:10,1');

        Route::get('/booking-options/resolve', [FlightFareController::class, 'resolveBookingOption']);

        Route::get('/meta', [FlightMetaController::class, 'index']);
        Route::get('/cabin-classes', [FlightCabinClassController::class, 'index']);
        Route::get('/airports', [FlightAirportController::class, 'index']);
        Route::get('/airports/{identifier}', [FlightAirportController::class, 'show']);
        Route::get('/airlines', [FlightAirlineController::class, 'index']);
        Route::get('/airlines/{identifier}', [FlightAirlineController::class, 'show']);
        Route::get('/aircraft', [FlightAircraftController::class, 'index']);
        Route::get('/aircraft/{identifier}', [FlightAircraftController::class, 'show']);
        Route::get('/fare-families', [FlightFareFamilyController::class, 'index']);
        Route::get('/fare-families/{identifier}', [FlightFareFamilyController::class, 'show']);
        Route::get('/configuration/{key}', [FlightBookingSettingsController::class, 'showConfiguration']);
        Route::get('/public/booking-window', [FlightBookingSettingsController::class, 'showPublicBookingWindow']);
        Route::get('/public/refund-policy', [FlightBookingSettingsController::class, 'showPublicRefundPolicy']);
        Route::get('/public/route-dates', [FlightRouteController::class, 'flyingDates']);

        // Phase 11: Customer Flight Search & Aggregation
        Route::match(['get', 'post'], '/search', [FlightSearchController::class, 'search']);
        Route::post('/search/multi-city', [FlightSearchController::class, 'searchMultiCity']);
        Route::get('/search/filters', [FlightSearchController::class, 'filters']);
        Route::get('/search/workspace', [FlightSearchController::class, 'workspace']);

        // Phase 12: Public/Guest Price Check, Inventory Hold & Quotes
        Route::post('/price-check', [FlightHoldController::class, 'priceCheck']);
        Route::post('/inventory/check', [FlightHoldController::class, 'inventoryCheck']);
        Route::post('/holds', [FlightHoldController::class, 'createHold'])->middleware('throttle:30,1');
        Route::get('/holds/{identifier}', [FlightHoldController::class, 'getHold'])->middleware('throttle:120,1');
        // Opaque HOLD-/QUOTE- references only, owner-checked, rate limited per IP.
        Route::post('/holds/{identifier}/release', [FlightHoldController::class, 'releaseHold'])->middleware('throttle:30,1');
        Route::post('/quotes', [FlightHoldController::class, 'createQuote'])->middleware('throttle:30,1');
        Route::get('/quotes/{identifier}', [FlightHoldController::class, 'getQuote'])->middleware('throttle:120,1');
        Route::get('/offers', [FlightOfferController::class, 'index']);
        Route::post('/offers/validate', [FlightOfferController::class, 'validateCode']);

        // Phase 13: Flight Booking Lifecycle (Public / Guest / Customer)
        Route::post('/bookings', [FlightBookingController::class, 'createBooking']);
        // Round trip / multi city: every flight booked together, paid once.
        Route::post('/trips', [FlightBookingController::class, 'createTripBooking']);

        // Phase 15 / 21: gateway callbacks are signature-checked, not token-checked.
        Route::post('/payments/webhook/{gateway}', [FlightPaymentController::class, 'webhook']);
        Route::post('/webhooks/{provider}', [FlightWebhookController::class, 'handleWebhook']);

        // A booking reference is printed on tickets and ids are sequential, so
        // these need staff, the owning customer, or the guest's booking token.
        Route::middleware(EnsureFlightBookingAccess::class)->group(function () {
            Route::get('/bookings/{identifier}', [FlightBookingController::class, 'getBooking']);
            Route::get('/bookings/{identifier}/status', [FlightBookingController::class, 'bookingStatus']);

            Route::post('/bookings/{identifier}/ancillaries', [FlightAncillaryController::class, 'addAncillaryToBooking']);

            Route::post('/bookings/{identifier}/payment', [FlightPaymentController::class, 'initiate']);
            Route::post('/payments/{reference}/verify', [FlightPaymentController::class, 'verify']);
            Route::post('/payments/{reference}/failed', [FlightPaymentController::class, 'failed']);
            Route::get('/payments/{reference}', [FlightPaymentController::class, 'show']);
            Route::get('/bookings/{identifier}/payment-options', [FlightPaymentController::class, 'paymentOptions']);

            Route::get('/bookings/{identifier}/notifications', [FlightNotificationController::class, 'bookingNotifications']);

            Route::post('/bookings/{identifier}/issue-ticket', [FlightTicketController::class, 'issueTicket']);
            Route::get('/bookings/{identifier}/ticket', [FlightTicketController::class, 'showTicket']);
            Route::get('/bookings/{identifier}/eticket/download', [FlightTicketController::class, 'downloadEticket']);
            Route::get('/bookings/{identifier}/eticket/preview', [FlightTicketController::class, 'previewEticket']);
            // GST invoice of a paid booking.
            Route::get('/bookings/{identifier}/invoice', [FlightInvoiceController::class, 'show'])->middleware('throttle:30,1');
        });
    });

    // Staff-only booking actions (admin Booking Details / Bookings pages).
    // Previously public: anyone with a booking reference could mark it paid,
    // cancel it (which now issues a refund) or edit its passengers.
    Route::post('/bookings/{identifier}/confirm', [FlightBookingController::class, 'confirmBooking']);
    Route::post('/bookings/{identifier}/cancel', [FlightBookingController::class, 'cancelBooking']);
    Route::put('/bookings/{identifier}/passengers/{passengerId}', [FlightBookingController::class, 'updatePassenger']);

    // Phase 17: Cancellation, Refunds & Rescheduling (Servicing). Staff only:
    // these used to sit in the public group above, so anyone holding a
    // booking reference could cancel or reschedule it, or mark a refund paid.
    Route::get('/bookings/{identifier}/servicing', [FlightServicingController::class, 'show']);
    Route::get('/bookings/{identifier}/cancellation-quote', [FlightServicingController::class, 'quoteCancellation']);
    Route::post('/bookings/{identifier}/cancel-servicing', [FlightServicingController::class, 'cancel']);
    Route::get('/bookings/{identifier}/reschedule/search', [FlightServicingController::class, 'searchReplacement']);
    Route::post('/bookings/{identifier}/reschedule', [FlightServicingController::class, 'reschedule']);
    Route::post('/bookings/{identifier}/reschedule/check-payment', [FlightServicingController::class, 'checkReschedulePayment']);
    Route::post('/bookings/{identifier}/reschedule/cancel-pending', [FlightServicingController::class, 'cancelPendingReschedule']);
    Route::post('/bookings/{identifier}/refunds/{refundId}/retry', [FlightServicingController::class, 'retryRefund'])->whereNumber('refundId');
    Route::post('/bookings/{identifier}/refunds/{refundId}/mark-processed', [FlightServicingController::class, 'markRefundProcessed'])->whereNumber('refundId');

    Route::post('/customer-auth/logout', [FlightCustomerAuthController::class, 'logout'])
        ->middleware('auth:sanctum')
        ->withoutMiddleware(['auth', EnsureAuthenticatedTenant::class]);
    Route::get('/customer-auth/bookings', [FlightCustomerAuthController::class, 'bookings'])
        ->middleware('auth:sanctum')
        ->withoutMiddleware(['auth', EnsureAuthenticatedTenant::class]);
    // The signed-in customer's own profile and password.
    Route::get('/customer-auth/profile', [FlightCustomerAuthController::class, 'profile'])
        ->middleware('auth:sanctum')
        ->withoutMiddleware(['auth', EnsureAuthenticatedTenant::class]);
    Route::put('/customer-auth/profile', [FlightCustomerAuthController::class, 'updateProfile'])
        ->middleware(['auth:sanctum', 'throttle:20,1'])
        ->withoutMiddleware(['auth', EnsureAuthenticatedTenant::class]);
    Route::put('/customer-auth/password', [FlightCustomerAuthController::class, 'changePassword'])
        ->middleware(['auth:sanctum', 'throttle:10,1'])
        ->withoutMiddleware(['auth', EnsureAuthenticatedTenant::class]);
    Route::get('/customer-auth/bookings/{identifier}/ticket', [FlightCustomerAuthController::class, 'downloadBookingTicket'])
        ->middleware('auth:sanctum')
        ->withoutMiddleware(['auth', EnsureAuthenticatedTenant::class]);
    Route::get('/customer-auth/bookings/{identifier}/ticket/preview', [FlightCustomerAuthController::class, 'previewBookingTicket'])
        ->middleware('auth:sanctum')
        ->withoutMiddleware(['auth', EnsureAuthenticatedTenant::class]);
    Route::get('/customer-auth/bookings/{identifier}/invoice', [FlightInvoiceController::class, 'showForCustomer'])
        ->middleware(['auth:sanctum', 'throttle:30,1'])
        ->withoutMiddleware(['auth', EnsureAuthenticatedTenant::class]);
    Route::get('/customer-auth/bookings/{identifier}/cancellation-quote', [FlightCustomerAuthController::class, 'cancellationQuote'])
        ->middleware('auth:sanctum')
        ->withoutMiddleware(['auth', EnsureAuthenticatedTenant::class]);
    Route::post('/customer-auth/bookings/{identifier}/cancel', [FlightCustomerAuthController::class, 'cancelBooking'])
        ->middleware(['auth:sanctum', 'throttle:10,1'])
        ->withoutMiddleware(['auth', EnsureAuthenticatedTenant::class]);

    // Reference Management (Super Admin & Flight Admin)

    // ── Flight coupons & discounts (admin, per tenant) ──────────────────
    foreach (['coupons' => 'coupon', 'discounts' => 'discount'] as $path => $kind) {
        Route::prefix('/'.$path)->middleware('tenant.feature:flight_coupons')->controller(FlightOfferAdminController::class)->group(function () use ($kind) {
            Route::get('/', 'index')->defaults('kind', $kind)->middleware('can:admin.vouchers.index');
            Route::get('/form/meta', 'formMeta')->defaults('kind', $kind)->middleware('permission:admin.vouchers.edit|admin.vouchers.create');
            Route::get('/{id}', 'show')->defaults('kind', $kind)->whereNumber('id')->middleware('permission:admin.vouchers.show|admin.vouchers.edit');
            Route::post('/', 'store')->defaults('kind', $kind)->middleware('can:admin.vouchers.create');
            Route::put('/{id}', 'update')->defaults('kind', $kind)->whereNumber('id')->middleware('can:admin.vouchers.edit');
            Route::delete('/{ids}', 'destroy')->defaults('kind', $kind)->middleware('can:admin.vouchers.destroy');
        });
    }

    Route::get('/settings/booking-window', [FlightBookingSettingsController::class, 'show']);
    Route::put('/settings/booking-window', [FlightBookingSettingsController::class, 'update']);
    Route::get('/settings/ticket-advisory', [FlightBookingSettingsController::class, 'showTicketAdvisory']);
    Route::put('/settings/ticket-advisory', [FlightBookingSettingsController::class, 'updateTicketAdvisory']);
    Route::get('/settings/refund-policy', [FlightBookingSettingsController::class, 'showRefundPolicy']);
    Route::put('/settings/refund-policy', [FlightBookingSettingsController::class, 'updateRefundPolicy']);
    Route::put('/configuration/{key}', [FlightBookingSettingsController::class, 'updateConfiguration']);

    Route::get('/timezones', [FlightAirportController::class, 'timezones']);
    Route::post('/airports', [FlightAirportController::class, 'store']);
    Route::put('/airports/{identifier}', [FlightAirportController::class, 'update']);
    Route::delete('/airports/{identifier}', [FlightAirportController::class, 'destroy']);

    Route::post('/airlines', [FlightAirlineController::class, 'store']);
    Route::put('/airlines/{identifier}', [FlightAirlineController::class, 'update']);
    Route::delete('/airlines/{identifier}', [FlightAirlineController::class, 'destroy']);

    Route::post('/aircraft', [FlightAircraftController::class, 'store']);
    Route::put('/aircraft/{identifier}', [FlightAircraftController::class, 'update']);
    Route::delete('/aircraft/{identifier}', [FlightAircraftController::class, 'destroy']);

    // Fare Families Management
    Route::get('/fare-families/manage/list', [FlightFareFamilyController::class, 'manageIndex']);
    Route::post('/cabin-classes', [FlightCabinClassController::class, 'store']);
    Route::put('/cabin-classes/{id}', [FlightCabinClassController::class, 'update']);
    Route::delete('/cabin-classes/{id}', [FlightCabinClassController::class, 'destroy']);
    Route::post('/fare-families', [FlightFareFamilyController::class, 'store']);
    Route::put('/fare-families/{identifier}', [FlightFareFamilyController::class, 'update']);
    Route::delete('/fare-families/{identifier}', [FlightFareFamilyController::class, 'destroy']);

    // Tenant Flight Routes CRUD
    Route::get('/routes', [FlightRouteController::class, 'index']);
    Route::post('/routes', [FlightRouteController::class, 'store']);
    Route::get('/routes/{id}', [FlightRouteController::class, 'show']);
    Route::put('/routes/{id}', [FlightRouteController::class, 'update']);
    Route::delete('/routes/{id}', [FlightRouteController::class, 'destroy']);
    // Choose which paid bookings a route's PNR covers; the rest can be sold out.
    Route::get('/routes/{id}/pnr-pending-bookings', [FlightRouteController::class, 'pnrPendingBookings'])->whereNumber('id');
    Route::post('/routes/{id}/allocate-pnr', [FlightRouteController::class, 'allocatePnr'])->whereNumber('id');

    // Tenant Flight Schedules CRUD
    Route::get('/schedules', [FlightScheduleController::class, 'index']);
    Route::post('/schedules', [FlightScheduleController::class, 'store']);
    Route::get('/schedules/{id}', [FlightScheduleController::class, 'show']);
    Route::put('/schedules/{id}', [FlightScheduleController::class, 'update']);
    Route::delete('/schedules/{id}', [FlightScheduleController::class, 'destroy']);

    // Tenant Flight Inventory CRUD & Availability
    Route::get('/inventories/availability', [FlightInventoryController::class, 'availability']);
    Route::get('/inventories', [FlightInventoryController::class, 'index']);
    Route::post('/inventories', [FlightInventoryController::class, 'store']);
    Route::get('/inventories/{identifier}', [FlightInventoryController::class, 'show']);
    Route::put('/inventories/{identifier}', [FlightInventoryController::class, 'update']);
    Route::delete('/inventories/{identifier}', [FlightInventoryController::class, 'destroy']);

    // Tenant Flight Fares, Dynamic Pricing Pipeline, Availability, Best Fares Engine & Rules
    Route::post('/fares/calculate-price', [FlightFareController::class, 'calculatePrice']);
    Route::get('/fares/availability', [FlightFareController::class, 'availability']);
    Route::get('/fares/best-fares', [FlightFareController::class, 'bestFares']);
    Route::get('/fares', [FlightFareController::class, 'index']);
    Route::post('/fares', [FlightFareController::class, 'store']);
    Route::get('/fares/{id}', [FlightFareController::class, 'show']);
    Route::put('/fares/{id}', [FlightFareController::class, 'update']);
    Route::delete('/fares/{id}', [FlightFareController::class, 'destroy']);
    Route::get('/fares/{id}/rules', [FlightFareController::class, 'rules']);
    Route::put('/fares/{id}/rules', [FlightFareController::class, 'rules']);

    // â”€â”€ Phase 4: Inventory Allocation â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€


    // â”€â”€ Phase 4: Inventory Ledger â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€
    Route::get('/inventory-ledger/balances', [FlightInventoryLedgerController::class, 'balances']);
    Route::get('/inventory-ledger/tenant-view', [FlightInventoryLedgerController::class, 'tenantView']);
    Route::get('/inventory-ledger/{inventoryId}/transactions', [FlightInventoryLedgerController::class, 'transactions']);
    Route::get('/inventory-ledger/{inventoryId}/summary', [FlightInventoryLedgerController::class, 'summary']);

    // â”€â”€ Phase 5: Supplier Integration Abstraction â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€
    Route::get('/suppliers', [FlightSupplierController::class, 'index']);
    Route::post('/suppliers', [FlightSupplierController::class, 'store']);
    Route::get('/suppliers/{id}', [FlightSupplierController::class, 'show']);
    Route::put('/suppliers/{id}', [FlightSupplierController::class, 'update']);
    Route::post('/suppliers/{id}/credentials', [FlightSupplierController::class, 'updateCredentials']);
    Route::post('/suppliers/{id}/health-check', [FlightSupplierController::class, 'healthCheck']);
    Route::get('/suppliers/{id}/mappings', [FlightSupplierController::class, 'mappings']);
    Route::post('/suppliers/{id}/mappings', [FlightSupplierController::class, 'storeMapping']);

    // â”€â”€ Phase 7: Commission Engine + Commission Rules â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€
    Route::middleware(['tenant.feature:flight_commission', EnsureFlightAgencyAdmin::class])->group(function () {
    Route::get('/commission-rules',[FlightCommissionRuleController::class, 'index']);
    Route::post('/commission-rules', [FlightCommissionRuleController::class, 'store']);
    Route::get('/commission-rules/{id}', [FlightCommissionRuleController::class, 'show']);
    Route::put('/commission-rules/{id}', [FlightCommissionRuleController::class, 'update']);
    Route::delete('/commission-rules/{id}', [FlightCommissionRuleController::class, 'destroy']);
    Route::post('/commission/calculate', [FlightCommissionRuleController::class, 'calculate']);
    Route::get('/commission/logs', [FlightCommissionRuleController::class, 'logs']);
    });

    // Sales reports and customers (agency administrators; the Super Admin per chosen tenant).
    Route::middleware(EnsureFlightAgencyAdmin::class)->group(function () {
        Route::get('/customers', [FlightCustomerAdminController::class, 'index'])->middleware('throttle:60,1');
        Route::get('/customers/export', [FlightCustomerAdminController::class, 'export'])->middleware('throttle:20,1');
        Route::get('/customers/{key}', [FlightCustomerAdminController::class, 'show'])->middleware('throttle:60,1');
        Route::get('/reports', [FlightReportController::class, 'index'])->middleware('throttle:60,1');
        Route::get('/reports/profit', [FlightReportController::class, 'profit'])->middleware('throttle:60,1');
        Route::get('/reports/export/{section}', [FlightReportController::class, 'export'])
            ->whereIn('section', ['daily', 'channels', 'tax', 'agents', 'routes', 'refunds', 'profit'])
            ->middleware('throttle:30,1');
    });

    // â”€â”€ Phase 8: B2B Distributor + Agent Network â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€
    Route::middleware('tenant.feature:flight_b2b_network')->group(function () {
    Route::get('/b2b/hierarchy', [FlightB2BController::class, 'hierarchy']);

    // Tenant Admin: Distributors
    Route::get('/b2b/distributors', [FlightB2BController::class, 'indexDistributors']);
    Route::post('/b2b/distributors', [FlightB2BController::class, 'storeDistributor']);
    Route::get('/b2b/distributors/{id}', [FlightB2BController::class, 'showDistributor']);
    Route::put('/b2b/distributors/{id}', [FlightB2BController::class, 'updateDistributor']);
    Route::post('/b2b/distributors/{id}/suspend', [FlightB2BController::class, 'suspendDistributor']);
    Route::post('/b2b/distributors/{id}/activate', [FlightB2BController::class, 'activateDistributor']);
    Route::post('/b2b/distributors/{id}/credit-limit', [FlightB2BController::class, 'adjustCreditLimit']);

    // Distributor: Agents, Wallet & Inventory
    Route::get('/b2b/distributor/{distributorId}/agents', [FlightB2BController::class, 'indexAgents'])->whereNumber('distributorId');
    Route::post('/b2b/distributor/{distributorId}/agents', [FlightB2BController::class, 'storeAgent'])->whereNumber('distributorId');
    Route::get('/b2b/distributor/{id}/wallet', [FlightB2BController::class, 'distributorWallet']);
    Route::get('/b2b/distributor/{id}/inventory', [FlightB2BController::class, 'distributorInventory']);

    // B2B partners directly under the agency (no distributor)
    Route::get('/b2b/agents', [FlightB2BController::class, 'indexTenantAgents']);
    Route::post('/b2b/agents', [FlightB2BController::class, 'storeTenantAgent']);
    Route::put('/b2b/agents/{id}', [FlightB2BController::class, 'updateTenantAgent'])->whereNumber('id');
    Route::post('/b2b/agents/{id}/credit-limit', [FlightB2BController::class, 'adjustAgentCreditLimit'])->whereNumber('id');

    // Agent: Status, Profile, Wallet & Inventory
    Route::post('/b2b/agents/{id}/suspend', [FlightB2BController::class, 'suspendAgent']);
    Route::post('/b2b/agents/{id}/activate', [FlightB2BController::class, 'activateAgent']);
    Route::get('/b2b/agents/{id}/profile', [FlightB2BController::class, 'agentProfile']);
    Route::get('/b2b/agents/{id}/wallet', [FlightB2BController::class, 'agentProfile']);
    Route::get('/b2b/agents/{id}/inventory', [FlightB2BController::class, 'agentInventory']);

    // â”€â”€ Phase 20: B2B Booking Workspace â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€
    Route::get('/b2b/workspace', [FlightB2BController::class, 'workspace']);
    // The agent's e-ticket switches (which sections to leave off their tickets).
    Route::put('/b2b/ticket-preferences', [FlightB2BController::class, 'b2bTicketPreferences']);
    Route::middleware('tenant.feature:flight_wallet')->group(function () {
        Route::get('/b2b/wallet/top-ups/options', [FlightWalletTopUpController::class, 'options']);
        // "I've paid by bank transfer / UPI": tells the agency to credit the wallet.
        Route::post('/b2b/wallet/top-ups/offline-notice', [FlightWalletTopUpController::class, 'offlineNotice'])->middleware('throttle:5,1');
        Route::post('/b2b/wallet/top-ups', [FlightWalletTopUpController::class, 'start'])->middleware('throttle:10,1');
        Route::post('/b2b/wallet/top-ups/{uuid}/verify', [FlightWalletTopUpController::class, 'verify'])->whereUuid('uuid')->middleware('throttle:20,1');
        Route::get('/b2b/wallet/top-ups/{uuid}/status', [FlightWalletTopUpController::class, 'status'])->whereUuid('uuid')->middleware('throttle:30,1');
    });
    Route::get('/b2b/bookings', [FlightB2BController::class, 'b2bBookings']);
    Route::post('/b2b/bookings', [FlightB2BController::class, 'b2bCreateBooking']);
    Route::post('/b2b/trips', [FlightB2BController::class, 'b2bCreateTripBooking']);
    Route::get('/b2b/inventory', [FlightB2BController::class, 'b2bInventory']);
    // The partner's own wallet statement (and CSV export): their wallet only.
    Route::get('/b2b/wallet/statement', [FlightB2BController::class, 'b2bWalletStatement'])->middleware('throttle:60,1');
    Route::post('/b2b/bookings/{identifier}/pay-wallet', [FlightB2BController::class, 'b2bPayWallet']);
    // What cancelling would cost / refund, shown to the agent before they confirm.
    Route::get('/b2b/bookings/{identifier}/cancellation-quote', [FlightB2BController::class, 'b2bCancellationQuote']);
    Route::post('/b2b/bookings/{identifier}/cancel', [FlightB2BController::class, 'b2bCancelBooking']);
    });

    // â”€â”€ Phase 9: Wallet + Double-Entry Ledger + Credit â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€
    // Agents pay bookings through /b2b/bookings/{ref}/pay-wallet; moving money
    // in or out of wallets directly is for agency admins only.
    Route::middleware(['tenant.feature:flight_wallet', EnsureFlightAgencyAdmin::class])->group(function () {
    Route::get('/wallets/workspace',[FlightWalletController::class, 'workspace']);
    Route::get('/wallets/tenant', [FlightWalletController::class, 'tenantWallet']);
    Route::get('/wallets/ledger/consistency', [FlightWalletController::class, 'verifyLedger']);
    Route::get('/wallets/transactions', [FlightWalletController::class, 'transactions']);
    Route::post('/wallets/transfer', [FlightWalletController::class, 'transfer']);

    Route::get('/wallets', [FlightWalletController::class, 'index']);
    Route::get('/wallets/{id}', [FlightWalletController::class, 'show']);
    Route::post('/wallets/{id}/recharge', [FlightWalletController::class, 'recharge']);
    Route::post('/wallets/{id}/debit', [FlightWalletController::class, 'debit']);
    Route::post('/wallets/{id}/credit', [FlightWalletController::class, 'credit']);
    Route::post('/wallets/{id}/booking-deduction', [FlightWalletController::class, 'bookingDeduction']);
    Route::post('/wallets/{id}/refund', [FlightWalletController::class, 'refund']);
    Route::post('/wallets/{id}/commission', [FlightWalletController::class, 'commission']);
    Route::post('/wallets/{id}/adjustment', [FlightWalletController::class, 'adjustment']);
    Route::post('/wallets/{id}/credit-limit', [FlightWalletController::class, 'adjustCreditLimit']);
    Route::get('/wallets/{id}/transactions', [FlightWalletController::class, 'transactions']);
    Route::get('/wallets/{id}/ledger', [FlightWalletController::class, 'ledgerEntries']);
    });

    // â”€â”€ Phase 10: Subscription + Quotas + Overage â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€
    Route::get('/subscriptions/workspace', [FlightSubscriptionController::class, 'workspace']);
    Route::get('/subscriptions/plans', [FlightSubscriptionController::class, 'plans']);
    Route::get('/subscriptions/current', [FlightSubscriptionController::class, 'current']);
    Route::post('/subscriptions/subscribe', [FlightSubscriptionController::class, 'subscribe']);
    Route::post('/subscriptions/upgrade', [FlightSubscriptionController::class, 'upgrade']);
    Route::post('/subscriptions/downgrade', [FlightSubscriptionController::class, 'downgrade']);
    Route::post('/subscriptions/renew', [FlightSubscriptionController::class, 'renew']);
    Route::post('/subscriptions/cancel', [FlightSubscriptionController::class, 'cancel']);
    Route::get('/subscriptions/quotas', [FlightSubscriptionController::class, 'quotas']);
    Route::post('/subscriptions/quotas/{metric}/consume', [FlightSubscriptionController::class, 'consume']);
    Route::get('/subscriptions/overages', [FlightSubscriptionController::class, 'overages']);

    // â”€â”€ Phase 12: Holds Management (Tenant/Admin) â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€
    Route::get('/holds', [FlightHoldController::class, 'indexHolds']);

    // â”€â”€ Phase 13: Bookings Management (Tenant/Admin) â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€
    Route::get('/bookings', [FlightBookingController::class, 'listBookings']);
    Route::put('/bookings/{identifier}/pnr', [FlightBookingController::class, 'assignPnr']);
    Route::post('/bookings/{identifier}/sold-out', [FlightBookingController::class, 'markSoldOut']);

    // â”€â”€ Phase 15: B2B Wallet Payment â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€
    Route::post('/bookings/{identifier}/pay-wallet', [FlightPaymentController::class, 'payWithWallet']);

    // â”€â”€ Phase 18: Commission Settlement + 4-Way Reconciliation + Audit Reports â”€
    Route::middleware('tenant.feature:flight_commission')->group(function () {
    Route::get('/settlements/workspace', [FlightSettlementController::class, 'workspace']);
    Route::get('/settlements/batches', [FlightSettlementController::class, 'indexBatches']);
    Route::post('/settlements/batches', [FlightSettlementController::class, 'createBatch']);
    Route::get('/settlements/batches/{id}', [FlightSettlementController::class, 'showBatch']);
    Route::post('/settlements/batches/{id}/process', [FlightSettlementController::class, 'processBatch']);
    Route::post('/settlements/batches/{id}/retry', [FlightSettlementController::class, 'retryBatch']);
    Route::post('/settlements/batches/{id}/reconcile', [FlightSettlementController::class, 'reconcileBatch']);
    Route::post('/settlements/batches/{id}/audit-report', [FlightSettlementController::class, 'generateAuditReport']);
    Route::get('/settlements/mismatches', [FlightSettlementController::class, 'indexMismatches']);
    Route::post('/settlements/mismatches/{id}/resolve', [FlightSettlementController::class, 'resolveMismatch']);
    Route::get('/settlements/audit-reports', [FlightSettlementController::class, 'indexAuditReports']);
    Route::get('/settlements/audit-reports/{id}', [FlightSettlementController::class, 'showAuditReport']);
    });

    // â”€â”€ Phase 21: Notifications Delivery & Webhooks Oversight â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€
    Route::get('/notifications', [FlightNotificationController::class, 'indexNotifications']);
    Route::get('/notifications/{identifier}', [FlightNotificationController::class, 'showNotification']);
    Route::post('/notifications/{identifier}/retry', [FlightNotificationController::class, 'retryNotification']);
    Route::get('/webhooks/{identifier}', [FlightWebhookController::class, 'showWebhook']);
});

// Root-level webhook endpoint matching POST /api/v1/webhooks/{provider}
Route::post('/webhooks/{provider}', [FlightWebhookController::class, 'handleWebhook'])
    ->withoutMiddleware(['auth', EnsureAuthenticatedTenant::class]);


