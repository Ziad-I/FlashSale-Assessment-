<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Redis;
use Carbon\Carbon;

class HoldTest extends FlashSaleTestCase
{
    public function test_create_hold_succeeds_with_available_stock(): void
    {
        $now = Carbon::now();
        Carbon::setTestNow($now);

        $response = $this->postJson('/api/holds', [
            'product_id' => $this->product->id,
            'qty' => 5,
        ]);

        $response->assertStatus(201)
            ->assertJsonStructure(['hold_id', 'expires_at']);

        $holdId = $response->json('hold_id');
        $expiresAt = Carbon::parse($response->json('expires_at'));

        $this->assertNotNull($holdId);
        $this->assertNotEmpty($expiresAt);

        $this->assertTrue($expiresAt->isFuture());
        $this->assertEquals($now->copy()->addSeconds($this->holdTtl)->timestamp, $expiresAt->timestamp);

        // Verify hold exists in Redis
        $hold = Redis::hgetall("hold:{$holdId}");
        $this->assertNotEmpty($hold);
        $this->assertEquals($this->product->id, $hold['product_id']);
        $this->assertEquals(5, $hold['qty']);

        $expiryScore = Redis::zscore("holds:expiry", $holdId);
        $this->assertEquals((float)$expiresAt->timestamp, (float)$expiryScore);
    }

    public function test_create_hold_fails_with_insufficient_stock(): void
    {
        $response = $this->postJson('/api/holds', [
            'product_id' => $this->product->id,
            'qty' => 15,
        ]);

        $response->assertStatus(409)
            ->assertJsonPath('error', 'Insufficient stock');
    }

    public function test_create_hold_reduces_available_stock(): void
    {
        $this->postJson('/api/holds', [
            'product_id' => $this->product->id,
            'qty' => 3,
        ]);

        $available = Redis::get("product:{$this->product->id}:available");
        $this->assertEquals(7, $available);
    }

    public function test_multiple_holds_consume_stock_correctly(): void
    {
        $this->postJson('/api/holds', [
            'product_id' => $this->product->id,
            'qty' => 3,
        ]);

        $this->postJson('/api/holds', [
            'product_id' => $this->product->id,
            'qty' => 4,
        ]);

        $available = Redis::get("product:{$this->product->id}:available");
        $this->assertEquals(3, $available);
    }

    public function test_hold_has_expiration_time(): void
    {
        // Freeze time to make assertions deterministic
        $now = Carbon::parse('2025-01-01 08:00:00');
        Carbon::setTestNow($now);

        $response = $this->postJson('/api/holds', [
            'product_id' => $this->product->id,
            'qty' => 2,
        ]);

        $response->assertStatus(201);

        $expiresAt = Carbon::parse($response->json('expires_at'));
        $this->assertEquals($now->copy()->addSeconds($this->holdTtl)->timestamp, $expiresAt->timestamp);
    }

    public function test_hold_with_nonexistent_product_fails(): void
    {
        $response = $this->postJson('/api/holds', [
            'product_id' => 99999,
            'qty' => 5,
        ]);

        $response->assertStatus(422);
    }

    public function test_hold_with_zero_qty_fails(): void
    {
        $response = $this->postJson('/api/holds', [
            'product_id' => $this->product->id,
            'qty' => 0,
        ]);

        $response->assertStatus(422);
    }

    public function test_hold_requires_product_id_and_qty(): void
    {
        $response = $this->postJson('/api/holds', []);

        $response->assertStatus(422);
    }
}
