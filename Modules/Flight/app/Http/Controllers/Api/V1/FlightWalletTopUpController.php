<?php

namespace Modules\Flight\Http\Controllers\Api\V1;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\Core\Http\Controllers\Controller;
use Modules\Flight\Models\FlightAgent;
use Modules\Flight\Models\FlightB2BWallet;
use Modules\Flight\Services\Wallet\FlightWalletLedgerService;
use Modules\Flight\Services\Payment\FlightPaymentService;
use Modules\Flight\Services\Payment\FlightDirectUpiGateway;
use Modules\Flight\Services\Payment\FlightPaymentGatewayAdapter;
use Modules\Support\ApiResponse;

class FlightWalletTopUpController extends Controller
{
    public function __construct(
        private readonly FlightWalletLedgerService $wallets,
        private readonly FlightPaymentService $payments,
        private readonly FlightDirectUpiGateway $directUpi,
        private readonly FlightPaymentGatewayAdapter $gateway,
    ) {}

    public function options(Request $request): JsonResponse
    {
        $agent = $this->agent($request);
        return ApiResponse::success(['gateway' => $this->payments->preferredOnlineGateway((int) $agent->tenant_id)]);
    }

    public function start(Request $request): JsonResponse
    {
        $agent = $this->agent($request);
        $data = $request->validate(['amount' => ['required', 'numeric', 'min:100', 'max:100000']]);
        $wallet = $this->wallets->getOrCreateAgentWallet($agent);
        abort_unless($wallet->is_active, 403, 'This wallet is not active. Contact your agency.');
        abort_unless($wallet->currency === 'INR', 422, 'Online wallet top-up is currently available in INR only.');

        $gateway = $this->payments->preferredOnlineGateway((int) $agent->tenant_id);
        abort_unless($gateway, 503, 'Your agency has not configured an online payment gateway.');
        $uuid = (string) Str::uuid();
        $amount = round((float) $data['amount'], 2);
        if ($gateway === 'direct_upi') {
            $order = $this->directUpi->createWalletTopUpOrder((int) $agent->tenant_id, $uuid, $amount, (int) $agent->id);
            DB::table('flight_wallet_top_up_sessions')->insert([
                'uuid' => $uuid, 'tenant_id' => $agent->tenant_id, 'agent_id' => $agent->id,
                'wallet_id' => $wallet->id, 'user_id' => $request->user()->id, 'amount' => $amount,
                'currency' => 'INR', 'gateway' => 'direct_upi', 'gateway_order_id' => $order['gateway_order_id'],
                'status' => 'awaiting_payment', 'created_at' => now(), 'updated_at' => now(),
            ]);
            return ApiResponse::success(['uuid' => $uuid, 'gateway' => 'direct_upi', 'gateway_order_id' => $order['gateway_order_id'],
                'amount' => $amount, 'currency' => 'INR', 'qr_data' => $order['qr_data'], 'intent_url' => $order['intent_url'], 'expires_at' => $order['expires_at']]);
        }

        // The agency's own Razorpay account receives the top-up, never the platform's.
        $account = $this->gateway->razorpayAccount((int) $agent->tenant_id);
        abort_unless($account, 503, 'Online wallet payment is not configured.');
        $response = $this->gateway->razorpayClient((int) $agent->tenant_id, 20)
            ->asJson()
            ->post('/orders', [
                'amount' => (int) round($amount * 100), 'currency' => 'INR',
                'receipt' => 'FW-' . substr(str_replace('-', '', $uuid), 0, 30),
                'payment_capture' => 1,
                'notes' => [
                    'purpose' => 'flight_b2b_wallet_top_up', 'top_up_uuid' => $uuid,
                    'tenant_id' => (string) $agent->tenant_id, 'agent_id' => (string) $agent->id,
                    'wallet_id' => (string) $wallet->id,
                ],
            ]);
        abort_unless($response->successful() && filled($response->json('id')), 502, 'The payment gateway could not start this wallet payment.');

        DB::table('flight_wallet_top_up_sessions')->insert([
            'uuid' => $uuid, 'tenant_id' => $agent->tenant_id, 'agent_id' => $agent->id,
            'wallet_id' => $wallet->id, 'user_id' => $request->user()->id, 'amount' => $amount,
            'currency' => 'INR', 'gateway' => 'razorpay', 'gateway_order_id' => $response->json('id'), 'status' => 'awaiting_payment',
            'created_at' => now(), 'updated_at' => now(),
        ]);

        return ApiResponse::success([
            'uuid' => $uuid, 'gateway' => 'razorpay', 'key_id' => $account['key_id'], 'account_id' => $account['account_id'], 'razorpay_order_id' => $response->json('id'),
            'amount' => (int) round($amount * 100), 'currency' => 'INR',
        ]);
    }

    public function verify(Request $request, string $uuid): JsonResponse
    {
        $agent = $this->agent($request);
        $data = $request->validate([
            'razorpay_order_id' => ['required', 'string', 'max:191'],
            'razorpay_payment_id' => ['required', 'string', 'max:191'],
            'razorpay_signature' => ['required', 'string', 'max:500'],
        ]);
        $session = DB::table('flight_wallet_top_up_sessions')->where('uuid', $uuid)
            ->where('tenant_id', $agent->tenant_id)->where('agent_id', $agent->id)->first();
        abort_unless($session, 404, 'Wallet top-up was not found.');
        abort_unless($session->gateway === 'razorpay', 422, 'This payment must be confirmed through its configured gateway.');
        abort_unless(hash_equals((string) $session->gateway_order_id, $data['razorpay_order_id']), 422, 'Payment order mismatch.');

        // Signed and checked with the agency's own Razorpay account.
        $account = $this->gateway->razorpayAccount((int) $agent->tenant_id);
        abort_unless($account, 503, 'Online wallet payment is not configured.');
        $signature = hash_hmac('sha256', $data['razorpay_order_id'] . '|' . $data['razorpay_payment_id'], (string) $account['key_secret']);
        abort_unless(hash_equals($signature, strtolower($data['razorpay_signature'])), 422, 'Payment signature verification failed.');
        $response = $this->gateway->razorpayClient((int) $agent->tenant_id, 20)
            ->get('/payments/' . rawurlencode($data['razorpay_payment_id']));
        $payment = $response->json();
        abort_unless($response->successful() && ($payment['status'] ?? null) === 'captured', 422, 'The gateway has not confirmed this payment.');
        abort_unless(($payment['order_id'] ?? null) === $session->gateway_order_id
            && (int) ($payment['amount'] ?? 0) === (int) round((float) $session->amount * 100)
            && strtoupper((string) ($payment['currency'] ?? '')) === $session->currency, 422, 'Verified payment details do not match this wallet request.');

        $this->credit($session->uuid, $data['razorpay_payment_id'], 'Razorpay');
        return ApiResponse::success(['wallet' => FlightB2BWallet::find($session->wallet_id)?->append('available_credit')], 'Payment verified and wallet credited.');
    }

    public function status(Request $request, string $uuid): JsonResponse
    {
        $agent = $this->agent($request);
        $session = DB::table('flight_wallet_top_up_sessions')->where('uuid', $uuid)
            ->where('tenant_id', $agent->tenant_id)->where('agent_id', $agent->id)->first();
        abort_unless($session, 404, 'Wallet top-up was not found.');
        if ($session->gateway === 'direct_upi' && $session->status === 'awaiting_payment') {
            $this->syncDirectUpiTopUp($uuid);
            $session = DB::table('flight_wallet_top_up_sessions')->where('uuid', $uuid)->first();
        }
        return ApiResponse::success(['status' => $session->status, 'wallet' => $session->status === 'completed'
            ? FlightB2BWallet::find($session->wallet_id)?->append('available_credit') : null]);
    }

    public function syncDirectUpiTopUp(string $uuid): void
    {
        $session = DB::table('flight_wallet_top_up_sessions')->where('uuid', $uuid)->first();
        if (! $session || $session->gateway !== 'direct_upi' || $session->status === 'completed') return;
        $remote = $this->directUpi->fetchWalletTopUp((int) $session->tenant_id, (string) $session->gateway_order_id);
        if (! $remote || strtoupper((string) ($remote['status'] ?? '')) !== 'PAID'
            || (string) ($remote['id'] ?? '') !== (string) $session->gateway_order_id
            || (string) ($remote['merchant_order_id'] ?? '') !== 'B2B-WALLET-'.$session->uuid
            || number_format((float) ($remote['amount'] ?? 0), 2, '.', '') !== number_format((float) $session->amount, 2, '.', '')
            || strtoupper((string) ($remote['currency'] ?? '')) !== $session->currency) return;
        $this->credit($uuid, (string) $remote['id'], 'Direct UPI');
    }

    public function processGatewayWebhook(array $entity): void
    {
        if (($entity['status'] ?? null) !== 'captured' || data_get($entity, 'notes.purpose') !== 'flight_b2b_wallet_top_up') return;
        $uuid = (string) data_get($entity, 'notes.top_up_uuid');
        $session = DB::table('flight_wallet_top_up_sessions')->where('uuid', $uuid)->first();
        if (! $session || $session->gateway !== 'razorpay' || $session->status === 'completed') return;
        abort_unless((string) data_get($entity, 'notes.tenant_id') === (string) $session->tenant_id
            && (string) data_get($entity, 'notes.agent_id') === (string) $session->agent_id
            && (string) data_get($entity, 'notes.wallet_id') === (string) $session->wallet_id
            && ($entity['order_id'] ?? null) === $session->gateway_order_id
            && (int) ($entity['amount'] ?? 0) === (int) round((float) $session->amount * 100)
            && strtoupper((string) ($entity['currency'] ?? '')) === $session->currency, 422, 'Wallet webhook payment mismatch.');
        $this->credit($uuid, (string) ($entity['id'] ?? ''), 'Razorpay webhook');
    }

    private function agent(Request $request): FlightAgent
    {
        $user = $request->user();
        abort_unless($user && $user->tenant_id, 403, 'A signed-in B2B agent is required.');
        $agent = FlightAgent::where('tenant_id', $user->tenant_id)->where('user_id', $user->id)->firstOrFail();
        abort_unless($agent->isOperational(), 403, 'This B2B account is suspended. Contact your agency.');
        return $agent;
    }

    private function credit(string $uuid, string $paymentId, string $actor): void
    {
        DB::transaction(function () use ($uuid, $paymentId, $actor) {
            $session = DB::table('flight_wallet_top_up_sessions')->where('uuid', $uuid)->lockForUpdate()->first();
            abort_unless($session, 404, 'Wallet top-up was not found.');
            if ($session->status === 'completed') {
                abort_unless($session->gateway_payment_id === $paymentId, 409, 'Wallet top-up was already completed with another payment.');
                return;
            }
            abort_unless($session->status === 'awaiting_payment', 409, 'This wallet top-up is no longer payable.');
            $transaction = $this->wallets->recharge(
                wallet: (int) $session->wallet_id, amount: (float) $session->amount,
                reference: 'FLIGHT-TOPUP-' . $session->uuid, actor: $actor,
                description: 'Verified online B2B wallet top-up',
                metadata: ['top_up_uuid' => $session->uuid, 'gateway' => $session->gateway, 'gateway_order_id' => $session->gateway_order_id, 'gateway_payment_id' => $paymentId],
            );
            DB::table('flight_wallet_top_up_sessions')->where('id', $session->id)->update([
                'status' => 'completed', 'gateway_payment_id' => $paymentId,
                'wallet_transaction_id' => $transaction->id, 'updated_at' => now(),
            ]);
        });
    }
}
