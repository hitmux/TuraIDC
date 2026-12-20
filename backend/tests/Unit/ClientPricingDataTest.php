<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Support\ClientPricingData;
use PHPUnit\Framework\TestCase;

class ClientPricingDataTest extends TestCase
{
    public function test_client_prices_keep_public_fields_and_drop_nested_internal_fields(): void
    {
        $preview = ClientPricingData::renewal([
            'upstream_cycles_unavailable' => true,
            'cost_amount' => '9.00',
            'cycles' => [['amount' => '12.00', 'upstream_cost' => '9.00']],
            'selected_coupon' => ['name' => '续费优惠', 'details' => ['costRate' => '0.75', 'discount' => '1.00']],
        ]);

        $this->assertSame([
            'upstream_cycles_unavailable' => true,
            'selected_coupon' => ['name' => '续费优惠', 'details' => ['discount' => '1.00']],
            'cycles' => [['amount' => '12.00']],
        ], $preview);

        $this->assertSame([
            'specifications' => [['label' => 'CPU', 'price' => '2.00']],
            'quote' => ['amount' => '12.00'],
        ], ClientPricingData::serviceQuote([
            'specifications' => [['label' => 'CPU', 'price' => '2.00', 'providerKey' => 'fixture']],
            'quote' => ['amount' => '12.00', 'cost_amount' => '9.00'],
        ]));
    }
}
