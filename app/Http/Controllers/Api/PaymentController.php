<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\MetricsService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use App\Http\Requests\PaymentWebhookRequest;
use Illuminate\Support\Facades\Log;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Product;
use App\Support\RedisKeys;

class PaymentController extends Controller
{
    private MetricsService $metricsService;

    public function __construct(MetricsService $metricsService)
    {
        $this->metricsService = $metricsService;
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(PaymentWebhookRequest $request)
    {
        $idempotencyKey = $request->header('Idempotency-Key');
        if (!$idempotencyKey) {
            return response()->json(['message' => 'Idempotency-Key header required'], 400);
        }

        $status = $request->input('status');
        $payload = $request->input('payload', []);

        try {
            $webhookStartTime = microtime(true);
            $payment = DB::transaction(function () use ($idempotencyKey, $status, $payload) {
                $payment = Payment::where('idempotency_key', $idempotencyKey)->first();

                if ($payment) {
                    // Already processed - return existing payment
                    $this->metricsService->recordWebhookProcessing($idempotencyKey, $status, false, null, null);
                    return $payment;
                }

                $payment = Payment::create([
                    'idempotency_key' => $idempotencyKey,
                    'status' => $status,
                    'payload' => $payload,
                    'processed_at' => now(),
                ]);

                $order = Order::where('idempotency_key', $idempotencyKey)->first();
                $orderStatus = null;

                if (!$order) {
                    // Webhook arrived before order creation — still record payment
                    $this->metricsService->recordWebhookProcessing($idempotencyKey, $status, true, null, null);
                    return $payment;
                }

                $payment->order_id = $order->id;

                if ($status === 'success') {
                    $order->status = 'paid';
                    $order->save();
                    $orderStatus = 'paid';

                    Product::where('id', $order->product_id)->decrement('available', $order->qty);
                } elseif ($status === 'failure') {
                    $order->status = 'cancelled';
                    $order->save();
                    $orderStatus = 'cancelled';

                    Redis::incrby(RedisKeys::productAvailable($order->product_id), $order->qty);
                }

                $payment->save();

                // Defer Redis hold cleanup until after DB commit.
                DB::afterCommit(function () use ($order) {
                    try {
                        Redis::del(RedisKeys::holdKey($order->hold_id));
                        Redis::zrem(RedisKeys::holdsExpiry(), $order->hold_id);
                    } catch (\Throwable $e) {
                        Log::warning('Failed to cleanup hold after payment', ['hold_id' => $order->hold_id, 'error' => $e->getMessage()]);
                    }
                });

                $this->metricsService->recordWebhookProcessing($idempotencyKey, $status, true, $orderStatus, null);

                return $payment;
            });

            $webhookDuration = (int) ((microtime(true) - $webhookStartTime) * 1000);

            Log::channel('webhook')->info('webhook_processed', [
                'idempotency_key' => $idempotencyKey,
                'status' => $status,
                'order_id' => $payment->order_id,
                'duration_ms' => $webhookDuration,
                'timestamp' => now()->toIso8601String(),
            ]);

            return response()->json($payment, 201);
        } catch (\Exception $e) {
            Log::channel('webhook')->error('Error processing payment webhook: ' . $e->getMessage(), [
                'idempotency_key' => $idempotencyKey,
                'exception_message' => $e->getMessage(),
                'timestamp' => now()->toIso8601String(),
            ]);
            return response()->json(['message' => 'Internal Server Error'], 500);
        }
    }
}
