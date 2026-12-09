<?php

namespace Tests\Unit;

use App\Models\Product;
use App\Models\ProductVariant;
use App\Services\CreateShopifyCustomProductService;
use App\Services\ShopifyService;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;
use ReflectionMethod;
use Tests\TestCase;

class CreateShopifyCustomProductPriceTest extends TestCase
{
    public function test_retail_price_overrides_all_colors_for_the_selected_size_only(): void
    {
        $variants = collect([
            $this->variant(1, 'Black', 'S', '12.00'),
            $this->variant(2, 'Black', 'M', '13.00'),
            $this->variant(3, 'White', 'M', '14.00'),
            $this->variant(4, 'White', 'S', '15.00'),
        ]);
        $context = $this->buildPayloadContext([
            'selectedColor' => 'black',
            'selectedSize' => 'M',
            'retailPrice' => '24.99',
        ], $variants);

        $pricesByVariant = collect($context['variants'])
            ->mapWithKeys(fn (array $variant) => [$variant['db_variant_id'] => $variant['price']]);

        $this->assertSame('12.00', (string) $pricesByVariant[1]);
        $this->assertSame('24.99', $pricesByVariant[2]);
        $this->assertSame('24.99', $pricesByVariant[3]);
        $this->assertSame('15.00', (string) $pricesByVariant[4]);
    }

    public function test_retail_price_rejects_a_size_not_in_the_product(): void
    {
        $this->expectException(ValidationException::class);

        $this->buildPayloadContext([
            'selectedColor' => 'black',
            'selectedSize' => 'XL',
            'retailPrice' => '24.99',
        ], collect([$this->variant(1, 'Black', 'M', '13.00')]));
    }

    public function test_only_selected_variant_skus_are_included_in_the_publish_payload(): void
    {
        $context = $this->buildPayloadContext([
            'selectedVariantSkus' => ['TEST-White-M'],
        ], collect([
            $this->variant(1, 'Black', 'S', '12.00'),
            $this->variant(2, 'White', 'M', '14.00'),
        ]));

        $this->assertSame(['TEST-White-M'], array_column($context['variants'], 'sku'));
        $this->assertSame([
            ['name' => 'Color', 'values' => ['White']],
            ['name' => 'Size', 'values' => ['M']],
        ], $context['payload']['options']);
    }

    public function test_selected_variant_skus_must_match_an_active_product_variant(): void
    {
        $this->expectException(ValidationException::class);

        $this->buildPayloadContext([
            'selectedVariantSkus' => ['NOT-A-PRODUCT-SKU'],
        ], collect([$this->variant(1, 'Black', 'M', '13.00')]));
    }

    private function buildPayloadContext(array $validated, Collection $variants): array
    {
        $product = new Product;
        $product->id = 10;
        $product->title = 'Test shirt';
        $product->price = '12.00';
        $product->setRelation('variants', $variants);
        $product->setRelation('printAreas', collect());

        $method = new ReflectionMethod(
            CreateShopifyCustomProductService::class,
            'buildShopifyPayloadContext'
        );
        $method->setAccessible(true);

        return $method->invoke(
            new CreateShopifyCustomProductService(new ShopifyService),
            Request::create('/', 'POST', ['artworkUrls' => []]),
            $validated,
            $product,
            1,
            $variants
        );
    }

    private function variant(int $id, string $color, string $size, string $price): ProductVariant
    {
        $variant = new ProductVariant([
            'color' => $color,
            'size' => $size,
            'price' => $price,
            'sku' => "TEST-{$color}-{$size}",
        ]);
        $variant->id = $id;

        return $variant;
    }
}
