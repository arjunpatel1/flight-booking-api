<?php

namespace Modules\Flight\Services\Customer;

use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Modules\Flight\Enums\BookingStatus;
use Modules\Flight\Enums\PaymentStatus;
use Modules\Flight\Models\FlightBooking;
use Modules\Flight\Models\FlightCustomer;

/**
 * An agency's customers: everyone who booked with it. A customer account is
 * shared by every agency on the platform, so an agency only ever sees the
 * people who booked with it, and only those bookings.
 *
 * Signed-in customers are grouped by account; guests by their mobile number,
 * or their email when they gave no number.
 */
class FlightCustomerDirectoryService
{
    /** @return array{data: array, total: int, current_page: int, last_page: int, per_page: int} */
    public function list(?int $tenantId, ?string $search = null, int $page = 1, int $perPage = 20): array
    {
        $rows = $this->customers($tenantId);

        $needle = Str::lower(trim((string) $search));
        if ($needle !== '') {
            $digits = preg_replace('/\D+/', '', $needle);
            $rows = $rows->filter(fn (array $row) => str_contains(Str::lower((string) $row['name']), $needle)
                || str_contains(Str::lower((string) $row['email']), $needle)
                || ($digits !== '' && str_contains((string) preg_replace('/\D+/', '', (string) $row['phone']), $digits))
                || ($row['frequent_flyer_number'] && str_contains(Str::lower($row['frequent_flyer_number']), $needle)));
        }

        $rows = $rows->sortByDesc('last_booking_at')->values();
        $perPage = max(1, min(100, $perPage));
        $lastPage = max(1, (int) ceil($rows->count() / $perPage));
        $page = max(1, min($page, $lastPage));

        return [
            'data'         => $rows->forPage($page, $perPage)->values()->all(),
            'total'        => $rows->count(),
            'current_page' => $page,
            'last_page'    => $lastPage,
            'per_page'     => $perPage,
        ];
    }

    /** Every customer row, for the CSV export. */
    public function all(?int $tenantId): Collection
    {
        return $this->customers($tenantId)->sortByDesc('last_booking_at')->values();
    }

    /** One customer's profile and their bookings with this agency, or null. */
    public function show(?int $tenantId, string $key): ?array
    {
        $groups = $this->bookingGroups($tenantId);
        $bookings = $groups->get($key);
        if (! $bookings) {
            return null;
        }

        return [
            'customer' => $this->row($key, $bookings),
            'bookings' => $bookings->sortByDesc('created_at')->map(fn (FlightBooking $b) => [
                'booking_reference' => $b->booking_reference,
                'pnr'               => $b->pnr,
                'route'             => $this->route($b),
                'travel_date'       => data_get($b->itinerary, 'departure_date') ?: data_get($b->itinerary, 'departure.date'),
                'passengers'        => (int) $b->pax_count_adult + (int) $b->pax_count_child + (int) $b->pax_count_infant,
                'booking_status'    => $b->booking_status?->value,
                'payment_status'    => $b->payment_status?->value,
                'total_amount'      => round((float) $b->total_amount, 2),
                'refunded_amount'   => round((float) $b->refunded_amount, 2),
                'channel'           => (int) data_get($b->meta, 'agent_id', 0) > 0 ? 'B2B' : 'B2C',
                'booked_on'         => $b->created_at?->toDateString(),
            ])->values()->all(),
        ];
    }

    // ── internals ───────────────────────────────────────────────────────────

    private function customers(?int $tenantId): Collection
    {
        return $this->bookingGroups($tenantId)->map(fn (Collection $bookings, string $key) => $this->row($key, $bookings))->values();
    }

    /** This agency's bookings, grouped by who made them. */
    private function bookingGroups(?int $tenantId): Collection
    {
        return FlightBooking::query()
            ->when($tenantId, fn ($q) => $q->where('tenant_id', $tenantId))
            ->latest('id')
            ->limit(20000)
            ->get([
                'id', 'booking_reference', 'pnr', 'flight_customer_id', 'contact_name', 'contact_email', 'contact_phone',
                'booking_status', 'payment_status', 'total_amount', 'refunded_amount', 'currency', 'itinerary', 'meta',
                'pax_count_adult', 'pax_count_child', 'pax_count_infant', 'created_at',
            ])
            ->groupBy(fn (FlightBooking $b) => $this->keyFor($b))
            ->reject(fn ($rows, $key) => $key === '')
            ->pipe(fn (Collection $groups) => $this->mergeIntoAccounts($groups));
    }

    /**
     * The same person booked as a guest (or by an agent) with the mobile number
     * or email of their account: show them once, under the account. Numbers
     * are compared on their last 10 digits, so 916301659583 and 6301659583 match.
     */
    private function mergeIntoAccounts(Collection $groups): Collection
    {
        $accountIds = $groups->keys()
            ->filter(fn ($key) => str_starts_with((string) $key, 'account-'))
            ->map(fn ($key) => (int) substr((string) $key, 8))
            ->all();
        if ($accountIds === []) {
            return $groups;
        }

        $owners = [];
        foreach (FlightCustomer::query()->whereIn('id', $accountIds)->get(['id', 'phone', 'email']) as $account) {
            $phone = substr((string) preg_replace('/\D+/', '', (string) $account->phone), -10);
            if (strlen($phone) === 10) {
                $owners['phone-' . $phone] ??= 'account-' . $account->id;
            }
            $email = Str::lower(trim((string) $account->email));
            if ($email !== '') {
                $owners['email-' . md5($email)] ??= 'account-' . $account->id;
            }
        }

        foreach ($owners as $guestKey => $accountKey) {
            if ($groups->has($guestKey) && $groups->has($accountKey)) {
                $groups->put($accountKey, $groups->get($accountKey)->concat($groups->get($guestKey)));
                $groups->forget($guestKey);
            }
        }

        return $groups;
    }

    private function keyFor(FlightBooking $booking): string
    {
        if ($booking->flight_customer_id) {
            return 'account-' . $booking->flight_customer_id;
        }
        $phone = substr((string) preg_replace('/\D+/', '', (string) $booking->contact_phone), -10);
        if (strlen($phone) === 10) {
            return 'phone-' . $phone;
        }
        $email = Str::lower(trim((string) $booking->contact_email));

        return $email !== '' ? 'email-' . md5($email) : '';
    }

    private function row(string $key, Collection $bookings): array
    {
        $latest = $bookings->sortByDesc('created_at')->first();
        $account = str_starts_with($key, 'account-')
            ? FlightCustomer::query()->find((int) substr($key, 8))
            : null;
        $paid = $bookings->filter(fn ($b) => in_array($b->payment_status, [PaymentStatus::PAID, PaymentStatus::REFUNDED], true));

        return [
            'key'                   => $key,
            // Booked only through partner agents: the agent's traveller, not a site guest.
            'type'                  => $account ? 'account' : ($bookings->every(fn ($b) => (int) data_get($b->meta, 'agent_id', 0) > 0) ? 'agent' : 'guest'),
            'name'                  => $account?->name ?: ($latest->contact_name ?: 'Traveller'),
            'email'                 => $account?->email ?: $latest->contact_email,
            'phone'                 => $account?->phone ?: $latest->contact_phone,
            'phone_verified'        => (bool) $account?->phone_verified_at,
            'frequent_flyer_number' => $account?->frequent_flyer_number,
            'account_active'        => $account ? (bool) $account->is_active : null,
            'bookings'              => $bookings->count(),
            'paid_bookings'         => $paid->count(),
            'cancelled'             => $bookings->where('booking_status', BookingStatus::CANCELLED)->count(),
            'total_spent'           => round((float) $paid->sum('total_amount') - (float) $paid->sum('refunded_amount'), 2),
            'currency'              => $latest->currency ?: 'INR',
            'first_booking_at'      => $bookings->min('created_at')?->toDateString(),
            'last_booking_at'       => $latest->created_at?->toIso8601String(),
        ];
    }

    private function route(FlightBooking $booking): string
    {
        $code = fn ($point) => is_array($point) ? ($point['code'] ?? null) : $point;
        $from = $code(data_get($booking->itinerary, 'origin'));
        $to = $code(data_get($booking->itinerary, 'destination'));

        return $from && $to ? strtoupper("{$from} → {$to}") : '—';
    }
}
