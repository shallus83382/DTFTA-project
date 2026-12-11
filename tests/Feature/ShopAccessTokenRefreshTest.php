<?php

namespace Tests\Feature;

use App\Models\Shop;
use App\Services\AppSignatureVerifier;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class ShopAccessTokenRefreshTest extends TestCase
{
    use RefreshDatabase;

    public function test_signed_refresh_validates_and_updates_only_the_shop_access_token(): void
    {
        config(['services.shopify.api_version' => '2026-10']);

        $shop = Shop::create([
            'shop_domain' => 'token-refresh-test.myshopify.com',
            'shopify_access_token' => encrypt('old-token'),
            'fulfillment_service_id' => 'gid://shopify/FulfillmentService/1',
            'location_id' => 'gid://shopify/Location/1',
            'status' => 'active',
        ]);

        Http::fake([
            'https://token-refresh-test.myshopify.com/admin/api/*' => Http::response([
                'data' => [
                    'shop' => [
                        'myshopifyDomain' => $shop->shop_domain,
                    ],
                ],
            ]),
        ]);

        $this->mock(AppSignatureVerifier::class)
            ->shouldReceive('verify')
            ->once()
            ->andReturn(true);

        $response = $this->postJson('/api/v1/shops/token-refresh', [
            'shop_domain' => $shop->shop_domain,
            'shopify_access_token' => 'current-token',
        ], [
            'X-Shop' => $shop->shop_domain,
            'X-App-Timestamp' => (string) now()->valueOf(),
            'X-App-Signature' => 'test-signature',
        ]);

        $response->assertOk()
            ->assertJsonPath('success', true);

        Http::assertSent(fn (ClientRequest $request): bool =>
            str_contains(
                $request->url(),
                '/admin/api/2026-10/graphql.json'
            )
        );

        $updatedShop = $shop->fresh();
        $this->assertSame('current-token', decrypt($updatedShop->shopify_access_token));
        $this->assertSame('gid://shopify/FulfillmentService/1', $updatedShop->fulfillment_service_id);
        $this->assertSame('gid://shopify/Location/1', $updatedShop->location_id);
    }

    public function test_invalid_shopify_token_does_not_replace_the_saved_token(): void
    {
        $shop = Shop::create([
            'shop_domain' => 'token-refresh-invalid.myshopify.com',
            'shopify_access_token' => encrypt('saved-token'),
            'status' => 'active',
        ]);

        Http::fake([
            'https://token-refresh-invalid.myshopify.com/admin/api/*' => Http::response([
                'errors' => 'Invalid API access token',
            ], 401),
        ]);

        $this->mock(AppSignatureVerifier::class)
            ->shouldReceive('verify')
            ->once()
            ->andReturn(true);

        $response = $this->postJson('/api/v1/shops/token-refresh', [
            'shop_domain' => $shop->shop_domain,
            'shopify_access_token' => 'invalid-token',
        ], [
            'X-Shop' => $shop->shop_domain,
            'X-App-Timestamp' => (string) now()->valueOf(),
            'X-App-Signature' => 'test-signature',
        ]);

        $response->assertUnauthorized();
        $this->assertSame('saved-token', decrypt($shop->fresh()->shopify_access_token));
    }
}
