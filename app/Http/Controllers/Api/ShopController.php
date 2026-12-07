<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use App\Models\Shop;
use App\Services\ShopifyService;
use App\Services\AppSignatureVerifier;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\Rule;
use Illuminate\Support\Facades\Log;

class ShopController extends Controller
{
    public function __construct(private ShopifyService $shopifyService)
    {
    }

    public function refreshAccessTokenSigned(Request $request)
    {
        $shopDomain = strtolower(trim((string) $request->header('X-Shop', '')));
        $payloadShopDomain = strtolower(trim((string) $request->input('shop_domain', '')));
        $timestamp = (string) $request->header('X-App-Timestamp', '');
        $signature = (string) $request->header('X-App-Signature', '');

        if (
            $shopDomain === ''
            || $shopDomain !== $payloadShopDomain
            || !preg_match('/^[a-z0-9][a-z0-9-]*\.myshopify\.com$/D', $shopDomain)
        ) {
            return response()->json([
                'success' => false,
                'message' => 'Invalid shop domain.',
            ], 422);
        }

        $timestampMilliseconds = ctype_digit($timestamp) ? (int) $timestamp : 0;
        if (
            $timestampMilliseconds === 0
            || abs((int) floor(microtime(true) * 1000) - $timestampMilliseconds) > 300000
            || !app(AppSignatureVerifier::class)->verify(
                $request,
                $timestamp,
                $signature,
                AppSignatureVerifier::MODE_TIMESTAMP_PLUS_PAYLOAD_VARIANTS
            )
        ) {
            return response()->json([
                'success' => false,
                'message' => 'Invalid or expired request signature.',
            ], 401);
        }

        $validated = $request->validate([
            'shopify_access_token' => ['required', 'string', 'max:2048'],
        ]);

        $shop = Shop::where('shop_domain', $shopDomain)
            ->orderByDesc('id')
            ->first();

        if (!$shop || $shop->status !== 'active') {
            return response()->json([
                'success' => false,
                'message' => 'Active store record not found.',
            ], 404);
        }

        try {
            $version = (string) config('services.shopify.api_version', '2025-10');
            $shopifyResponse = Http::withHeaders([
                'X-Shopify-Access-Token' => $validated['shopify_access_token'],
            ])
                ->acceptJson()
                ->timeout(15)
                ->post("https://{$shopDomain}/admin/api/{$version}/graphql.json", [
                    'query' => '{ shop { myshopifyDomain } }',
                ]);
        } catch (\Throwable $e) {
            Log::warning('Shopify token refresh validation request failed.', [
                'shop_id' => $shop->id,
                'error' => $e->getMessage(),
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Could not validate the current Shopify session.',
            ], 502);
        }

        $returnedShop = strtolower((string) data_get(
            $shopifyResponse->json(),
            'data.shop.myshopifyDomain',
            ''
        ));

        if (
            !$shopifyResponse->successful()
            || !empty(data_get($shopifyResponse->json(), 'errors'))
            || $returnedShop !== $shopDomain
        ) {
            Log::warning('Shopify rejected the current app session during token refresh.', [
                'shop_id' => $shop->id,
                'shopify_status' => $shopifyResponse->status(),
            ]);

            return response()->json([
                'success' => false,
                'message' => 'The current Shopify session could not be validated. Reauthorize the app and try again.',
            ], $shopifyResponse->status() === 401 ? 401 : 422);
        }

        $shop->forceFill([
            'shopify_access_token' => encrypt($validated['shopify_access_token']),
        ])->save();

        return response()->json([
            'success' => true,
            'message' => 'Shopify access token refreshed.',
        ]);
    }

    /**
     * POST /api/v1/shops
     * Creates or updates a shop record based on the provided shop_domain.
     * Expects JSON body with shop_domain, shopify_access_token, shopify_scopes, fulfillment_service_id, location_id, status, installed_at.
     */
    public function store(Request $request)
    {
        $shopDomain = trim((string) $request->input('shop_domain', ''));
        $existingShop = $shopDomain !== ''
            ? Shop::where('shop_domain', $shopDomain)->first()
            : null;

        $validated = $request->validate([
            'shop_domain' => 'required|string|max:255',
            'store_id' => [
                'nullable',
                'string',
                'max:255',
                Rule::unique('shops', 'store_id')->ignore($existingShop?->id),
            ],
            'name' => 'nullable|string|max:255',
            'email' => 'nullable|email|max:255',
            'domain' => 'nullable|string|max:255',
            'shop_owner' => 'nullable|string|max:255',
            'shopify_access_token' => 'nullable|string',
            'shopify_scopes' => 'nullable|string',
            'fulfillment_service_id' => 'nullable|string|max:255',
            'location_id' => 'nullable|string|max:255',
            'status' => 'nullable|in:active,inactive,suspended,uninstalled',
            'installed_at' => 'nullable|date',
        ]);

        $wasExisting = $existingShop !== null;

        $shop = Shop::updateOrCreate(
            [
                'shop_domain' => $validated['shop_domain'],
            ],
            [
                'store_id' => $validated['store_id'] ?? null,
                'name' => $validated['name'] ?? null,
                'email' => $validated['email'] ?? null,
                'domain' => $validated['domain'] ?? null,
                'shop_owner' => $validated['shop_owner'] ?? null,
                'shopify_access_token' => !empty($validated['shopify_access_token'])
                    ? encrypt($validated['shopify_access_token'])
                    : null,

                'shopify_scopes' => $validated['shopify_scopes'] ?? '',

                'shopify_api_version' => config('services.shopify.api_version', '2025-10'),
                'shopify_webhook_api_version' => config('services.shopify.webhook_api_version', '2026-04'),

                'fulfillment_service_id' => $validated['fulfillment_service_id'] ?? null,
                'location_id' => $validated['location_id'] ?? null,

                'status' => $validated['status'] ?? 'active',

                'installed_at' => $validated['installed_at'] ?? now(),
                'uninstalled_at' => null,
            ]
        );

        $fulfillmentProvision = null;
        if (
            $shop->status === 'active'
            && !empty($shop->shopify_access_token)
            && empty($shop->fulfillment_service_id)
        ) {
            $fulfillmentProvision = $this->shopifyService->ensureFulfillmentServiceAndLocation((int) $shop->id, config('app.url'));
            if (!($fulfillmentProvision['success'] ?? false)) {
                Log::warning('Fulfillment provisioning failed after shop store', [
                    'shop_id' => $shop->id,
                    'shop_domain' => $shop->shop_domain,
                    'result' => $fulfillmentProvision,
                ]);
            } else {
                $shop = $shop->fresh();
            }
        }

        return response()->json([
            'success' => true,
            'message' => $wasExisting ? 'Shop record updated successfully.' : 'Shop record created successfully.',
            'data' => $shop,
            'fulfillment_provisioning' => $fulfillmentProvision,
        ], $wasExisting ? 200 : 201);
    }
    /**
     * GET /api/v1/shops/{shop_domain}
     * Retrieves a shop record by its shop_domain, including its partner profile if it exists.
     */
    public function show($shop_domain)
    {
        $data = Shop::where('shop_domain', $shop_domain)->with('partnerProfile')->first();

        if (!$data) {
            return response()->json([
                'success' => false,
                'message' => 'Shop record not found.',
                'data' => null
            ], 404);
        }

        return response()->json([
            'success' => true,
            'message' => 'Shop record retrieved successfully.',
            'data' => $data
        ]);
    }

    /**
     * DELETE /api/v1/shops/{shop_domain}
     * Deletes a shop record by its shop_domain.
     */
    public function destroy($shop_domain)
    {
        $shop = Shop::where('shop_domain', $shop_domain)->first();
        if ($shop) {
            $shop->delete();
            return response()->json([
                'success' => true,
                'message' => 'Shop record deleted successfully.'
            ]);
        } else {
            return response()->json([
                'success' => false,
                'message' => 'Shop record not found.'
            ], 404);
        }
    }
    /** Get all shops */
    public function index()
    {
        $shops = Shop::get();   
        return response()->json([
            'success' => true,
            'message' => 'Shops retrieved successfully.',
            'data' => $shops
        ]);
    }

    /**
     * PUT /api/v1/shops/{shop_domain}
     * Update an existing shop by domain.
     */
    public function update(Request $request, $shop_domain)
    {
        $shop = Shop::where('shop_domain', $shop_domain)->first();

        if (!$shop) {
            return response()->json([
                'success' => false,
                'message' => 'Shop record not found.'
            ], 404);
        }

        $validated = $request->validate([
            'store_id' => 'nullable|string|max:255|unique:shops,store_id,' . $shop->id,
            'name' => 'nullable|string|max:255',
            'email' => 'nullable|email|max:255',
            'domain' => 'nullable|string|max:255',
            'shop_owner' => 'nullable|string|max:255',
            'shopify_access_token' => 'nullable|string',
            'shopify_scopes' => 'nullable|string',
            'fulfillment_service_id' => 'nullable|string|max:255',
            'location_id' => 'nullable|string|max:255',
            'status' => 'nullable|in:active,inactive,suspended,uninstalled',
            'installed_at' => 'nullable|date',
            'uninstalled_at' => 'nullable|date',
        ]);

        $updateData = [];
        if (array_key_exists('shopify_access_token', $validated)) {
            $updateData['shopify_access_token'] = !empty($validated['shopify_access_token'])
                ? encrypt($validated['shopify_access_token'])
                : null;
        }
        if (array_key_exists('shopify_scopes', $validated)) {
            $updateData['shopify_scopes'] = $validated['shopify_scopes'];
        }
        foreach (['store_id', 'name', 'email', 'domain', 'shop_owner', 'fulfillment_service_id', 'location_id', 'status', 'installed_at', 'uninstalled_at'] as $field) {
            if (array_key_exists($field, $validated)) {
                $updateData[$field] = $validated[$field];
            }
        }

        if (!empty($updateData)) {
            $shop->update($updateData);
        }

        return response()->json([
            'success' => true,
            'message' => 'Shop record updated successfully.',
            'data' => $shop->fresh()
        ]);
    }
}
