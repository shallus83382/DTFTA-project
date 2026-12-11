<?php

namespace Tests\Feature;

use App\Models\Job;
use App\Models\Order;
use App\Models\Shipment;
use App\Models\Shop;
use App\Models\User;
use App\Services\BillingService;
use App\Services\ShopifyService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ShipmentFulfillmentCreationTest extends TestCase
{
    use RefreshDatabase;

    public function test_new_order_shipment_uses_live_shopify_fulfillment_orders(): void
    {
        $shop = Shop::create([
            'shop_domain' => 'shipment-fulfillment-test.myshopify.com',
            'status' => 'active',
        ]);
        $order = Order::create([
            'shop_id' => $shop->id,
            'shopify_order_id' => '123456789',
            'order_number' => '1018',
            'status' => 'pending',
        ]);
        Job::create([
            'shop_id' => $shop->id,
            'order_id' => $order->id,
            'job_type' => 'dtfta_apparel_pod',
            'status' => 'pending',
            'payload' => ['id' => 123456789, 'line_items' => []],
        ]);

        $this->mock(BillingService::class, function ($mock) use ($shop, $order) {
            $mock->shouldReceive('ensurePreFulfillmentPaid')
                ->once()
                ->withArgs(function ($actualShop, $actualOrder) use ($shop, $order) {
                    return $actualShop->id === $shop->id && $actualOrder->id === $order->id;
                })
                ->andReturn(['success' => true]);
        });

        $this->mock(ShopifyService::class, function ($mock) use ($shop, $order) {
            $mock->shouldReceive('getFulfillableLineItemsForOrder')
                ->once()
                ->with($shop->id, $order->shopify_order_id)
                ->andReturn([
                    'success' => true,
                    'data' => [
                        [
                            'fulfillment_order_id' => 301,
                            'fulfillment_order_line_items' => [
                                ['id' => 401, 'quantity' => 2],
                            ],
                        ]
                    ],
                ]);
            $mock->shouldReceive('createFulfillment')
                ->once()
                ->withArgs(function ($shopId, $shopifyOrderId, $data) use ($shop, $order) {
                    return $shopId === $shop->id
                        && $shopifyOrderId === $order->shopify_order_id
                        && $data['line_items_by_fulfillment_order'] === [
                            [
                                'fulfillment_order_id' => 301,
                                'fulfillment_order_line_items' => [
                                    ['id' => 401, 'quantity' => 2],
                                ],
                            ],
                        ];
                })
                ->andReturn([
                    'success' => true,
                    'data' => ['id' => 'gid://shopify/Fulfillment/9988'],
                ]);
        });

        $response = $this->actingAs(User::factory()->create(['role' => 'admin']))
            ->postJson('/api/v1/shipments', [
                'order_id' => $order->id,
                'shop_id' => $shop->id,
                'tracking_number' => 'TRACK-1018',
                'tracking_company' => 'UPS',
            ]);

        $response->assertCreated()
            ->assertJsonPath('success', true);

        $this->assertDatabaseHas('shipments', [
            'order_id' => $order->id,
            'shop_id' => $shop->id,
            'shipment_id' => '9988',
            'status' => 'created',
        ]);
    }

    public function test_shipment_is_not_created_when_shopify_has_no_open_fulfillment_items(): void
    {
        $shop = Shop::create([
            'shop_domain' => 'shipment-fulfillment-empty.myshopify.com',
            'status' => 'active',
        ]);
        $order = Order::create([
            'shop_id' => $shop->id,
            'shopify_order_id' => '123456790',
            'order_number' => '1019',
            'status' => 'pending',
        ]);
        Job::create([
            'shop_id' => $shop->id,
            'order_id' => $order->id,
            'job_type' => 'dtfta_apparel_pod',
            'status' => 'pending',
            'payload' => ['id' => 123456790, 'line_items' => []],
        ]);

        $this->mock(BillingService::class, function ($mock) {
            $mock->shouldNotReceive('ensurePreFulfillmentPaid');
        });
        $this->mock(ShopifyService::class, function ($mock) use ($shop, $order) {
            $mock->shouldReceive('getFulfillableLineItemsForOrder')
                ->once()
                ->with($shop->id, $order->shopify_order_id)
                ->andReturn([
                    'success' => false,
                    'status' => 422,
                    'message' => 'Shopify has no open fulfillment items remaining for this order.',
                ]);
            $mock->shouldNotReceive('createFulfillment');
        });

        $response = $this->actingAs(User::factory()->create(['role' => 'admin']))
            ->postJson('/api/v1/shipments', [
                'order_id' => $order->id,
                'shop_id' => $shop->id,
                'tracking_number' => 'TRACK-1019',
            ]);

        $response->assertStatus(422)
            ->assertJsonPath('success', false)
            ->assertJsonPath('message', 'Shopify has no open fulfillment items remaining for this order.');

        $this->assertSame(0, Shipment::count());
    }

    public function test_tracking_can_be_added_to_an_existing_shopify_fulfillment(): void
    {
        $shop = Shop::create([
            'shop_domain' => 'shipment-tracking-test.myshopify.com',
            'status' => 'active',
        ]);
        $order = Order::create([
            'shop_id' => $shop->id,
            'shopify_order_id' => '123456791',
            'order_number' => '1020',
            'status' => 'shipped',
        ]);
        $job = Job::create([
            'shop_id' => $shop->id,
            'order_id' => $order->id,
            'job_type' => 'dtfta_apparel_pod',
            'status' => 'shipped',
        ]);
        $shipment = Shipment::create([
            'job_id' => $job->id,
            'order_id' => $order->id,
            'shop_id' => $shop->id,
            'shipment_id' => '9989',
            'carrier' => 'manual',
            'tracking_number' => '',
            'status' => 'created',
        ]);

        $this->mock(BillingService::class, function ($mock) {
            $mock->shouldNotReceive('ensurePreFulfillmentPaid');
        });
        $this->mock(ShopifyService::class, function ($mock) use ($shop) {
            $mock->shouldReceive('updateFulfillmentTracking')
                ->once()
                ->with($shop->id, '9989', [
                    'tracking_number' => 'TRACK-1020',
                    'tracking_company' => 'UPS',
                    'tracking_url' => null,
                    'notify_customer' => true,
                ])
                ->andReturn(['success' => true, 'data' => []]);
        });

        $response = $this->actingAs(User::factory()->create(['role' => 'admin']))
            ->putJson('/api/v1/shipments/' . $shipment->id, [
                'carrier' => 'UPS',
                'tracking_number' => 'TRACK-1020',
            ]);

        $response->assertOk()
            ->assertJsonPath('success', true);
        $this->assertDatabaseHas('shipments', [
            'id' => $shipment->id,
            'tracking_number' => 'TRACK-1020',
            'tracking_company' => 'UPS',
        ]);
    }
}
