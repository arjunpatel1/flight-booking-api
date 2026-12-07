<?php

namespace Modules\Flight\Console;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Modules\Flight\Services\Wallet\FlightWalletLedgerService;

/**
 * Read-only check that every B2B wallet's balance is explained by its ledger
 * (money in minus money out). Run it on the live server before go-live: a
 * wallet listed here had money put on its balance without a ledger entry,
 * usually a partner's starting balance from before opening balances were
 * recorded (B2B-008). It changes nothing; exit code 1 means mismatches.
 */
class AuditWalletBalances extends Command
{
    protected $signature = 'flight:audit-wallet-balances {--tenant= : Only this tenant id}';

    protected $description = 'List B2B wallets whose balance does not match their ledger (read-only)';

    public function handle(FlightWalletLedgerService $ledger): int
    {
        $tenantId = $this->option('tenant') !== null ? (int) $this->option('tenant') : null;
        $mismatches = $ledger->walletBalanceMismatches($tenantId);
        $checked = DB::table('flight_b2b_wallets')->when($tenantId !== null, fn ($query) => $query->where('tenant_id', $tenantId))->count();

        if ($mismatches === []) {
            $this->info("All {$checked} wallet(s) match their ledger.");

            return self::SUCCESS;
        }

        $agentNames = DB::table('flight_agents')->pluck('name', 'id');
        $distributorNames = DB::table('flight_distributors')->pluck('name', 'id');
        $tenantNames = DB::table('tenants')->pluck('name', 'id');

        $this->warn(count($mismatches) . " of {$checked} wallet(s) hold money their ledger does not explain:");
        $this->table(
            ['Wallet', 'Tenant', 'Owner', 'Balance', 'Ledger total', 'Unexplained'],
            array_map(fn (array $row) => [
                $row['wallet_id'],
                $tenantNames[$row['tenant_id']] ?? $row['tenant_id'],
                match (strtoupper($row['owner_type'])) {
                    'AGENT'       => 'Agent #' . $row['owner_id'] . ' ' . ($agentNames[$row['owner_id']] ?? ''),
                    'DISTRIBUTOR' => 'Distributor #' . $row['owner_id'] . ' ' . ($distributorNames[$row['owner_id']] ?? ''),
                    default       => $row['owner_type'] . ' #' . $row['owner_id'],
                },
                number_format($row['balance'], 2),
                number_format($row['ledger_total'], 2),
                number_format($row['unexplained'], 2),
            ], $mismatches),
        );
        $this->line('Nothing was changed. For each wallet, confirm whether the unexplained amount was real money');
        $this->line('(then record it as an opening balance) or test data (then reset or ignore it).');

        return self::FAILURE;
    }
}
