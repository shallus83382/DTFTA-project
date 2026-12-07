<?php

namespace Tests\Feature;

use App\Models\CustomProduct;
use App\Models\CustomProductVariant;
use App\Models\Shop;
use App\Services\CreateShopifyCustomProductService;
use App\Services\ShopifyService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Mockery;
use Tests\TestCase;

class CreateShopifyCustomProductFinalizeTest extends TestCase
{
    use RefreshDatabase;

    public function test_finalize_uses_current_shopify_variants_instead_of_stale_local_variant_ids(): void
    {
        $shop = Shop::create([
            'shop_domain' => 'finalize-profile-test.myshopify.com',
            'shopify_access_token' => encrypt('test-token'),
        ]);
        $product = CustomProduct::create([
            'shop_id' => $shop->id,
            'title' => 'Published product',
            'shopify_product_id' => 'gid://shopify/Product/123',
        ]);
        CustomProductVariant::create([
            'custom_product_id' => $product->id,
            'shopify_variant_id' => 'gid://shopify/ProductVariant/stale',
        ]);

        $variants = [
            [
                'id' => 'gid://shopify/ProductVariant/456',
                'inventoryItem' => ['id' => 'gid://shopify/InventoryItem/456'],
            ],
            [
                'id' => 'gid://shopify/ProductVariant/789',
                'inventoryItem' => ['id' => 'gid://shopify/InventoryItem/789'],
            ],
        ];
        $variantIds = array_column($variants, 'id');

        $shopifyService = Mockery::mock(ShopifyService::class);
        $shopifyService->shouldReceive('getProductVariantsByProductId')
            ->once()
            ->with((int) $shop->id, 'gid://shopify/Product/123')
            ->andReturn([
                'success' => true,
                'data' => ['variants' => $variants],
            ]);
        $shopifyService->shouldReceive('assignVariantsToDeliveryProfile')
            ->once()
            ->with((int) $shop->id, '', $variantIds)
            ->andReturn([
                'success' => true,
                'data' => ['id' => 'gid://shopify/DeliveryProfile/100'],
            ]);
        $shopifyService->shouldReceive('getFulfillmentServiceLocationId')
            ->once()
            ->with((int) $shop->id)
            ->andReturn([
                'success' => true,
                'data' => ['location_id' => 'gid://shopify/Location/200'],
            ]);
        $shopifyService->shouldReceive('assignVariantsToInventoryLocation')
            ->once()
            ->with((int) $shop->id, $variants, 'gid://shopify/Location/200')
            ->andReturn([
                'success' => true,
                'data' => ['assignments' => []],
            ]);

        $response = (new CreateShopifyCustomProductService($shopifyService))->publishFinalize(
            Request::create('/publish-finalize', 'POST', [
                'custom_product_id' => $product->id,
            ]),
            (int) $shop->id
        );

        $this->assertSame(200, $response->getStatusCode());
        $this->assertTrue(json_decode($response->getContent(), true)['success']);
    }
}
