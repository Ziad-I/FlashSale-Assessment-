<?php

namespace Tests\Feature;

use App\Models\Payment;
use App\Models\Order;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\Redis;

class PaymentWebhookTest extends FlashSaleTestCase
{
    public function test_payment_webhook_success_marks_order_as_paid(): void
    {
        $holdResponse = $this->postJson('/api/holds', [
            'product_id' => $this->product->id,
            'qty' => 2,
        ]);

        $holdId = $holdResponse->json('hold_id');
        $idempotencyKey = Str::uuid()->toString();

        $this->postJson('/api/orders', [
            'hold_id' => $holdId,
        ], [
            'Idempotency-Key' => $idempotencyKey,
        ]);

        $response = $this->postJson('/api/payments/webhook', [
            'status' => 'success',
        ], [
            'Idempotency-Key' => $idempotencyKey,
        ]);

        $response->assertStatus(201);

        $order = Order::where('idempotency_key', $idempotencyKey)->first();
        $this->assertEquals('paid', $order->status);

        $this->assertDatabaseHas('payments', [
            'idempotency_key' => $idempotencyKey,
            'status' => 'success',
        ]);
    }

    public function test_payment_webhook_failure_cancels_order(): void
    {
        $holdResponse = $this->postJson('/api/holds', [
            'product_id' => $this->product->id,
            'qty' => 2,
        ]);

        $holdId = $holdResponse->json('hold_id');
        $idempotencyKey = Str::uuid()->toString();

        $this->postJson('/api/orders', [
            'hold_id' => $holdId,
        ], [
            'Idempotency-Key' => $idempotencyKey,
        ]);

        $response = $this->postJson('/api/payments/webhook', [
            'status' => 'failure',
        ], [
            'Idempotency-Key' => $idempotencyKey,
        ]);

        $response->assertStatus(201);

        $order = Order::where('idempotency_key', $idempotencyKey)->first();
        $this->assertEquals('cancelled', $order->status);

        // Stock should be released
        $available = Redis::get("product:{$this->product->id}:available");
        $this->assertEquals(10, $available);
    }

    public function test_payment_webhook_requires_idempotency_key(): void
    {
        $response = $this->postJson('/api/payments/webhook', [
            'status' => 'success',
        ]);

        $response->assertStatus(400)
            ->assertJsonPath('message', 'Idempotency-Key header required');
    }

    public function test_payment_webhook_idempotency_returns_same_payment(): void
    {
        $holdResponse = $this->postJson('/api/holds', [
            'product_id' => $this->product->id,
            'qty' => 2,
        ]);

        $holdId = $holdResponse->json('hold_id');
        $idempotencyKey = Str::uuid()->toString();

        $this->postJson('/api/orders', [
            'hold_id' => $holdId,
        ], [
            'Idempotency-Key' => $idempotencyKey,
        ]);

        $response1 = $this->postJson('/api/payments/webhook', [
            'status' => 'success',
        ], [
            'Idempotency-Key' => $idempotencyKey,
        ]);

        $paymentId1 = $response1->json('id');

        // Duplicate webhook
        $response2 = $this->postJson('/api/payments/webhook', [
            'status' => 'success',
        ], [
            'Idempotency-Key' => $idempotencyKey,
        ]);

        $paymentId2 = $response2->json('id');

        $this->assertEquals($paymentId1, $paymentId2);
        $this->assertCount(1, Payment::where('idempotency_key', $idempotencyKey)->get());
    }

    public function test_payment_webhook_before_order_request(): void
    {
        // Simulate webhook arriving before order creation
        $idempotencyKey = Str::uuid()->toString();

        $response = $this->postJson('/api/payments/webhook', [
            'status' => 'success',
        ], [
            'Idempotency-Key' => $idempotencyKey,
        ]);

        // Should succeed and create payment
        $response->assertStatus(201);

        $this->assertDatabaseHas('payments', [
            'idempotency_key' => $idempotencyKey,
            'status' => 'success',
        ]);
    }

    public function test_payment_webhook_invalid_status(): void
    {
        $response = $this->postJson('/api/payments/webhook', [
            'status' => 'invalid_status',
        ], [
            'Idempotency-Key' => Str::uuid()->toString(),
        ]);

        $response->assertStatus(422);
    }
}
