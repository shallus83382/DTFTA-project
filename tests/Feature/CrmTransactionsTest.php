<?php

namespace Tests\Feature;

use App\Models\BillingCharge;
use App\Models\Job;
use App\Models\Order;
use App\Models\Shop;
use App\Models\User;
use App\Services\SquareWalletService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CrmTransactionsTest extends TestCase
{
    use RefreshDatabase;

    public function test_transactions_page_shows_square_amount_received_without_billing_breakdown_columns(): void
    {
        $shop = Shop::create([
            'shop_domain' => 'transactions-test.myshopify.com',
            'status' => 'active',
        ]);
        $order = Order::create([
            'shop_id' => $shop->id,
            'shopify_order_id' => 'shopify-order-transaction-test',
            'order_number' => '1001',
            'status' => 'pending',
        ]);
        $job = Job::create([
            'shop_id' => $shop->id,
            'order_id' => $order->id,
            'job_type' => 'fulfillment',
            'status' => 'pending',
        ]);

        $charge = BillingCharge::create([
            'shop_id' => $shop->id,
            'order_id' => $order->id,
            'charge_type' => 'pre_fulfillment',
            'amount' => 28.00,
            'currency' => 'USD',
            'status' => 'accepted',
            'idempotency_key' => 'square-transaction-test',
            'meta' => [
                'payment_provider' => 'square',
                'square_payment_id' => 'SQUARE_PAYMENT_TEST',
                'breakdown' => [
                    'subtotal' => 20.00,
                    'print_areas' => 5.00,
                    'shipping' => 2.00,
                    'tax' => 1.00,
                ],
            ],
        ]);

        BillingCharge::create([
            'shop_id' => $shop->id,
            'charge_type' => 'pre_fulfillment',
            'amount' => 99.00,
            'currency' => 'USD',
            'status' => 'accepted',
            'idempotency_key' => 'non-square-transaction-test',
            'meta' => [
                'payment_provider' => 'shopify',
                'square_payment_id' => 'NON_SQUARE_PAYMENT_TEST',
            ],
        ]);

        BillingCharge::create([
            'shop_id' => $shop->id,
            'charge_type' => 'pre_fulfillment',
            'amount' => 15.00,
            'currency' => 'USD',
            'status' => 'failed',
            'idempotency_key' => 'failed-square-transaction-test',
            'meta' => [
                'payment_provider' => 'square',
                'square_payment_id' => 'FAILED_SQUARE_PAYMENT_TEST',
            ],
        ]);

        BillingCharge::create([
            'shop_id' => $shop->id,
            'charge_type' => 'pre_fulfillment',
            'amount' => 12.00,
            'currency' => 'USD',
            'status' => 'accepted',
            'idempotency_key' => 'another-square-transaction-test',
            'meta' => [
                'payment_provider' => 'square',
                'square_payment_id' => 'OTHER_PAYMENT_REFERENCE',
            ],
        ]);

        config([
            'services.square.access_token' => 'test-square-token',
            'services.square.location_id' => 'test-square-location',
            'services.square.environment' => 'production',
        ]);
        $this->mock(SquareWalletService::class, function ($mock) use ($charge) {
            $mock->shouldReceive('listCompletedPaymentsForCharges')
                ->once()
                ->andReturn([
                    $charge->id => [
                        'payment_id' => 'SQUARE_PAYMENT_TEST',
                        'status' => 'COMPLETED',
                        'created_at' => now()->toRfc3339String(),
                        'amount_minor' => 3000,
                        'currency' => 'USD',
                    ],
                ]);
        });

        $response = $this->actingAs(User::factory()->create(['role' => 'admin']))
            ->get(route('crm.transactions'));

        $response->assertOk()
            ->assertSee('SQUARE_PAYMENT_TEST')
            ->assertSee('Job #' . $job->id)
            ->assertSee('1001')
            ->assertSee('Square Amount Received')
            ->assertSee('USD 30.00')
            ->assertDontSee('USD 20.00')
            ->assertDontSee('USD 5.00')
            ->assertSee('Completed')
            ->assertDontSee('NON_SQUARE_PAYMENT_TEST')
            ->assertDontSee('OTHER_PAYMENT_REFERENCE')
            ->assertDontSee('FAILED_SQUARE_PAYMENT_TEST');

        $this->get(route('crm.transactions', ['search' => 'SQUARE_PAYMENT_TEST']))
            ->assertOk()
            ->assertSee('SQUARE_PAYMENT_TEST')
            ->assertDontSee('OTHER_PAYMENT_REFERENCE');
    }
}
