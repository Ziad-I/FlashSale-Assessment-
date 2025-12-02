<?php

namespace Tests\Feature;

use App\Models\Order;
use App\Models\Payment;
use App\Models\Product;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\Redis;

class EndToEndTest extends FlashSaleTestCase
{
    public function test_complete_flash_sale_flow(): void
    {
        // 1. Get product
        $productResponse = $this->getJson("/api/products/{$this->product->id}");
        $productResponse->assertStatus(200)
            ->assertJsonPath('available', 10);

        // 2. Create hold
        $holdResponse = $this->postJson('/api/holds', [
            'product_id' => $this->product->id,
            'qty' => 4,
        ]);
        $holdResponse->assertStatus(201);
        $holdId = $holdResponse->json('hold_id');

        // 3. Verify stock reduced
        $productResponse = $this->getJson("/api/products/{$this->product->id}");
        $productResponse->assertJsonPath('available', 6);

        // 4. Create order
        $idempotencyKey = Str::uuid()->toString();
        $orderResponse = $this->postJson('/api/orders', [
            'hold_id' => $holdId,
        ], [
            'Idempotency-Key' => $idempotencyKey,
        ]);
        $orderResponse->assertStatus(201)
            ->assertJsonPath('status', 'pending')
            ->assertJsonPath('qty', '4');

        $amount = $orderResponse->json('amount');
        $this->assertEqualsWithDelta(399.96, (float)$amount, 0.01);

        // 5. Process payment
        $paymentResponse = $this->postJson('/api/payments/webhook', [
            'status' => 'success',
            'payload' => ['transaction_id' => 'txn_123'],
        ], [
            'Idempotency-Key' => $idempotencyKey,
        ]);
        $paymentResponse->assertStatus(201);

        // 6. Verify final state
        $order = Order::where('idempotency_key', $idempotencyKey)->first();
        $this->assertEquals('paid', $order->status);
        $this->assertEquals($this->product->id, $order->product_id);
        $this->assertEquals(4, $order->qty);

        $payment = Payment::where('idempotency_key', $idempotencyKey)->first();
        $this->assertEquals('success', $payment->status);

        // Stock should be permanently reduced
        $finalProduct = Product::find($this->product->id);
        $this->assertEquals(6, $finalProduct->available);
    }

    public function test_complete_failed_payment_flow(): void
    {
        // 1. Create hold
        $holdResponse = $this->postJson('/api/holds', [
            'product_id' => $this->product->id,
            'qty' => 3,
        ]);
        $holdId = $holdResponse->json('hold_id');

        // 2. Create order
        $idempotencyKey = Str::uuid()->toString();
        $orderResponse = $this->postJson('/api/orders', [
            'hold_id' => $holdId,
        ], [
            'Idempotency-Key' => $idempotencyKey,
        ]);
        $orderResponse->assertStatus(201);

        // 3. Payment fails
        $paymentResponse = $this->postJson('/api/payments/webhook', [
            'status' => 'failure',
            'payload' => ['reason' => 'insufficient_funds'],
        ], [
            'Idempotency-Key' => $idempotencyKey,
        ]);
        $paymentResponse->assertStatus(201);

        // 4. Verify order is cancelled and stock is released
        $order = Order::where('idempotency_key', $idempotencyKey)->first();
        $this->assertEquals('cancelled', $order->status);

        // Stock should be back to original
        $available = Redis::get("product:{$this->product->id}:available");
        $this->assertEquals(10, $available);
    }
}
