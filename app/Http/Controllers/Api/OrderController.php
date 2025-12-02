<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use App\Http\Requests\StoreOrderRequest;
use App\Services\MetricsService;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Facades\Log;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Product;
use App\Support\RedisKeys;

class OrderController extends Controller
{
    private MetricsService $metricsService;

    public function __construct(MetricsService $metricsService)
    {
        $this->metricsService = $metricsService;
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(StoreOrderRequest $request)
    {
        $idempotencyKey = $request->header('Idempotency-Key');
        if (!$idempotencyKey) {
            return response()->json(['message' => 'Idempotency-Key header required'], 400);
        }

        $existing = Order::where('idempotency_key', $idempotencyKey)->first();
        if ($existing) {
            $this->metricsService->recordIdempotencyDedupe($idempotencyKey, 'order', true);
            return response()->json($existing, 200);
        }

        $this->metricsService->recordIdempotencyDedupe($idempotencyKey, 'order', false);

        $holdId = $request->input('hold_id');
        $lockStartTime = microtime(true);

        $lock = Cache::lock(RedisKeys::holdLock($holdId), 10);
        $acquired = $lock->get();

        if (!$acquired) {
            $lockWaitTime = (int) ((microtime(true) - $lockStartTime) * 1000);
            $this->metricsService->recordLockContention(RedisKeys::holdLock($holdId), false, $lockWaitTime);
            $this->metricsService->recordOrderAttempt($holdId, false, 'lock_timeout');
            Log::channel('contention')->warning('order_lock_failed', [
                'hold_id' => $holdId,
                'idempotency_key' => $idempotencyKey,
                'wait_time_ms' => $lockWaitTime,
                'timestamp' => now()->toIso8601String(),
            ]);
            return response()->json(['message' => 'Could not acquire lock, please retry'], 423);
        }

        $lockWaitTime = (int) ((microtime(true) - $lockStartTime) * 1000);
        $this->metricsService->recordLockContention(RedisKeys::holdLock($holdId), true, $lockWaitTime);

        try {
            $txStartTime = microtime(true);
            $hold = Redis::hgetall(RedisKeys::holdKey($holdId));
            if (empty($hold)) {
                $this->metricsService->recordOrderAttempt($holdId, false, 'hold_not_found');
                return response()->json(['message' => 'Hold not found'], 404);
            }

            if (isset($hold['used']) && intval($hold['used']) === 1) {
                $this->metricsService->recordOrderAttempt($holdId, false, 'hold_already_used');
                return response()->json(['message' => 'Hold already used'], 409);
            }

            $now = Carbon::now();
            $expiresAt = Carbon::createFromTimestamp($hold['expires_at']);
            if ($now->greaterThanOrEqualTo($expiresAt)) {
                $this->metricsService->recordOrderAttempt($holdId, false, 'hold_expired');
                return response()->json(['message' => 'Hold expired'], 410);
            }

            $order = DB::transaction(function () use ($idempotencyKey, $holdId, $hold) {
                $product = Product::find($hold['product_id']);

                $order = Order::create([
                    'hold_id' => $holdId,
                    'product_id' => $hold['product_id'],
                    'idempotency_key' => $idempotencyKey,
                    'qty' => $hold['qty'],
                    'amount' => $hold['qty'] * $product->price,
                    'status' => 'pending'
                ]);

                $payment = Payment::where('idempotency_key', $idempotencyKey)->first();

                if ($payment) {
                    if ($payment->status === 'success') {
                        $order->status = 'paid';
                        $order->save();

                        $product->decrement('available', $hold['qty']);

                        $payment->order_id = $order->id;
                        $payment->save();
                    } elseif ($payment->status === 'failure') {
                        $order->status = 'cancelled';
                        $order->save();

                        $payment->order_id = $order->id;
                        $payment->save();

                        // increment cached available since order is cancelled
                        Redis::incrby(RedisKeys::productAvailable($product->id), $hold['qty']);
                    }
                }

                DB::afterCommit(function () use ($holdId) {
                    try {
                        Redis::del(RedisKeys::holdKey($holdId));
                        Redis::zrem(RedisKeys::holdsExpiry(), $holdId);
                        Redis::hset(RedisKeys::holdKey($holdId), 'used', 1);
                    } catch (\Throwable $e) {
                        Log::warning('Post-commit Redis cleanup failed', ['hold_id' => $holdId, 'error' => $e->getMessage()]);
                    }
                });

                return $order;
            });

            $txDuration = (int) ((microtime(true) - $txStartTime) * 1000);
            $this->metricsService->recordDatabaseTransaction('order_creation', true, $txDuration);
            $this->metricsService->recordOrderAttempt($holdId, true);

            return response()->json($order, 201);
        } catch (\Exception $e) {
            $this->metricsService->recordOrderAttempt($holdId, false, $e->getMessage());
            $this->metricsService->recordDatabaseTransaction('order_creation', false, null, $e->getMessage());
            Log::error('Order creation failed: ' . $e->getMessage());
            return response()->json(['message' => 'Internal Server Error'], 500);
        } finally {
            // release only if we actually acquired the lock
            if (!empty($acquired)) {
                try {
                    $lock->release();
                } catch (\Throwable $releaseException) {
                    Log::warning('Failed to release lock', ['lock' => RedisKeys::holdLock($holdId), 'error' => $releaseException->getMessage()]);
                }
            }
        }
    }
}
