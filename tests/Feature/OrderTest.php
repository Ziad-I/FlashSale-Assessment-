<?php

namespace Tests\Feature;

use App\Models\Order;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\Redis;
use Carbon\Carbon;

class OrderTest extends FlashSaleTestCase
{
    public function test_create_order_from_valid_hold(): void
    {
        $holdResponse = $this->postJson('/api/holds', [
            'product_id' => $this->product->id,
            'qty' => 2,
        ]);

        $holdId = $holdResponse->json('hold_id');
        $idempotencyKey = Str::uuid()->toString();

        $response = $this->postJson('/api/orders', [
            'hold_id' => $holdId,
        ], [
            'Idempotency-Key' => $idempotencyKey,
        ]);

        $response->assertStatus(201)
            ->assertJsonPath('hold_id', $holdId)
            ->assertJsonPath('status', 'pending')
            ->assertJsonPath('qty', '2');

        $this->assertDatabaseHas('orders', [
            'hold_id' => $holdId,
            'status' => 'pending',
            'idempotency_key' => $idempotencyKey,
        ]);
    }

    public function test_create_order_requires_idempotency_key(): void
    {
        $holdResponse = $this->postJson('/api/holds', [
            'product_id' => $this->product->id,
            'qty' => 2,
        ]);

        $holdId = $holdResponse->json('hold_id');

        $response = $this->postJson('/api/orders', [
            'hold_id' => $holdId,
        ]);

        $response->assertStatus(400)
            ->assertJsonPath('message', 'Idempotency-Key header required');
    }

    public function test_create_order_idempotency_returns_same_order(): void
    {
        $holdResponse = $this->postJson('/api/holds', [
            'product_id' => $this->product->id,
            'qty' => 2,
        ]);

        $holdId = $holdResponse->json('hold_id');
        $idempotencyKey = Str::uuid()->toString();

        $response1 = $this->postJson('/api/orders', [
            'hold_id' => $holdId,
        ], [
            'Idempotency-Key' => $idempotencyKey,
        ]);

        $order1Id = $response1->json('id');

        // Second request with same idempotency key
        $response2 = $this->postJson('/api/orders', [
            'hold_id' => $holdId,
        ], [
            'Idempotency-Key' => $idempotencyKey,
        ]);

        $this->assertEquals($order1Id, $response2->json('id'));
        $this->assertCount(1, Order::where('idempotency_key', $idempotencyKey)->get());
    }

    public function test_create_order_fails_with_nonexistent_hold(): void
    {
        $response = $this->postJson('/api/orders', [
            'hold_id' => Str::uuid()->toString(),
        ], [
            'Idempotency-Key' => Str::uuid()->toString(),
        ]);

        $response->assertStatus(404)
            ->assertJsonPath('message', 'Hold not found');
    }

    public function test_create_order_fails_with_expired_hold(): void
    {
        $now = Carbon::now();
        Carbon::setTestNow($now);

        $holdResponse = $this->postJson('/api/holds', [
            'product_id' => $this->product->id,
            'qty' => 2,
        ]);

        $holdResponse->assertStatus(201);
        $holdId = $holdResponse->json('hold_id');

        // Move time forward past TTL
        Carbon::setTestNow($now->copy()->addSeconds(200));

        // Now attempt to create an order using the expired hold
        $response = $this->postJson('/api/orders', [
            'hold_id' => $holdId,
        ], [
            'Idempotency-Key' => (string) Str::uuid(),
        ]);

        $response->assertStatus(410)
            ->assertJsonPath('message', 'Hold expired');

        // Ensure expiry job releases stock (command should use now()->timestamp or accept timestamp arg)
        $this->artisan('holds:release')->assertExitCode(0);

        // Optional: ensure stock was released
        $available = Redis::get("product:{$this->product->id}:available");
        $this->assertEquals(10, (int)$available);

        Carbon::setTestNow();
    }

    public function test_create_order_fails_when_hold_already_used(): void
    {
        $holdResponse = $this->postJson('/api/holds', [
            'product_id' => $this->product->id,
            'qty' => 2,
        ]);

        $holdId = $holdResponse->json('hold_id');
        $idempotencyKey1 = Str::uuid()->toString();

        // First order
        $this->postJson('/api/orders', [
            'hold_id' => $holdId,
        ], [
            'Idempotency-Key' => $idempotencyKey1,
        ]);

        // Second order with same hold
        $response = $this->postJson('/api/orders', [
            'hold_id' => $holdId,
        ], [
            'Idempotency-Key' => Str::uuid()->toString(),
        ]);

        $response->assertStatus(409)
            ->assertJsonPath('message', 'Hold already used');
    }

    public function test_order_requires_hold_id(): void
    {
        $response = $this->postJson('/api/orders', [], [
            'Idempotency-Key' => Str::uuid()->toString(),
        ]);

        $response->assertStatus(422);
    }

    public function test_order_amount_calculated_correctly(): void
    {
        $holdResponse = $this->postJson('/api/holds', [
            'product_id' => $this->product->id,
            'qty' => 3,
        ]);

        $holdId = $holdResponse->json('hold_id');
        $idempotencyKey = Str::uuid()->toString();

        $response = $this->postJson('/api/orders', [
            'hold_id' => $holdId,
        ], [
            'Idempotency-Key' => $idempotencyKey,
        ]);

        // 3 * 99.99 = 299.97
        $amount = $response->json('amount');
        $this->assertEqualsWithDelta(299.97, (float)$amount, 0.01);
    }
}
