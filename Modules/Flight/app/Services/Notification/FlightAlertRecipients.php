<?php

namespace Modules\Flight\Services\Notification;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Modules\Flight\Http\Middleware\RestrictB2BPartnerAccess;
use Modules\Flight\Models\FlightBooking;
use Modules\Saas\Models\Tenant;
use Modules\User\Models\User;

/**
 * Who gets which business email, so nobody gets mail meant for someone else:
 *  - the agency: its "booking alert emails" setting, never a B2B agent's address
 *    (agency alerts carry every agent's customers' names, emails and phones);
 *    if none is left, the agency's contact email, then its staff logins only;
 *  - an agent: only for bookings that agent made, in the agent's own agency.
 */
class FlightAlertRecipients
{
    /** @return list<string> lower-cased, valid, unique addresses for the agency itself. */
    public static function agency(?int $tenantId): array
    {
        if (! $tenantId) {
            return [];
        }
        $tenant = Tenant::query()->withoutGlobalScopes()->find($tenantId, ['id', 'settings', 'contact_email']);
        if (! $tenant) {
            return [];
        }

        $agentEmails = self::agentEmails($tenantId);
        $notAgent = function (array $emails) use ($agentEmails, $tenantId) {
            $kept = array_values(array_diff(self::clean($emails), $agentEmails));
            $dropped = array_values(array_intersect(self::clean($emails), $agentEmails));
            if ($dropped !== []) {
                Log::warning('Agency alert email skipped: it belongs to a B2B agent', ['tenant_id' => $tenantId, 'emails' => $dropped]);
            }

            return $kept;
        };

        $configured = $notAgent((array) data_get($tenant->settings, 'flight_booking.booking_alert_emails', []));
        if ($configured !== []) {
            return $configured;
        }

        $contact = $notAgent([$tenant->contact_email]);
        if ($contact !== []) {
            return $contact;
        }

        // Last resort: the agency's own staff, never a partner (agent) login.
        $staff = User::query()->withoutGlobalScopes()->where('tenant_id', $tenantId)->whereNotNull('email')->orderBy('id')->limit(50)->get()
            ->reject(fn (User $user) => RestrictB2BPartnerAccess::isPartner($user))
            ->pluck('email')
            ->all();

        return array_slice($notAgent($staff), 0, 10);
    }

    /**
     * The agent who made a B2B booking (from booking meta, in the booking's own
     * agency), or null for a customer's own booking.
     *
     * @return array{id:int, name:string, email:?string, phone:?string}|null
     */
    public static function bookingAgent(FlightBooking $booking): ?array
    {
        $agentId = (int) data_get($booking->meta, 'agent_id', 0);
        if ($agentId <= 0 || ! $booking->tenant_id) {
            return null;
        }
        $agent = DB::table('flight_agents')
            ->where('id', $agentId)
            ->where('tenant_id', $booking->tenant_id)
            ->whereNull('deleted_at')
            ->first(['id', 'name', 'agency_name', 'email', 'phone']);
        if (! $agent) {
            return null;
        }
        $email = self::clean([$agent->email])[0] ?? null;

        return [
            'id'    => (int) $agent->id,
            'name'  => (string) ($agent->agency_name ?: $agent->name),
            'email' => $email,
            'phone' => $agent->phone ? (string) $agent->phone : null,
        ];
    }

    /** True when the address is a B2B agent's (record or login) in this agency. */
    public static function isAgentEmail(int $tenantId, string $email): bool
    {
        return in_array(strtolower(trim($email)), self::agentEmails($tenantId), true);
    }

    /** @return list<string> every B2B agent address in the agency: agent records and their logins. */
    protected static function agentEmails(int $tenantId): array
    {
        $records = DB::table('flight_agents')->where('tenant_id', $tenantId)->whereNull('deleted_at')
            ->get(['email', 'user_id']);
        $logins = User::query()->withoutGlobalScopes()->where('tenant_id', $tenantId)
            ->whereIn('id', $records->pluck('user_id')->filter()->all())
            ->pluck('email')->all();
        // Logins with the Flight Agent role that aren't linked to a record yet.
        $roleLogins = User::query()->withoutGlobalScopes()->where('tenant_id', $tenantId)
            ->whereHas('roles', fn ($q) => $q->where('name', \Modules\User\Enums\DefaultRole::FlightAgent->value))
            ->get()
            ->filter(fn (User $user) => RestrictB2BPartnerAccess::isPartner($user))
            ->pluck('email')->all();

        return self::clean(array_merge($records->pluck('email')->all(), $logins, $roleLogins));
    }

    /** @return list<string> */
    protected static function clean(array $emails): array
    {
        return array_values(array_unique(array_filter(
            array_map(fn ($email) => strtolower(trim((string) $email)), $emails),
            fn (string $email) => filter_var($email, FILTER_VALIDATE_EMAIL) !== false,
        )));
    }
}
