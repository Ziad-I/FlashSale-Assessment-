<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Redis;
use App\Models\Product;


class ProductTest extends FlashSaleTestCase
{
    public function test_get_product_returns_accurate_stock(): void
    {
        $response = $this->getJson("/api/products/{$this->product->id}");

        $response->assertStatus(200)
            ->assertJsonPath('id', $this->product->id)
            ->assertJsonPath('name', 'Flash Sale Product')
            ->assertJsonPath('price', '99.99')
            ->assertJsonPath('available', 10);
    }

    public function test_product_list_returns_all_products(): void
    {
        Product::create(['name' => 'Product 2', 'price' => 50.00, 'available' => 5]);
        Product::create(['name' => 'Product 3', 'price' => 75.00, 'available' => 8]);

        $response = $this->getJson("/api/products?per_page=10");

        $response->assertStatus(200)
            ->assertJsonCount(3, 'data');
    }

    public function test_product_cache_miss_hydrates_from_database(): void
    {
        // Clear the cache
        Redis::del("product:{$this->product->id}:available");

        $response = $this->getJson("/api/products/{$this->product->id}");

        $response->assertStatus(200)
            ->assertJsonPath('available', 10);

        // Verify cache was populated
        $cached = Redis::get("product:{$this->product->id}:available");
        $this->assertEquals(10, $cached);
    }

    public function test_product_stock_reflects_holds(): void
    {
        // Create a hold
        $holdResponse = $this->postJson('/api/holds', [
            'product_id' => $this->product->id,
            'qty' => 3,
        ]);
        $holdResponse->assertStatus(201);

        // Verify stock is reduced
        $response = $this->getJson("/api/products/{$this->product->id}");
        $response->assertStatus(200)
            ->assertJsonPath('available', 7);
    }
}
