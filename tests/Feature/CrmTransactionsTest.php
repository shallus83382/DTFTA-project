<?php

namespace Tests\Feature;

use App\Models\BillingCharge;
use App\Models\Job;
use App\Models\Order;
use App\Models\Shop;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CrmTransactionsTest extends TestCase
{
    use RefreshDatabase;

    public function test_transactions_page_lists_square_charges_and_their_billing_breakdown(): void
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

        BillingCharge::create([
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

        $response = $this->actingAs(User::factory()->create(['role' => 'admin']))
            ->get(route('crm.transactions'));

        $response->assertOk()
            ->assertSee('SQUARE_PAYMENT_TEST')
            ->assertSee('Job #' . $job->id)
            ->assertSee('1001')
            ->assertSee('USD 20.00')
            ->assertSee('USD 5.00')
            ->assertSee('USD 28.00')
            ->assertDontSee('NON_SQUARE_PAYMENT_TEST')
            ->assertDontSee('FAILED_SQUARE_PAYMENT_TEST');

        $this->get(route('crm.transactions', ['search' => 'SQUARE_PAYMENT_TEST']))
            ->assertOk()
            ->assertSee('SQUARE_PAYMENT_TEST')
            ->assertDontSee('OTHER_PAYMENT_REFERENCE');
    }
}
