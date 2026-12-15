<?php

namespace Tests\Feature;

use App\Models\Shop;
use App\Services\ShopifyService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class ShopifyServiceBatchingTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Shop::create([
            'shop_domain' => 'batching-test.myshopify.com',
            'shopify_access_token' => encrypt('test-token'),
        ]);
    }

    public function test_variant_media_is_attached_in_batches(): void
    {
        Http::fake(fn () => Http::response([
            'data' => [
                'productVariantAppendMedia' => [
                    'product' => ['id' => 'gid://shopify/Product/123'],
                    'userErrors' => [],
                ],
            ],
        ], 200));

        $variantMedia = [];
        for ($index = 0; $index < 132; $index++) {
            $variantMedia[] = [
                'variantId' => (string) (1000 + $index),
                'mediaIds' => [(string) (2000 + $index)],
            ];
        }

        $result = (new ShopifyService())->attachMediaToProductVariants(
            1,
            '123',
            $variantMedia
        );

        $this->assertTrue($result['success']);
        $this->assertSame(132, $result['data']['variant_media_count']);
        Http::assertSentCount(2);
        Http::assertSent(fn (ClientRequest $request): bool =>
            count(data_get($request->data(), 'variables.variantMedia', [])) === 100
        );
        Http::assertSent(fn (ClientRequest $request): bool =>
            count(data_get($request->data(), 'variables.variantMedia', [])) === 32
        );
    }

    public function test_inventory_assignment_batches_activation_and_other_location_deactivation(): void
    {
        $variantToInventoryItem = [];
        $variants = [];
        for ($index = 0; $index < 132; $index++) {
            $variantId = 'gid://shopify/ProductVariant/' . (1000 + $index);
            $inventoryItemId = 'gid://shopify/InventoryItem/' . (2000 + $index);
            $variantToInventoryItem[$variantId] = $inventoryItemId;
            $variants[] = [
                'id' => $variantId,
                'inventoryItem' => ['id' => $inventoryItemId],
            ];
        }

        Http::fake(function (ClientRequest $request) use ($variantToInventoryItem) {
            $body = $request->data();
            $query = $body['query'] ?? '';
            $variables = $body['variables'] ?? [];

            if (str_contains($query, 'GetInventoryLevelsForVariants')) {
                $data = [];
                foreach ($variables as $name => $variantId) {
                    if (!preg_match('/^variantId(\d+)$/', $name, $matches)) {
                        continue;
                    }

                    $index = (int) $matches[1];
                    $inventoryItemId = $variantToInventoryItem[$variantId];
                    $data["variant{$index}"] = [
                        'inventoryItem' => [
                            'id' => $inventoryItemId,
                            'inventoryLevels' => [
                                'edges' => [[
                                    'node' => [
                                        'id' => 'gid://shopify/InventoryLevel/'
                                            . substr($inventoryItemId, strrpos($inventoryItemId, '/') + 1),
                                        'location' => ['id' => 'gid://shopify/Location/999'],
                                    ],
                                ]],
                            ],
                        ],
                    ];
                }

                return Http::response(['data' => $data], 200);
            }

            $data = [];
            if (str_contains($query, 'ActivateVariantsAtLocation')) {
                foreach ($variables as $name => $_value) {
                    if (preg_match('/^inventoryItemId(\d+)$/', $name, $matches)) {
                        $data['activation' . $matches[1]] = ['userErrors' => []];
                    }
                }
            } else {
                foreach ($variables as $name => $_value) {
                    if (preg_match('/^inventoryLevelId(\d+)$/', $name, $matches)) {
                        $data['deactivation' . $matches[1]] = ['userErrors' => []];
                    }
                }
            }

            return Http::response(['data' => $data], 200);
        });

        $result = (new ShopifyService())->assignVariantsToInventoryLocation(
            1,
            $variants,
            '123'
        );

        $this->assertTrue($result['success']);
        $this->assertCount(132, $result['data']['assignments']);
        $this->assertSame(
            ['gid://shopify/Location/999'],
            $result['data']['assignments'][0]['deactivated_locations']
        );
        Http::assertSentCount(20);
        Http::assertSent(fn (ClientRequest $request): bool =>
            str_contains($request->data()['query'] ?? '', 'inventoryActivate')
            && $request->data()['variables']['locationId'] === 'gid://shopify/Location/123'
        );
        Http::assertSent(function (ClientRequest $request): bool {
            $query = data_get($request->data(), 'query', '');
            $variables = data_get($request->data(), 'variables', []);

            return str_contains($query, 'ActivateVariantsAtLocation')
                && str_contains(
                    $query,
                    'inventoryActivate(inventoryItemId: $inventoryItemId0, locationId: $locationId) '
                    . '@idempotent(key: $idempotencyKey0)'
                )
                && preg_match('/^[0-9a-f-]{36}$/', $variables['idempotencyKey0'] ?? '') === 1;
        });
        Http::assertSent(fn (ClientRequest $request): bool =>
            str_contains($request->data()['query'] ?? '', 'inventoryDeactivate')
            && $request->data()['variables']['inventoryLevelId0'] === 'gid://shopify/InventoryLevel/2000'
        );
        Http::assertSent(fn (ClientRequest $request): bool =>
            str_contains(data_get($request->data(), 'query', ''), 'GetInventoryLevelsForVariants')
            && !str_contains(data_get($request->data(), 'query', ''), '@idempotent')
        );
    }

    public function test_fulfillment_service_location_is_resolved_instead_of_using_shop_location(): void
    {
        $shop = Shop::create([
            'shop_domain' => 'service-location-test.myshopify.com',
            'shopify_access_token' => encrypt('test-token'),
            'fulfillment_service_id' => 'gid://shopify/FulfillmentService/123',
            'location_id' => 'gid://shopify/Location/merchant-location',
        ]);

        Http::fake([
            'https://service-location-test.myshopify.com/admin/api/*' => Http::response([
                'fulfillment_services' => [[
                    'id' => 123,
                    'name' => 'DTFTA Fulfillment Service',
                    'location_id' => 987,
                ]],
            ]),
        ]);

        $result = (new ShopifyService())->getFulfillmentServiceLocationId((int) $shop->id);

        $this->assertTrue($result['success']);
        $this->assertSame(
            'gid://shopify/Location/987',
            $result['data']['location_id']
        );
        Http::assertSent(fn (ClientRequest $request): bool =>
            $request->method() === 'GET'
            && str_contains($request->url(), '/fulfillment_services.json?scope=all')
            && $request->body() === ''
        );
    }

    public function test_missing_delivery_profile_id_creates_and_saves_an_app_owned_profile(): void
    {
        $shop = Shop::create([
            'shop_domain' => 'delivery-profile-recovery-test.myshopify.com',
            'shopify_access_token' => encrypt('test-token'),
        ]);

        Http::fake(function (ClientRequest $request) {
            if ($request->method() === 'GET') {
                return Http::response([
                    'fulfillment_services' => [[
                        'id' => 123,
                        'name' => 'DTFTA Fulfillment Service',
                        'location_id' => 987,
                        'inventory_management' => false,
                    ]],
                ], 200);
            }

            $query = $request->data()['query'] ?? '';

            if (str_contains($query, 'GetMarketDrivenShippingStatus')) {
                return Http::response([
                    'data' => [
                        'shop' => [
                            'features' => ['marketDrivenShipping' => false],
                        ],
                    ],
                ], 200);
            }

            if (str_contains($query, 'CreateDeliveryProfile')) {
                return Http::response([
                    'data' => [
                        'deliveryProfileCreate' => [
                            'profile' => [
                                'id' => 'gid://shopify/DeliveryProfile/789',
                                'name' => 'DTFTA Shipping',
                                'profileLocationGroups' => [[
                                    'locationGroup' => [
                                        'id' => 'gid://shopify/LocationGroup/987',
                                    ],
                                ]],
                            ],
                            'userErrors' => [],
                        ],
                    ],
                ], 200);
            }

            return Http::response([
                'data' => [
                    'deliveryProfileUpdate' => [
                        'profile' => [
                            'id' => 'gid://shopify/DeliveryProfile/789',
                        ],
                        'userErrors' => [],
                    ],
                ],
            ], 200);
        });

        $result = (new ShopifyService())->assignVariantsToDeliveryProfile(
            (int) $shop->id,
            '',
            ['gid://shopify/ProductVariant/456']
        );

        $this->assertTrue($result['success']);
        $this->assertSame(
            'gid://shopify/DeliveryProfile/789',
            $shop->fresh()->shipping_profile_id
        );
        $this->assertSame('gid://shopify/Location/987', $shop->fresh()->location_id);
        $this->assertSame(
            'gid://shopify/LocationGroup/987',
            $shop->fresh()->delivery_location_group_id
        );
        Http::assertSent(fn (ClientRequest $request): bool =>
            str_contains($request->data()['query'] ?? '', 'CreateDeliveryProfile')
            && data_get($request->data(), 'variables.profile.locationGroupsToCreate.0.locationsToAdd.0')
                === 'gid://shopify/Location/987'
        );
        Http::assertSent(fn (ClientRequest $request): bool =>
            str_contains($request->data()['query'] ?? '', 'deliveryProfileUpdate')
            && data_get($request->data(), 'variables.id') === 'gid://shopify/DeliveryProfile/789'
            && data_get($request->data(), 'variables.profile.variantsToAssociate.0')
                === 'gid://shopify/ProductVariant/456'
        );
        Http::assertNotSent(fn (ClientRequest $request): bool =>
            str_contains($request->data()['query'] ?? '', 'deliveryProfiles')
        );
    }

    public function test_existing_fulfillment_service_inventory_management_is_disabled(): void
    {
        $shop = Shop::create([
            'shop_domain' => 'service-inventory-management-test.myshopify.com',
            'shopify_access_token' => encrypt('test-token'),
            'fulfillment_service_id' => 'gid://shopify/FulfillmentService/123',
        ]);

        Http::fake(function (ClientRequest $request) {
            if ($request->method() === 'GET') {
                return Http::response([
                    'fulfillment_services' => [[
                        'id' => 123,
                        'name' => 'DTFTA Fulfillment Service',
                        'location_id' => 987,
                        'inventory_management' => true,
                    ]],
                ]);
            }

            return Http::response([
                'data' => [
                    'fulfillmentServiceUpdate' => [
                        'fulfillmentService' => [
                            'id' => 'gid://shopify/FulfillmentService/123',
                            'inventoryManagement' => false,
                        ],
                        'userErrors' => [],
                    ],
                ],
            ]);
        });

        $result = (new ShopifyService())->getFulfillmentServiceLocationId((int) $shop->id);

        $this->assertTrue($result['success']);
        $this->assertSame('gid://shopify/Location/987', $result['data']['location_id']);
        Http::assertSent(fn (ClientRequest $request): bool =>
            str_contains($request->data()['query'] ?? '', 'fulfillmentServiceUpdate')
            && ($request->data()['variables']['id'] ?? null) === 'gid://shopify/FulfillmentService/123'
            && ($request->data()['variables']['inventoryManagement'] ?? null) === false
        );
    }

    public function test_new_graphql_fulfillment_service_does_not_manage_inventory(): void
    {
        $shop = Shop::create([
            'shop_domain' => 'new-service-inventory-management-test.myshopify.com',
            'shopify_access_token' => encrypt('test-token'),
        ]);

        Http::fake(function (ClientRequest $request) {
            $query = $request->data()['query'] ?? '';
            if (str_contains($query, 'fulfillmentServiceCreate')) {
                return Http::response([
                    'data' => [
                        'fulfillmentServiceCreate' => [
                            'fulfillmentService' => [
                                'id' => 'gid://shopify/FulfillmentService/456',
                                'location' => ['id' => 'gid://shopify/Location/789'],
                            ],
                            'userErrors' => [],
                        ],
                    ],
                ]);
            }

            return Http::response([
                'data' => [
                    'locationEdit' => [
                        'location' => ['id' => 'gid://shopify/Location/789', 'name' => 'DTFTA'],
                        'userErrors' => [],
                    ],
                ],
            ]);
        });

        $result = (new ShopifyService())->ensureFulfillmentServiceAndLocation((int) $shop->id);

        $this->assertTrue($result['success']);
        Http::assertSent(fn (ClientRequest $request): bool =>
            str_contains($request->data()['query'] ?? '', 'fulfillmentServiceCreate')
            && ($request->data()['variables']['inventoryManagement'] ?? null) === false
        );
    }

    public function test_failure_to_disable_fulfillment_service_inventory_management_is_reported(): void
    {
        $shop = Shop::create([
            'shop_domain' => 'service-inventory-management-error.myshopify.com',
            'shopify_access_token' => encrypt('test-token'),
            'fulfillment_service_id' => 'gid://shopify/FulfillmentService/123',
        ]);

        Http::fake(function (ClientRequest $request) {
            if ($request->method() === 'GET') {
                return Http::response([
                    'fulfillment_services' => [[
                        'id' => 123,
                        'name' => 'DTFTA Fulfillment Service',
                        'location_id' => 987,
                        'inventory_management' => true,
                    ]],
                ]);
            }

            return Http::response([
                'data' => [
                    'fulfillmentServiceUpdate' => [
                        'fulfillmentService' => null,
                        'userErrors' => [[
                            'field' => ['inventoryManagement'],
                            'message' => 'Permission denied',
                        ]],
                    ],
                ],
            ]);
        });

        $result = (new ShopifyService())->getFulfillmentServiceLocationId((int) $shop->id);

        $this->assertFalse($result['success']);
        $this->assertSame(422, $result['status']);
        $this->assertStringContainsString('Permission denied', $result['message']);
    }

    public function test_missing_saved_service_id_is_recovered_from_existing_shopify_service(): void
    {
        $shop = Shop::create([
            'shop_domain' => 'service-discovery-test.myshopify.com',
            'shopify_access_token' => encrypt('test-token'),
            'location_id' => 'gid://shopify/Location/merchant-location',
        ]);

        Http::fake(function (ClientRequest $request) {
            if (str_contains($request->url(), '/fulfillment_services.json?scope=all')) {
                return Http::response([
                    'fulfillment_services' => [
                        [
                            'id' => 456,
                            'name' => 'DTFTA Fulfillment Service',
                            'location_id' => 789,
                        ],
                        [
                            'id' => 999,
                            'name' => 'Shopify Test Data',
                            'location_id' => 654,
                        ],
                    ],
                ]);
            }

            return Http::response([], 404);
        });

        $result = (new ShopifyService())->getFulfillmentServiceLocationId((int) $shop->id);

        $this->assertTrue($result['success']);
        $this->assertSame(
            'gid://shopify/Location/789',
            $result['data']['location_id']
        );
        $this->assertSame(
            'gid://shopify/FulfillmentService/456',
            $shop->fresh()->fulfillment_service_id
        );
        $this->assertSame(
            'gid://shopify/Location/merchant-location',
            $shop->fresh()->location_id
        );
        Http::assertSentCount(1);
        Http::assertSent(fn (ClientRequest $request): bool =>
            $request->method() === 'GET'
            && str_contains($request->url(), '/fulfillment_services.json?scope=all')
            && $request->body() === ''
        );
    }

    public function test_service_lookup_preserves_shopify_error_details_for_bad_responses(): void
    {
        $shop = Shop::create([
            'shop_domain' => 'service-lookup-error.myshopify.com',
            'shopify_access_token' => encrypt('test-token'),
        ]);

        Http::fake([
            'https://service-lookup-error.myshopify.com/admin/api/*' => Http::response([
                'errors' => 'The fulfillment services request was rejected.',
            ], 400),
        ]);

        $result = (new ShopifyService())->getFulfillmentServiceLocationId((int) $shop->id);

        $this->assertFalse($result['success']);
        $this->assertSame(400, $result['status']);
        $this->assertStringContainsString('The fulfillment services request was rejected.', $result['message']);
    }

    public function test_fulfillable_items_include_only_open_items_with_remaining_quantity(): void
    {
        config(['services.shopify.api_version' => '2026-10']);

        Http::fake([
            'https://batching-test.myshopify.com/admin/api/*' => Http::response([
                'fulfillment_orders' => [
                    [
                        'id' => 301,
                        'status' => 'open',
                        'supported_actions' => ['create_fulfillment'],
                        'line_items' => [
                            ['id' => 401, 'fulfillable_quantity' => 2],
                            ['id' => 402, 'fulfillable_quantity' => 0],
                        ],
                    ],
                    [
                        'id' => 302,
                        'status' => 'closed',
                        'supported_actions' => ['create_fulfillment'],
                        'line_items' => [
                            ['id' => 403, 'fulfillable_quantity' => 1],
                        ],
                    ],
                ],
            ], 200),
        ]);

        $result = (new ShopifyService())->getFulfillableLineItemsForOrder(1, '123456789');

        $this->assertTrue($result['success']);
        $this->assertSame([
            [
                'fulfillment_order_id' => 301,
                'fulfillment_order_line_items' => [
                    ['id' => 401, 'quantity' => 2],
                ],
            ],
        ], $result['data']);
        Http::assertSent(fn (ClientRequest $request): bool =>
            $request->method() === 'GET'
            && str_contains(
                $request->url(),
                '/admin/api/2026-10/orders/123456789/fulfillment_orders.json'
            )
        );
    }
}
