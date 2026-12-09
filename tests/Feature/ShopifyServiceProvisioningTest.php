<?php

namespace Tests\Feature;

use App\Models\Shop;
use App\Services\ShopifyService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class ShopifyServiceProvisioningTest extends TestCase
{
    use RefreshDatabase;

    public function test_provisioning_recovers_and_saves_missing_location_before_creating_profile(): void
    {
        $shop = Shop::create([
            'shop_domain' => 'provisioning-test.myshopify.com',
            'shopify_access_token' => encrypt('test-token'),
            'fulfillment_service_id' => 'gid://shopify/FulfillmentService/123',
        ]);

        Http::fake(function (ClientRequest $request) {
            if ($request->method() === 'GET') {
                return Http::response([
                    'fulfillment_services' => [[
                        'id' => 123,
                        'name' => 'DTFTA Fulfillment Service',
                        'location_id' => 789,
                        'inventory_management' => false,
                    ]],
                ], 200);
            }

            $query = data_get($request->data(), 'query', '');
            if (str_contains($query, 'CarrierServiceCreate')) {
                return Http::response([
                    'data' => [
                        'carrierServiceCreate' => [
                            'carrierService' => null,
                            'userErrors' => [[
                                'message' => 'Carrier service registration was rejected',
                            ]],
                        ],
                    ],
                ], 200);
            }

            if (str_contains($query, 'CreateDeliveryProfile')) {
                return Http::response([
                    'data' => [
                        'deliveryProfileCreate' => [
                            'profile' => [
                                'id' => 'gid://shopify/DeliveryProfile/456',
                                'name' => 'DTFTA Shipping',
                                'profileLocationGroups' => [[
                                    'locationGroup' => [
                                        'id' => 'gid://shopify/LocationGroup/789',
                                    ],
                                ]],
                            ],
                            'userErrors' => [],
                        ],
                    ],
                ], 200);
            }

            return Http::response([], 200);
        });

        $result = (new ShopifyService())->provisionShopOnInstall(
            (int) $shop->id,
            'https://app.example.test'
        );

        $shop->refresh();
        $this->assertTrue($result['success']);
        $this->assertSame('gid://shopify/Location/789', $shop->location_id);
        $this->assertSame('gid://shopify/DeliveryProfile/456', $shop->shipping_profile_id);
        $this->assertSame([], $result['data']['webhooks']);
        $this->assertSame('Carrier service registration was rejected', $result['data']['fallback_reason']);
        $this->assertTrue($result['data']['used_fallback_rate']);
        Http::assertSentCount(3);
        Http::assertSent(fn (ClientRequest $request): bool =>
            str_contains(data_get($request->data(), 'query', ''), 'CreateDeliveryProfile')
            && data_get($request->data(), 'variables.profile.locationGroupsToCreate.0.locationsToAdd.0')
                === 'gid://shopify/Location/789'
        );
    }

    public function test_provisioning_fails_explicitly_when_shopify_location_cannot_be_resolved(): void
    {
        $shop = Shop::create([
            'shop_domain' => 'missing-location.myshopify.com',
            'shopify_access_token' => encrypt('test-token'),
            'fulfillment_service_id' => 'gid://shopify/FulfillmentService/123',
        ]);

        Http::fake(fn () => Http::response([
            'fulfillment_services' => [[
                'id' => 123,
                'name' => 'DTFTA Fulfillment Service',
                'inventory_management' => false,
            ]],
        ], 200));

        $result = (new ShopifyService())->provisionShopOnInstall(
            (int) $shop->id,
            'https://app.example.test'
        );

        $this->assertFalse($result['success']);
        $this->assertStringContainsString('did not return the ID and location', $result['message']);
        Http::assertSentCount(1);
        Http::assertNotSent(fn (ClientRequest $request): bool =>
            str_contains(data_get($request->data(), 'query', ''), 'CreateDeliveryProfile')
        );
    }

    public function test_fulfillment_service_location_lookup_rejects_malformed_location_ids(): void
    {
        $shop = Shop::create([
            'shop_domain' => 'invalid-location.myshopify.com',
            'shopify_access_token' => encrypt('test-token'),
            'fulfillment_service_id' => 'gid://shopify/FulfillmentService/123',
        ]);

        Http::fake(fn () => Http::response([
            'fulfillment_services' => [[
                'id' => 123,
                'name' => 'DTFTA Fulfillment Service',
                'location_id' => 'gid://shopify/Location/not-a-number',
                'inventory_management' => false,
            ]],
        ], 200));

        $result = (new ShopifyService())->getFulfillmentServiceLocationId((int) $shop->id);

        $this->assertFalse($result['success']);
        $this->assertSame(
            'Shopify returned an invalid DTFTA Fulfillment Service location ID.',
            $result['message']
        );
    }
}
