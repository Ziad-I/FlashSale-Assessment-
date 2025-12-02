<?php

namespace Tests\Feature;

use App\Models\Order;
use App\Models\Payment;
use Carbon\Carbon;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\Redis;

class ConcurrencyTest extends FlashSaleTestCase
{
    public function test_multiple_holds_dont_oversell(): void
    {
        // Simulate concurrent holds
        $holds = [];
        for ($i = 0; $i < 5; $i++) {
            $response = $this->postJson('/api/holds', [
                'product_id' => $this->product->id,
                'qty' => 2,
            ]);
            $this->assertEquals(201, $response->status());
            $holds[] = $response->json('hold_id');
        }

        // All 5 holds for 2 items each should succeed (10 items total)
        $this->assertCount(5, $holds);

        // Next hold should fail (would need 11th item)
        $response = $this->postJson('/api/holds', [
            'product_id' => $this->product->id,
            'qty' => 1,
        ]);
        $response->assertStatus(409);

        // Available should be 0
        $available = Redis::get("product:{$this->product->id}:available");
        $this->assertEquals(0, $available);
    }

    public function test_order_creation_race_condition(): void
    {
        $holdResponse = $this->postJson('/api/holds', [
            'product_id' => $this->product->id,
            'qty' => 1,
        ]);

        $holdId = $holdResponse->json('hold_id');

        $idempotencyKey1 = Str::uuid()->toString();
        $idempotencyKey2 = Str::uuid()->toString();

        // First order should succeed
        $response1 = $this->postJson('/api/orders', [
            'hold_id' => $holdId,
        ], [
            'Idempotency-Key' => $idempotencyKey1,
        ]);
        $this->assertEquals(201, $response1->status());

        // Second order should fail (hold already used)
        $response2 = $this->postJson('/api/orders', [
            'hold_id' => $holdId,
        ], [
            'Idempotency-Key' => $idempotencyKey2,
        ]);
        $response2->assertStatus(409);
    }

    public function test_order_creation_with_concurrent_payments(): void
    {
        $holdResponse = $this->postJson('/api/holds', [
            'product_id' => $this->product->id,
            'qty' => 2,
        ]);

        $holdId = $holdResponse->json('hold_id');
        $idempotencyKey = Str::uuid()->toString();

        // Create order
        $orderResponse = $this->postJson('/api/orders', [
            'hold_id' => $holdId,
        ], [
            'Idempotency-Key' => $idempotencyKey,
        ]);

        $this->assertEquals(201, $orderResponse->status());

        // Process payment
        $paymentResponse = $this->postJson('/api/payments/webhook', [
            'status' => 'success',
        ], [
            'Idempotency-Key' => $idempotencyKey,
        ]);

        $this->assertEquals(201, $paymentResponse->status());

        // Verify final state
        $order = Order::where('idempotency_key', $idempotencyKey)->first();
        $this->assertEquals('paid', $order->status);

        $payment = Payment::where('idempotency_key', $idempotencyKey)->first();
        $this->assertEquals('success', $payment->status);
        $this->assertEquals($order->id, $payment->order_id);
    }

    public function test_webhook_out_of_order_safety(): void
    {
        // Scenario: Payment webhook arrives before order is created

        $holdResponse = $this->postJson('/api/holds', [
            'product_id' => $this->product->id,
            'qty' => 2,
        ]);

        $holdId = $holdResponse->json('hold_id');
        $idempotencyKey = Str::uuid()->toString();

        // Webhook arrives first
        $webhookResponse = $this->postJson('/api/payments/webhook', [
            'status' => 'success',
            'payload' => ['transaction_id' => '12345'],
        ], [
            'Idempotency-Key' => $idempotencyKey,
        ]);

        $this->assertEquals(201, $webhookResponse->status());

        // Order is created after webhook
        $orderResponse = $this->postJson('/api/orders', [
            'hold_id' => $holdId,
        ], [
            'Idempotency-Key' => $idempotencyKey,
        ]);

        $this->assertEquals(201, $orderResponse->status());

        // Final order should be marked as paid (from webhook)
        $order = Order::where('idempotency_key', $idempotencyKey)->first();
        $this->assertEquals('paid', $order->status);
    }
}
