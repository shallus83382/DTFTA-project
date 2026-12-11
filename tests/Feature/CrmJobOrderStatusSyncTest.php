<?php

namespace Tests\Feature;

use App\Models\Job;
use App\Models\Order;
use App\Models\Shop;
use App\Models\Shipment;
use App\Services\BillingService;
use App\Services\ShopifyService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CrmJobOrderStatusSyncTest extends TestCase
{
    use RefreshDatabase;

    public function test_changing_a_job_status_updates_its_order_status_for_the_shopify_app(): void
    {
        $shop = Shop::create([
            'shop_domain' => 'job-order-status-sync.myshopify.com',
            'status' => 'active',
        ]);
        $order = Order::create([
            'shop_id' => $shop->id,
            'shopify_order_id' => 'shopify-order-status-sync',
            'order_number' => '1014',
            'status' => 'billing_pending',
            'fulfillment_status' => 'billing_pending',
        ]);
        $job = Job::create([
            'shop_id' => $shop->id,
            'order_id' => $order->id,
            'job_type' => 'dtfta_apparel_pod',
            'status' => 'billing_pending',
        ]);

        $response = $this->postJson('/api/v1/update-status', [
            'id' => $job->id,
            'type' => 'job',
            'status' => 'in_production',
        ]);

        $response->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('status', 'in_production');

        $this->assertDatabaseHas('app_jobs', [
            'id' => $job->id,
            'status' => 'in_production',
        ]);
        $this->assertDatabaseHas('orders', [
            'id' => $order->id,
            'status' => 'in_production',
            'fulfillment_status' => 'in_production',
        ]);
    }

    public function test_marking_a_job_shipped_creates_a_shopify_fulfillment_without_tracking(): void
    {
        $shop = Shop::create([
            'shop_domain' => 'job-order-status-sync.myshopify.com',
            'status' => 'active',
        ]);
        $order = Order::create([
            'shop_id' => $shop->id,
            'shopify_order_id' => 'shopify-order-status-sync',
            'order_number' => '1014',
            'status' => 'in_production',
            'fulfillment_status' => 'in_production',
        ]);
        $job = Job::create([
            'shop_id' => $shop->id,
            'order_id' => $order->id,
            'job_type' => 'dtfta_apparel_pod',
            'status' => 'in_production',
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
                    'data' => [[
                        'fulfillment_order_id' => 301,
                        'fulfillment_order_line_items' => [
                            ['id' => 401, 'quantity' => 1],
                        ],
                    ]],
                ]);
            $mock->shouldReceive('createFulfillment')
                ->once()
                ->with($shop->id, $order->shopify_order_id, [
                    'line_items_by_fulfillment_order' => [[
                        'fulfillment_order_id' => 301,
                        'fulfillment_order_line_items' => [
                            ['id' => 401, 'quantity' => 1],
                        ],
                    ]],
                    'tracking_info' => [],
                    'notify_customer' => false,
                ])
                ->andReturn([
                    'success' => true,
                    'data' => ['id' => 'gid://shopify/Fulfillment/12345'],
                ]);
        });

        $response = $this->postJson('/api/v1/update-status', [
            'id' => $job->id,
            'type' => 'job',
            'status' => 'shipped',
        ]);

        $response->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('status', 'shipped')
            ->assertJsonPath('fulfillment_created_without_tracking', true);

        $this->assertDatabaseHas('app_jobs', [
            'id' => $job->id,
            'status' => 'shipped',
        ]);
        $this->assertDatabaseHas('orders', [
            'id' => $order->id,
            'status' => 'shipped',
            'fulfillment_status' => 'shipped',
        ]);
        $this->assertDatabaseHas('shipments', [
            'order_id' => $order->id,
            'shipment_id' => '12345',
            'tracking_number' => '',
            'status' => 'created',
        ]);
    }

    public function test_marking_an_order_shipped_creates_a_shopify_fulfillment_without_tracking(): void
    {
        $shop = Shop::create([
            'shop_domain' => 'order-status-sync.myshopify.com',
            'status' => 'active',
        ]);
        $order = Order::create([
            'shop_id' => $shop->id,
            'shopify_order_id' => 'shopify-order-status-sync',
            'order_number' => '1015',
            'status' => 'in_production',
            'fulfillment_status' => 'in_production',
        ]);
        $job = Job::create([
            'shop_id' => $shop->id,
            'order_id' => $order->id,
            'job_type' => 'dtfta_apparel_pod',
            'status' => 'in_production',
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
                ->andReturn([
                    'success' => true,
                    'data' => [[
                        'fulfillment_order_id' => 302,
                        'fulfillment_order_line_items' => [
                            ['id' => 402, 'quantity' => 1],
                        ],
                    ]],
                ]);
            $mock->shouldReceive('createFulfillment')
                ->once()
                ->andReturn([
                    'success' => true,
                    'data' => ['id' => 'gid://shopify/Fulfillment/12346'],
                ]);
        });

        $response = $this->postJson('/api/v1/update-status', [
            'id' => $order->id,
            'type' => 'order',
            'status' => 'shipped',
        ]);

        $response->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('status', 'shipped')
            ->assertJsonPath('fulfillment_created_without_tracking', true);

        $this->assertDatabaseHas('orders', [
            'id' => $order->id,
            'status' => 'shipped',
            'fulfillment_status' => 'shipped',
        ]);
        $this->assertDatabaseHas('shipments', [
            'job_id' => $job->id,
            'order_id' => $order->id,
            'shipment_id' => '12346',
            'tracking_number' => '',
            'status' => 'created',
        ]);
    }

    public function test_shipped_status_stays_unchanged_when_shopify_has_no_eligible_fulfillment_items(): void
    {
        $shop = Shop::create([
            'shop_domain' => 'no-fulfillment-items.myshopify.com',
            'status' => 'active',
        ]);
        $order = Order::create([
            'shop_id' => $shop->id,
            'shopify_order_id' => 'shopify-order-no-fulfillment-items',
            'status' => 'in_production',
            'fulfillment_status' => 'in_production',
        ]);
        $job = Job::create([
            'shop_id' => $shop->id,
            'order_id' => $order->id,
            'job_type' => 'dtfta_apparel_pod',
            'status' => 'in_production',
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

        $response = $this->postJson('/api/v1/update-status', [
            'id' => $job->id,
            'type' => 'job',
            'status' => 'shipped',
        ]);

        $response->assertStatus(422)
            ->assertJsonPath('code', 'SHOPIFY_FULFILLMENT_CREATE_FAILED');

        $this->assertDatabaseHas('app_jobs', [
            'id' => $job->id,
            'status' => 'in_production',
        ]);
        $this->assertDatabaseHas('orders', [
            'id' => $order->id,
            'status' => 'in_production',
            'fulfillment_status' => 'in_production',
        ]);
        $this->assertSame(0, Shipment::where('order_id', $order->id)->count());
    }

    public function test_shopify_order_can_be_marked_shipped_after_a_fulfillment_is_recorded(): void
    {
        $shop = Shop::create([
            'shop_domain' => 'job-order-status-sync.myshopify.com',
            'status' => 'active',
        ]);
        $order = Order::create([
            'shop_id' => $shop->id,
            'shopify_order_id' => 'shopify-order-status-sync',
            'order_number' => '1014',
            'status' => 'in_production',
            'fulfillment_status' => 'in_production',
        ]);
        $job = Job::create([
            'shop_id' => $shop->id,
            'order_id' => $order->id,
            'job_type' => 'dtfta_apparel_pod',
            'status' => 'in_production',
        ]);
        Shipment::create([
            'job_id' => $job->id,
            'order_id' => $order->id,
            'shop_id' => $shop->id,
            'shipment_id' => 'shopify-fulfillment-123',
            'carrier' => 'UPS',
            'tracking_number' => '1Z123456789',
            'status' => 'created',
        ]);

        $response = $this->postJson('/api/v1/update-status', [
            'id' => $job->id,
            'type' => 'job',
            'status' => 'shipped',
        ]);

        $response->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('status', 'shipped');

        $this->assertDatabaseHas('app_jobs', [
            'id' => $job->id,
            'status' => 'shipped',
        ]);
        $this->assertDatabaseHas('orders', [
            'id' => $order->id,
            'status' => 'shipped',
            'fulfillment_status' => 'shipped',
        ]);
    }
}
