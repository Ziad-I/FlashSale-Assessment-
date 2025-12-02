<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\StoreHoldRequest;
use App\Models\Product;
use App\Services\MetricsService;
use App\Services\HoldService;
use App\Support\RedisKeys;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Carbon\Carbon;

class HoldController extends Controller
{

    private MetricsService $metricsService;
    private HoldService $holdService;

    public function __construct(MetricsService $metricsService, HoldService $holdService)
    {
        $this->metricsService = $metricsService;
        $this->holdService = $holdService;
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(StoreHoldRequest $request): JsonResponse
    {
        $productId = $request->input('product_id');
        $qty = $request->input('qty');


        $holdId = (string) Str::uuid();
        $now = Carbon::now();
        $expiresAt = $now->copy()->addSeconds($this->holdService->getHoldTTL());

        // Attempt to create hold via HoldService (Lua script)
        $result = $this->holdService->attemptHold($productId, $qty, $holdId, $now, $expiresAt);

        // Handle Cache Miss (Key didn't exist in Redis)
        if ($result === -2) {
            $this->metricsService->recordCacheMiss($productId, 'hold_creation');

            // Hydrate cache from DB
            $product = Product::find($productId);
            if (!$product) {
                return response()->json(['error' => 'Product not found'], 404);
            }

            // Set the key if it doesn't exist (NX)
            Redis::setnx(RedisKeys::productAvailable($productId), $product->available);

            // Retry the hold attempt once
            $this->metricsService->recordRetry('hold_creation', 2, false, 'cache_miss');
            $result = $this->holdService->attemptHold($productId, $qty, $holdId, $now, $expiresAt);
            $this->metricsService->recordRetry('hold_creation', 2, $result === 1, null);
        }

        if ($result === -1) {
            $this->metricsService->recordHoldAttempt($productId, $qty, false, 1, 'insufficient_stock');
            Log::channel('contention')->warning('hold_creation_failed', [
                'product_id' => $productId,
                'qty' => $qty,
                'reason' => 'insufficient_stock',
                'available' => Redis::get(RedisKeys::productAvailable($productId)),
                'timestamp' => now()->toIso8601String(),
            ]);
            return response()->json(['error' => 'Insufficient stock'], 409);
        }

        if ($result === 1) {
            $this->metricsService->recordHoldAttempt($productId, $qty, true, 1);
            return response()->json([
                'hold_id' => $holdId,
                'expires_at' => $expiresAt->toIso8601String(),
            ], 201);
        }

        $this->metricsService->recordHoldAttempt($productId, $qty, false, 1, 'lua_script_error');
        return response()->json(['error' => 'Unable to create hold'], 500);
    }
}
