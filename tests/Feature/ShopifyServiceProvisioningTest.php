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

    public function test_provisioning_recovers_existing_service_and_location_before_creating_profile(): void
    {
        $shop = Shop::create([
            'shop_domain' => 'provisioning-test.myshopify.com',
            'shopify_access_token' => encrypt('test-token'),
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
            if (str_contains($query, 'FindAppOwnedDtftaDeliveryProfile')) {
                return Http::response([
                    'data' => [
                        'allProfiles' => [
                            'nodes' => [],
                            'pageInfo' => ['hasNextPage' => false],
                        ],
                        'merchantProfiles' => [
                            'nodes' => [],
                            'pageInfo' => ['hasNextPage' => false],
                        ],
                    ],
                ], 200);
            }

            if (str_contains($query, 'GetMarketDrivenShippingStatus')) {
                return Http::response([
                    'data' => [
                        'shop' => [
                            'features' => ['marketDrivenShipping' => false],
                        ],
                    ],
                ], 200);
            }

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
        $this->assertSame(
            'gid://shopify/FulfillmentService/123',
            $shop->fulfillment_service_id
        );
        $this->assertSame('gid://shopify/Location/789', $shop->location_id);
        $this->assertSame('gid://shopify/DeliveryProfile/456', $shop->shipping_profile_id);
        $this->assertSame([], $result['data']['webhooks']);
        $this->assertSame('Carrier service registration was rejected', $result['data']['fallback_reason']);
        $this->assertTrue($result['data']['used_fallback_rate']);
        $this->assertSame('delivery_profile', $result['data']['shipping_mode']);
        Http::assertSentCount(5);
        Http::assertSent(fn (ClientRequest $request): bool =>
            str_contains(data_get($request->data(), 'query', ''), 'CreateDeliveryProfile')
            && data_get($request->data(), 'variables.profile.locationGroupsToCreate.0.locationsToAdd.0')
                === 'gid://shopify/Location/789'
        );
        Http::assertSent(fn (ClientRequest $request): bool =>
            str_contains(data_get($request->data(), 'query', ''), 'FindAppOwnedDtftaDeliveryProfile')
        );
        Http::assertNotSent(fn (ClientRequest $request): bool =>
            str_contains(data_get($request->data(), 'query', ''), 'marketUpdate')
        );
    }

    public function test_legacy_provisioning_replaces_saved_merchant_profile_before_syncing_app_profile(): void
    {
        $shop = Shop::create([
            'shop_domain' => 'legacy-profile-recovery.myshopify.com',
            'shopify_access_token' => encrypt('test-token'),
            'fulfillment_service_id' => 'gid://shopify/FulfillmentService/123',
            'location_id' => 'gid://shopify/Location/789',
            'shipping_profile_id' => 'gid://shopify/DeliveryProfile/merchant-123',
        ]);

        Http::fake(function (ClientRequest $request) {
            $query = data_get($request->data(), 'query', '');

            if (str_contains($query, 'GetMarketDrivenShippingStatus')) {
                return Http::response([
                    'data' => [
                        'shop' => [
                            'features' => ['marketDrivenShipping' => false],
                        ],
                    ],
                ], 200);
            }

            if (str_contains($query, 'GetSavedDeliveryProfileOwnership')) {
                return Http::response([
                    'data' => [
                        'deliveryProfile' => [
                            'id' => 'gid://shopify/DeliveryProfile/merchant-123',
                        ],
                        'deliveryProfiles' => [
                            'nodes' => [['id' => 'gid://shopify/DeliveryProfile/merchant-123']],
                            'pageInfo' => ['hasNextPage' => false],
                        ],
                    ],
                ], 200);
            }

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

            if (str_contains($query, 'FindAppOwnedDtftaDeliveryProfile')) {
                return Http::response([
                    'data' => [
                        'allProfiles' => [
                            'nodes' => [[
                                'id' => 'gid://shopify/DeliveryProfile/456',
                                'name' => 'DTFTA Shipping',
                            ]],
                            'pageInfo' => ['hasNextPage' => false],
                        ],
                        'merchantProfiles' => [
                            'nodes' => [],
                            'pageInfo' => ['hasNextPage' => false],
                        ],
                    ],
                ], 200);
            }

            if (str_contains($query, 'GetDeliveryProfile')) {
                return Http::response([
                    'data' => [
                        'node' => [
                            'id' => 'gid://shopify/DeliveryProfile/456',
                            'name' => 'DTFTA Shipping',
                            'profileLocationGroups' => [[
                                'locationGroup' => [
                                    'id' => 'gid://shopify/LocationGroup/789',
                                    'locations' => [
                                        'nodes' => [[
                                            'id' => 'gid://shopify/Location/789',
                                        ]],
                                    ],
                                ],
                                'locationGroupZones' => [
                                    'nodes' => [[
                                        'zone' => [
                                            'id' => 'gid://shopify/DeliveryZone/987',
                                            'name' => 'United States',
                                            'countries' => [[
                                                'code' => ['countryCode' => 'US'],
                                            ]],
                                        ],
                                        'methodDefinitions' => [
                                            'nodes' => [[
                                                'id' => 'gid://shopify/DeliveryMethodDefinition/222',
                                            ]],
                                        ],
                                    ]],
                                ],
                            ]],
                        ],
                    ],
                ], 200);
            }

            if (str_contains($query, 'SyncDeliveryProfileFlat')) {
                return Http::response([
                    'data' => [
                        'deliveryProfileUpdate' => [
                            'profile' => [
                                'id' => 'gid://shopify/DeliveryProfile/456',
                                'name' => 'DTFTA Shipping',
                                'profileLocationGroups' => [[
                                    'locationGroup' => [
                                        'id' => 'gid://shopify/LocationGroup/789',
                                        'locations' => [
                                            'nodes' => [[
                                                'id' => 'gid://shopify/Location/789',
                                                'name' => 'DTFTA',
                                            ]],
                                        ],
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

        $this->assertTrue($result['success']);
        $this->assertSame(
            'gid://shopify/DeliveryProfile/456',
            $shop->fresh()->shipping_profile_id
        );
        Http::assertSent(fn (ClientRequest $request): bool =>
            str_contains(data_get($request->data(), 'query', ''), 'SyncDeliveryProfileFlat')
            && data_get($request->data(), 'variables.id') === 'gid://shopify/DeliveryProfile/456'
            && data_get(
                $request->data(),
                'variables.profile.methodDefinitionsToDelete.0'
            ) === 'gid://shopify/DeliveryMethodDefinition/222'
        );
        Http::assertNotSent(fn (ClientRequest $request): bool =>
            str_contains(data_get($request->data(), 'query', ''), 'SyncDeliveryProfileFlat')
            && data_get($request->data(), 'variables.id') === 'gid://shopify/DeliveryProfile/merchant-123'
        );
        Http::assertNotSent(fn (ClientRequest $request): bool =>
            str_contains(data_get($request->data(), 'query', ''), 'CreateDeliveryProfile')
        );
        Http::assertNotSent(fn (ClientRequest $request): bool =>
            str_contains(
                data_get($request->data(), 'query', ''),
                '... on DeliveryCarrierCalculatedOptionDefinition'
            )
        );
    }

    public function test_market_driven_shop_gets_existing_us_market_shipping_option_without_legacy_profile(): void
    {
        $shop = Shop::create([
            'shop_domain' => 'market-shipping-test.myshopify.com',
            'shopify_access_token' => encrypt('test-token'),
            'shopify_scopes' => 'write_markets,write_shipping',
            'fulfillment_service_id' => 'gid://shopify/FulfillmentService/123',
            'location_id' => 'gid://shopify/Location/789',
        ]);

        Http::fake(function (ClientRequest $request) {
            $query = data_get($request->data(), 'query', '');

            if (str_contains($query, 'GetMarketDrivenShippingStatus')) {
                return Http::response([
                    'data' => [
                        'shop' => [
                            'features' => ['marketDrivenShipping' => true],
                        ],
                    ],
                ], 200);
            }

            if (str_contains($query, 'FindAppOwnedDtftaDeliveryProfile')) {
                return Http::response([
                    'data' => [
                        'allProfiles' => [
                            'nodes' => [],
                            'pageInfo' => ['hasNextPage' => false],
                        ],
                        'merchantProfiles' => [
                            'nodes' => [],
                            'pageInfo' => ['hasNextPage' => false],
                        ],
                    ],
                ], 200);
            }

            if (str_contains($query, 'GetActiveMarketsForDtftaShipping')) {
                return Http::response([
                    'data' => [
                        'markets' => [
                            'nodes' => [[
                                'id' => 'gid://shopify/Market/22',
                                'name' => 'United States',
                                'status' => 'ACTIVE',
                                'conditions' => [
                                    'regionsCondition' => [
                                        'regions' => [
                                            'nodes' => [[
                                                '__typename' => 'MarketRegionCountry',
                                                'code' => 'US',
                                                'currency' => ['currencyCode' => 'USD'],
                                            ]],
                                            'pageInfo' => ['hasNextPage' => false],
                                        ],
                                    ],
                                ],
                                'delivery' => [
                                    'shipping' => [
                                        'optionDefinitions' => [
                                            'nodes' => [],
                                            'pageInfo' => ['hasNextPage' => false],
                                        ],
                                    ],
                                ],
                            ]],
                            'pageInfo' => ['hasNextPage' => false],
                        ],
                    ],
                ], 200);
            }

            if (str_contains($query, 'AddDtftaShippingToMarket')) {
                return Http::response([
                    'data' => [
                        'marketUpdate' => [
                            'market' => ['id' => 'gid://shopify/Market/22'],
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

        $this->assertTrue($result['success']);
        $this->assertSame('market', $result['data']['shipping_mode']);
        $this->assertTrue($result['data']['market_shipping']['created']);
        $this->assertNull($shop->fresh()->shipping_profile_id);
        Http::assertSentCount(4);
        Http::assertSent(fn (ClientRequest $request): bool =>
            str_contains(data_get($request->data(), 'query', ''), 'AddDtftaShippingToMarket')
            && data_get($request->data(), 'variables.id') === 'gid://shopify/Market/22'
            && data_get(
                $request->data(),
                'variables.input.delivery.shipping.optionDefinitionsToCreate.0.weightBased.rateGroups.0.conditions.originLocationsToAdd.0'
            ) === 'gid://shopify/Location/789'
            && count(data_get(
                $request->data(),
                'variables.input.delivery.shipping.optionDefinitionsToCreate.0.weightBased.rateGroups.0.rates',
                []
            )) === 3
        );
        Http::assertNotSent(fn (ClientRequest $request): bool =>
            str_contains(data_get($request->data(), 'query', ''), 'CreateDeliveryProfile')
        );
    }

    public function test_market_driven_shipping_requires_markets_scopes_without_falling_back_to_delivery_profiles(): void
    {
        $shop = Shop::create([
            'shop_domain' => 'missing-market-scopes.myshopify.com',
            'shopify_access_token' => encrypt('test-token'),
            'shopify_scopes' => 'read_orders',
            'fulfillment_service_id' => 'gid://shopify/FulfillmentService/123',
            'location_id' => 'gid://shopify/Location/789',
        ]);

        Http::fake(fn () => Http::response([
            'data' => [
                'shop' => [
                    'features' => ['marketDrivenShipping' => true],
                ],
            ],
        ], 200));

        $result = (new ShopifyService())->provisionShopOnInstall(
            (int) $shop->id,
            'https://app.example.test'
        );

        $this->assertFalse($result['success']);
        $this->assertStringContainsString('Reauthorize the app', $result['message']);
        Http::assertSentCount(1);
        Http::assertNotSent(fn (ClientRequest $request): bool =>
            str_contains(data_get($request->data(), 'query', ''), 'CreateDeliveryProfile')
            || str_contains(data_get($request->data(), 'query', ''), 'marketUpdate')
        );
    }

    public function test_market_driven_app_profile_requires_write_shipping_scope_before_disabling_rates(): void
    {
        $shop = Shop::create([
            'shop_domain' => 'missing-write-shipping.myshopify.com',
            'shopify_access_token' => encrypt('test-token'),
            'shopify_scopes' => 'read_markets,write_markets,read_shipping',
            'fulfillment_service_id' => 'gid://shopify/FulfillmentService/123',
            'location_id' => 'gid://shopify/Location/789',
            'shipping_profile_id' => 'gid://shopify/DeliveryProfile/456',
        ]);

        Http::fake(function (ClientRequest $request) {
            $query = data_get($request->data(), 'query', '');

            if (str_contains($query, 'GetMarketDrivenShippingStatus')) {
                return Http::response([
                    'data' => [
                        'shop' => [
                            'features' => ['marketDrivenShipping' => true],
                        ],
                    ],
                ], 200);
            }

            if (str_contains($query, 'GetSavedDeliveryProfileOwnership')) {
                return Http::response([
                    'data' => [
                        'deliveryProfile' => ['id' => 'gid://shopify/DeliveryProfile/456'],
                        'deliveryProfiles' => [
                            'nodes' => [],
                            'pageInfo' => ['hasNextPage' => false],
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

        $this->assertFalse($result['success']);
        $this->assertStringContainsString('write_shipping scope', $result['message']);
        Http::assertSentCount(2);
        Http::assertNotSent(fn (ClientRequest $request): bool =>
            str_contains(data_get($request->data(), 'query', ''), 'DisableDtftaProfileUsRates')
            || str_contains(data_get($request->data(), 'query', ''), 'GetActiveMarketsForDtftaShipping')
        );
    }

    public function test_market_driven_shop_assigns_variants_to_app_owned_profile_without_market_duplicate(): void
    {
        $shop = Shop::create([
            'shop_domain' => 'market-variant-assignment.myshopify.com',
            'shopify_access_token' => encrypt('test-token'),
            'shopify_scopes' => 'read_markets,write_markets,write_shipping',
            'fulfillment_service_id' => 'gid://shopify/FulfillmentService/123',
            'location_id' => 'gid://shopify/Location/789',
            'shipping_profile_id' => 'gid://shopify/DeliveryProfile/legacy',
        ]);

        Http::fake(function (ClientRequest $request) {
            $query = data_get($request->data(), 'query', '');

            if (str_contains($query, 'GetMarketDrivenShippingStatus')) {
                return Http::response([
                    'data' => [
                        'shop' => [
                            'features' => ['marketDrivenShipping' => true],
                        ],
                    ],
                ], 200);
            }

            if (str_contains($query, 'GetSavedDeliveryProfileOwnership')) {
                return Http::response([
                    'data' => [
                        'deliveryProfile' => [
                            'id' => 'gid://shopify/DeliveryProfile/legacy',
                        ],
                        'deliveryProfiles' => [
                            'nodes' => [],
                            'pageInfo' => ['hasNextPage' => false],
                        ],
                    ],
                ], 200);
            }

            if (str_contains($query, 'AssignVariantsToDeliveryProfile')) {
                return Http::response([
                    'data' => [
                        'deliveryProfileUpdate' => [
                            'profile' => ['id' => 'gid://shopify/DeliveryProfile/legacy'],
                            'userErrors' => [],
                        ],
                    ],
                ], 200);
            }

            return Http::response([], 200);
        });

        $result = (new ShopifyService())->assignVariantsToDeliveryProfile(
            (int) $shop->id,
            (string) $shop->shipping_profile_id,
            ['gid://shopify/ProductVariant/456']
        );

        $this->assertTrue($result['success']);
        Http::assertSentCount(3);
        Http::assertSent(fn (ClientRequest $request): bool =>
            str_contains(data_get($request->data(), 'query', ''), 'AssignVariantsToDeliveryProfile')
            && data_get($request->data(), 'variables.id') === 'gid://shopify/DeliveryProfile/legacy'
            && data_get($request->data(), 'variables.profile.variantsToAssociate.0')
                === 'gid://shopify/ProductVariant/456'
        );
        Http::assertNotSent(fn (ClientRequest $request): bool =>
            str_contains(data_get($request->data(), 'query', ''), 'GetActiveMarketsForDtftaShipping')
            || str_contains(data_get($request->data(), 'query', ''), 'marketUpdate')
        );
    }

    public function test_legacy_variant_assignment_replaces_merchant_owned_profile_before_update(): void
    {
        $shop = Shop::create([
            'shop_domain' => 'legacy-variant-assignment.myshopify.com',
            'shopify_access_token' => encrypt('test-token'),
            'fulfillment_service_id' => 'gid://shopify/FulfillmentService/123',
            'location_id' => 'gid://shopify/Location/789',
            'shipping_profile_id' => 'gid://shopify/DeliveryProfile/merchant-123',
        ]);

        Http::fake(function (ClientRequest $request) {
            $query = data_get($request->data(), 'query', '');

            if (str_contains($query, 'GetMarketDrivenShippingStatus')) {
                return Http::response([
                    'data' => [
                        'shop' => [
                            'features' => ['marketDrivenShipping' => false],
                        ],
                    ],
                ], 200);
            }

            if (str_contains($query, 'GetSavedDeliveryProfileOwnership')) {
                return Http::response([
                    'data' => [
                        'deliveryProfile' => [
                            'id' => 'gid://shopify/DeliveryProfile/merchant-123',
                        ],
                        'deliveryProfiles' => [
                            'nodes' => [['id' => 'gid://shopify/DeliveryProfile/merchant-123']],
                            'pageInfo' => ['hasNextPage' => false],
                        ],
                    ],
                ], 200);
            }

            if (str_contains($query, 'FindAppOwnedDtftaDeliveryProfile')) {
                return Http::response([
                    'data' => [
                        'allProfiles' => [
                            'nodes' => [],
                            'pageInfo' => ['hasNextPage' => false],
                        ],
                        'merchantProfiles' => [
                            'nodes' => [],
                            'pageInfo' => ['hasNextPage' => false],
                        ],
                    ],
                ], 200);
            }

            if (str_contains($query, 'CreateDeliveryProfile')) {
                return Http::response([
                    'data' => [
                        'deliveryProfileCreate' => [
                            'profile' => [
                                'id' => 'gid://shopify/DeliveryProfile/app-456',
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

            if (str_contains($query, 'AssignVariantsToDeliveryProfile')) {
                return Http::response([
                    'data' => [
                        'deliveryProfileUpdate' => [
                            'profile' => ['id' => 'gid://shopify/DeliveryProfile/app-456'],
                            'userErrors' => [],
                        ],
                    ],
                ], 200);
            }

            return Http::response([], 200);
        });

        $result = (new ShopifyService())->assignVariantsToDeliveryProfile(
            (int) $shop->id,
            (string) $shop->shipping_profile_id,
            ['gid://shopify/ProductVariant/456']
        );

        $this->assertTrue($result['success']);
        $this->assertSame(
            'gid://shopify/DeliveryProfile/app-456',
            $shop->fresh()->shipping_profile_id
        );
        Http::assertSent(fn (ClientRequest $request): bool =>
            str_contains(data_get($request->data(), 'query', ''), 'AssignVariantsToDeliveryProfile')
            && data_get($request->data(), 'variables.id') === 'gid://shopify/DeliveryProfile/app-456'
        );
        Http::assertNotSent(fn (ClientRequest $request): bool =>
            str_contains(data_get($request->data(), 'query', ''), 'AssignVariantsToDeliveryProfile')
            && data_get($request->data(), 'variables.id') === 'gid://shopify/DeliveryProfile/merchant-123'
        );
    }

    public function test_delivery_profile_removal_refuses_merchant_owned_profile(): void
    {
        $shop = Shop::create([
            'shop_domain' => 'profile-removal-ownership.myshopify.com',
            'shopify_access_token' => encrypt('test-token'),
        ]);

        Http::fake(fn () => Http::response([
            'data' => [
                'deliveryProfile' => ['id' => 'gid://shopify/DeliveryProfile/merchant-123'],
                'deliveryProfiles' => [
                    'nodes' => [['id' => 'gid://shopify/DeliveryProfile/merchant-123']],
                    'pageInfo' => ['hasNextPage' => false],
                ],
            ],
        ], 200));

        $result = (new ShopifyService())->removeDeliveryProfile(
            (int) $shop->id,
            'gid://shopify/DeliveryProfile/merchant-123'
        );

        $this->assertFalse($result['success']);
        $this->assertSame(403, $result['status']);
        Http::assertSentCount(1);
        Http::assertNotSent(fn (ClientRequest $request): bool =>
            str_contains(data_get($request->data(), 'query', ''), 'RemoveDeliveryProfile')
        );
    }

    public function test_market_driven_install_uses_market_rates_and_disables_existing_app_profile_us_rates(): void
    {
        $shop = Shop::create([
            'shop_domain' => 'existing-app-profile-market.myshopify.com',
            'shopify_access_token' => encrypt('test-token'),
            'shopify_scopes' => 'read_markets,write_markets,write_shipping',
            'fulfillment_service_id' => 'gid://shopify/FulfillmentService/123',
            'location_id' => 'gid://shopify/Location/789',
            'shipping_profile_id' => 'gid://shopify/DeliveryProfile/456',
        ]);

        Http::fake(function (ClientRequest $request) {
            $query = data_get($request->data(), 'query', '');

            if (str_contains($query, 'GetMarketDrivenShippingStatus')) {
                return Http::response([
                    'data' => [
                        'shop' => [
                            'features' => ['marketDrivenShipping' => true],
                        ],
                    ],
                ], 200);
            }

            if (str_contains($query, 'GetSavedDeliveryProfileOwnership')) {
                return Http::response([
                    'data' => [
                        'deliveryProfile' => ['id' => 'gid://shopify/DeliveryProfile/456'],
                        'deliveryProfiles' => [
                            'nodes' => [],
                            'pageInfo' => ['hasNextPage' => false],
                        ],
                    ],
                ], 200);
            }

            if (str_contains($query, 'GetActiveMarketsForDtftaShipping')) {
                return Http::response($this->activeUsMarketResponse(), 200);
            }

            if (str_contains($query, 'AddDtftaShippingToMarket')) {
                return Http::response($this->marketUpdateResponse(), 200);
            }

            if (str_contains($query, 'GetDeliveryProfile')) {
                return Http::response($this->dtftaProfileDetailsResponse(), 200);
            }

            if (str_contains($query, 'DisableDtftaProfileUsRates')) {
                return Http::response($this->dtftaProfileUpdateResponse(), 200);
            }

            return Http::response([], 200);
        });

        $result = (new ShopifyService())->provisionShopOnInstall(
            (int) $shop->id,
            'https://app.example.test'
        );

        $this->assertTrue($result['success']);
        $this->assertSame('market', $result['data']['shipping_mode']);
        $this->assertTrue($result['data']['market_shipping']['created']);
        $this->assertSame('gid://shopify/DeliveryProfile/456', $shop->fresh()->shipping_profile_id);
        $this->assertSame('gid://shopify/LocationGroup/789', $shop->fresh()->delivery_location_group_id);
        Http::assertSentCount(6);
        Http::assertSent(fn (ClientRequest $request): bool =>
            str_contains(data_get($request->data(), 'query', ''), 'DisableDtftaProfileUsRates')
            && data_get($request->data(), 'variables.id') === 'gid://shopify/DeliveryProfile/456'
            && data_get(
                $request->data(),
                'variables.profile.methodDefinitionsToDelete.0'
            ) === 'gid://shopify/DeliveryMethodDefinition/222'
        );
        Http::assertSent(fn (ClientRequest $request): bool =>
            str_contains(data_get($request->data(), 'query', ''), 'AddDtftaShippingToMarket')
        );
    }

    public function test_market_failure_restores_existing_app_profile_rates_as_fallback(): void
    {
        $shop = Shop::create([
            'shop_domain' => 'market-failure-restores-profile.myshopify.com',
            'shopify_access_token' => encrypt('test-token'),
            'shopify_scopes' => 'read_markets,write_markets,write_shipping',
            'fulfillment_service_id' => 'gid://shopify/FulfillmentService/123',
            'location_id' => 'gid://shopify/Location/789',
            'shipping_profile_id' => 'gid://shopify/DeliveryProfile/456',
        ]);

        Http::fake(function (ClientRequest $request) {
            $query = data_get($request->data(), 'query', '');

            if (str_contains($query, 'GetMarketDrivenShippingStatus')) {
                return Http::response([
                    'data' => [
                        'shop' => [
                            'features' => ['marketDrivenShipping' => true],
                        ],
                    ],
                ], 200);
            }

            if (str_contains($query, 'GetSavedDeliveryProfileOwnership')) {
                return Http::response([
                    'data' => [
                        'deliveryProfile' => ['id' => 'gid://shopify/DeliveryProfile/456'],
                        'deliveryProfiles' => [
                            'nodes' => [],
                            'pageInfo' => ['hasNextPage' => false],
                        ],
                    ],
                ], 200);
            }

            if (str_contains($query, 'GetDeliveryProfile')) {
                return Http::response($this->dtftaProfileDetailsResponse(), 200);
            }

            if (str_contains($query, 'DisableDtftaProfileUsRates')) {
                return Http::response($this->dtftaProfileUpdateResponse(), 200);
            }

            if (str_contains($query, 'GetActiveMarketsForDtftaShipping')) {
                return Http::response([
                    'data' => [
                        'markets' => [
                            'nodes' => [],
                            'pageInfo' => ['hasNextPage' => false],
                        ],
                    ],
                ], 200);
            }

            if (str_contains($query, 'SyncDeliveryProfileFlat')) {
                return Http::response($this->dtftaProfileUpdateResponse(), 200);
            }

            return Http::response([], 200);
        });

        $result = (new ShopifyService())->provisionShopOnInstall(
            (int) $shop->id,
            'https://app.example.test'
        );

        $this->assertFalse($result['success']);
        $this->assertTrue($result['data']['fallback_profile_restored']);
        Http::assertSent(fn (ClientRequest $request): bool =>
            str_contains(data_get($request->data(), 'query', ''), 'SyncDeliveryProfileFlat')
        );
        Http::assertNotSent(fn (ClientRequest $request): bool =>
            str_contains(data_get($request->data(), 'query', ''), 'AddDtftaShippingToMarket')
        );
    }

    public function test_market_provisioning_refuses_to_disable_rates_for_a_multi_country_profile_zone(): void
    {
        $shop = Shop::create([
            'shop_domain' => 'multi-country-profile.myshopify.com',
            'shopify_access_token' => encrypt('test-token'),
            'shopify_scopes' => 'read_markets,write_markets,write_shipping',
            'fulfillment_service_id' => 'gid://shopify/FulfillmentService/123',
            'location_id' => 'gid://shopify/Location/789',
            'shipping_profile_id' => 'gid://shopify/DeliveryProfile/456',
        ]);
        $profileResponse = $this->dtftaProfileDetailsResponse();
        $profileResponse['data']['node']['profileLocationGroups'][0]['locationGroupZones']['nodes'][0]['zone']['countries'][] = [
            'code' => ['countryCode' => 'CA'],
        ];

        Http::fake(function (ClientRequest $request) use ($profileResponse) {
            $query = data_get($request->data(), 'query', '');

            if (str_contains($query, 'GetMarketDrivenShippingStatus')) {
                return Http::response([
                    'data' => [
                        'shop' => [
                            'features' => ['marketDrivenShipping' => true],
                        ],
                    ],
                ], 200);
            }

            if (str_contains($query, 'GetSavedDeliveryProfileOwnership')) {
                return Http::response([
                    'data' => [
                        'deliveryProfile' => ['id' => 'gid://shopify/DeliveryProfile/456'],
                        'deliveryProfiles' => [
                            'nodes' => [],
                            'pageInfo' => ['hasNextPage' => false],
                        ],
                    ],
                ], 200);
            }

            if (str_contains($query, 'GetDeliveryProfile')) {
                return Http::response($profileResponse, 200);
            }

            return Http::response([], 200);
        });

        $result = (new ShopifyService())->provisionShopOnInstall(
            (int) $shop->id,
            'https://app.example.test'
        );

        $this->assertFalse($result['success']);
        $this->assertStringContainsString('also covers other countries', $result['message']);
        Http::assertNotSent(fn (ClientRequest $request): bool =>
            str_contains(data_get($request->data(), 'query', ''), 'DisableDtftaProfileUsRates')
            || str_contains(data_get($request->data(), 'query', ''), 'GetActiveMarketsForDtftaShipping')
        );
    }

    public function test_market_driven_install_uses_market_rates_instead_of_syncing_a_merchant_owned_profile(): void
    {
        $shop = Shop::create([
            'shop_domain' => 'merchant-profile-market.myshopify.com',
            'shopify_access_token' => encrypt('test-token'),
            'shopify_scopes' => 'read_markets,write_markets,write_shipping',
            'fulfillment_service_id' => 'gid://shopify/FulfillmentService/123',
            'location_id' => 'gid://shopify/Location/789',
            'shipping_profile_id' => 'gid://shopify/DeliveryProfile/legacy',
        ]);

        Http::fake(function (ClientRequest $request) {
            $query = data_get($request->data(), 'query', '');

            if (str_contains($query, 'GetMarketDrivenShippingStatus')) {
                return Http::response([
                    'data' => [
                        'shop' => [
                            'features' => ['marketDrivenShipping' => true],
                        ],
                    ],
                ], 200);
            }

            if (str_contains($query, 'GetSavedDeliveryProfileOwnership')) {
                return Http::response([
                    'data' => [
                        'deliveryProfile' => ['id' => 'gid://shopify/DeliveryProfile/legacy'],
                        'deliveryProfiles' => [
                            'nodes' => [['id' => 'gid://shopify/DeliveryProfile/legacy']],
                            'pageInfo' => ['hasNextPage' => false],
                        ],
                    ],
                ], 200);
            }

            if (str_contains($query, 'GetActiveMarketsForDtftaShipping')) {
                return Http::response([
                    'data' => [
                        'markets' => [
                            'nodes' => [[
                                'id' => 'gid://shopify/Market/22',
                                'name' => 'United States',
                                'status' => 'ACTIVE',
                                'conditions' => [
                                    'regionsCondition' => [
                                        'regions' => [
                                            'nodes' => [[
                                                '__typename' => 'MarketRegionCountry',
                                                'code' => 'US',
                                                'currency' => ['currencyCode' => 'USD'],
                                            ]],
                                            'pageInfo' => ['hasNextPage' => false],
                                        ],
                                    ],
                                ],
                                'delivery' => [
                                    'shipping' => [
                                        'optionDefinitions' => [
                                            'nodes' => [],
                                            'pageInfo' => ['hasNextPage' => false],
                                        ],
                                    ],
                                ],
                            ]],
                            'pageInfo' => ['hasNextPage' => false],
                        ],
                    ],
                ], 200);
            }

            if (str_contains($query, 'AddDtftaShippingToMarket')) {
                return Http::response([
                    'data' => [
                        'marketUpdate' => [
                            'market' => ['id' => 'gid://shopify/Market/22'],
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

        $this->assertTrue($result['success']);
        $this->assertSame('market', $result['data']['shipping_mode']);
        Http::assertSent(fn (ClientRequest $request): bool =>
            str_contains(data_get($request->data(), 'query', ''), 'AddDtftaShippingToMarket')
        );
        Http::assertNotSent(fn (ClientRequest $request): bool =>
            str_contains(data_get($request->data(), 'query', ''), 'deliveryProfileUpdate')
        );
    }

    public function test_market_driven_install_recovers_an_unstored_app_profile_before_adding_market_rates(): void
    {
        $shop = Shop::create([
            'shop_domain' => 'orphaned-app-profile-market.myshopify.com',
            'shopify_access_token' => encrypt('test-token'),
            'shopify_scopes' => 'read_markets,write_markets,write_shipping',
            'fulfillment_service_id' => 'gid://shopify/FulfillmentService/123',
            'location_id' => 'gid://shopify/Location/789',
        ]);

        Http::fake(function (ClientRequest $request) {
            $query = data_get($request->data(), 'query', '');

            if (str_contains($query, 'GetMarketDrivenShippingStatus')) {
                return Http::response([
                    'data' => [
                        'shop' => [
                            'features' => ['marketDrivenShipping' => true],
                        ],
                    ],
                ], 200);
            }

            if (str_contains($query, 'FindAppOwnedDtftaDeliveryProfile')) {
                return Http::response([
                    'data' => [
                        'allProfiles' => [
                            'nodes' => [[
                                'id' => 'gid://shopify/DeliveryProfile/456',
                                'name' => 'DTFTA Shipping',
                            ]],
                            'pageInfo' => ['hasNextPage' => false],
                        ],
                        'merchantProfiles' => [
                            'nodes' => [],
                            'pageInfo' => ['hasNextPage' => false],
                        ],
                    ],
                ], 200);
            }

            if (str_contains($query, 'GetActiveMarketsForDtftaShipping')) {
                return Http::response($this->activeUsMarketResponse(), 200);
            }

            if (str_contains($query, 'AddDtftaShippingToMarket')) {
                return Http::response($this->marketUpdateResponse(), 200);
            }

            if (str_contains($query, 'GetDeliveryProfile')) {
                return Http::response($this->dtftaProfileDetailsResponse(), 200);
            }

            if (str_contains($query, 'DisableDtftaProfileUsRates')) {
                return Http::response($this->dtftaProfileUpdateResponse(), 200);
            }

            return Http::response([], 200);
        });

        $result = (new ShopifyService())->provisionShopOnInstall(
            (int) $shop->id,
            'https://app.example.test'
        );

        $this->assertTrue($result['success']);
        $this->assertSame('market', $result['data']['shipping_mode']);
        $this->assertTrue($result['data']['market_shipping']['created']);
        $this->assertSame('gid://shopify/DeliveryProfile/456', $shop->fresh()->shipping_profile_id);
        $this->assertSame('gid://shopify/LocationGroup/789', $shop->fresh()->delivery_location_group_id);
        Http::assertSentCount(6);
        Http::assertSent(fn (ClientRequest $request): bool =>
            str_contains(data_get($request->data(), 'query', ''), 'DisableDtftaProfileUsRates')
            && data_get($request->data(), 'variables.id') === 'gid://shopify/DeliveryProfile/456'
        );
        Http::assertSent(fn (ClientRequest $request): bool =>
            str_contains(data_get($request->data(), 'query', ''), 'AddDtftaShippingToMarket')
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

    private function activeUsMarketResponse(): array
    {
        return [
            'data' => [
                'markets' => [
                    'nodes' => [[
                        'id' => 'gid://shopify/Market/22',
                        'name' => 'United States',
                        'status' => 'ACTIVE',
                        'conditions' => [
                            'regionsCondition' => [
                                'regions' => [
                                    'nodes' => [[
                                        '__typename' => 'MarketRegionCountry',
                                        'code' => 'US',
                                        'currency' => ['currencyCode' => 'USD'],
                                    ]],
                                    'pageInfo' => ['hasNextPage' => false],
                                ],
                            ],
                        ],
                        'delivery' => [
                            'shipping' => [
                                'optionDefinitions' => [
                                    'nodes' => [],
                                    'pageInfo' => ['hasNextPage' => false],
                                ],
                            ],
                        ],
                    ]],
                    'pageInfo' => ['hasNextPage' => false],
                ],
            ],
        ];
    }

    private function marketUpdateResponse(): array
    {
        return [
            'data' => [
                'marketUpdate' => [
                    'market' => ['id' => 'gid://shopify/Market/22'],
                    'userErrors' => [],
                ],
            ],
        ];
    }

    private function dtftaProfileDetailsResponse(): array
    {
        return [
            'data' => [
                'node' => [
                    'id' => 'gid://shopify/DeliveryProfile/456',
                    'name' => 'DTFTA Shipping',
                    'profileLocationGroups' => [[
                        'locationGroup' => [
                            'id' => 'gid://shopify/LocationGroup/789',
                            'locations' => [
                                'nodes' => [[
                                    'id' => 'gid://shopify/Location/789',
                                    'name' => 'DTFTA Fulfillment Location',
                                ]],
                                'pageInfo' => ['hasNextPage' => false],
                            ],
                        ],
                        'locationGroupZones' => [
                            'nodes' => [[
                                'zone' => [
                                    'id' => 'gid://shopify/DeliveryZone/111',
                                    'name' => 'United States',
                                    'countries' => [[
                                        'code' => ['countryCode' => 'US'],
                                    ]],
                                ],
                                'methodDefinitions' => [
                                    'nodes' => [[
                                        'id' => 'gid://shopify/DeliveryMethodDefinition/222',
                                        'name' => 'Old Standard',
                                    ]],
                                    'pageInfo' => ['hasNextPage' => false],
                                ],
                            ]],
                            'pageInfo' => ['hasNextPage' => false],
                        ],
                    ]],
                ],
            ],
        ];
    }

    private function dtftaProfileUpdateResponse(): array
    {
        return [
            'data' => [
                'deliveryProfileUpdate' => [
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
        ];
    }
}
