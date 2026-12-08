<?php

namespace Tests\Feature;

use App\Models\Job;
use App\Models\Order;
use App\Models\Shop;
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
}
