<?php

namespace Tests\Unit\Flight;

use Modules\Flight\Models\FlightBooking;
use Modules\Flight\Services\Servicing\FlightRefundPolicyService;
use Tests\TestCase;

class FlightRefundPolicyTextTest extends TestCase
{
    public function test_policy_text_follows_the_settings_not_old_notes(): void
    {
        $service = app(FlightRefundPolicyService::class);
        $policy = $service->normalize([
            'convenience_fee_refundable' => true,
            'refund_processing_days' => 5,
            'refund_taxes_on_no_show' => true,
            // The notes every agency started with, now contradicting the setting.
            'policy_notes' => 'Refunds are credited to the original payment method within 7 working days of cancellation. Statutory taxes and airport fees are always refunded. Convenience fees are non-refundable.',
        ]);

        $customer = $service->policyText($policy, new FlightBooking(['meta' => []]));
        $this->assertStringContainsString('original payment method within 5 working days', $customer);
        $this->assertStringContainsString('convenience fee is refunded', $customer);
        $this->assertStringNotContainsString('non-refundable', $customer);

        $agent = $service->policyText($policy, new FlightBooking(['meta' => ['agent_id' => 9]]));
        $this->assertStringContainsString("agent's wallet", $agent);
        $this->assertStringNotContainsString('original payment method', $agent);
    }
}
