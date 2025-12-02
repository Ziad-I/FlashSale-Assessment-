<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Product;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Redis;
use App\Http\Requests\StoreProductRequest;
use App\Http\Requests\UpdateProductRequest;
use App\Http\Resources\ProductResource;
use App\Support\RedisKeys;

class ProductController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $perPage = (int) $request->query('per_page', 5);
        $products = Product::orderBy('created_at', 'desc')->paginate($perPage);

        // Collect ids for pipeline
        $ids = $products->pluck('id')->values()->all();

        // Prepare available keys
        $keys = array_map(fn($id) => RedisKeys::productAvailable($id), $ids);

        // Pipeline Redis GETs to avoid N+1
        $availableResults = Redis::pipeline(function ($pipe) use ($keys) {
            foreach ($keys as $key) {
                $pipe->get($key);
            }
        });

        $missingItems = [];

        foreach ($ids as $index => $id) {
            $product = $products->items()[$index];
            $cachedStock = $availableResults[$index] ?? null;


            if ($cachedStock !== null) {
                $product->available = (int) $cachedStock;
            } else {
                // Cache miss: record to populate Redis later using DB value
                $missingItems[RedisKeys::productAvailable($id)] = $product->available;
            }
        }

        // Self-healing: Bulk populate missing keys in Redis
        if (!empty($missingItems)) {
            Redis::mset($missingItems);
        }

        return response()->json(
            ProductResource::collection($products)->response()->getData(true)
        );
    }

    public function store(StoreProductRequest $request): JsonResponse
    {
        $product = Product::create($request->validated());

        Redis::set(RedisKeys::productAvailable($product->id), $product->available);

        return response()->json([
            'message' => 'Product created',
            'data' => $product,
        ], 201);
    }

    /**
     * Display the specified resource.
     */
    public function show(Product $product): JsonResponse
    {
        $cachedAvailable = Redis::get(RedisKeys::productAvailable($product->id));

        if ($cachedAvailable !== null) {
            $product->available = (int) $cachedAvailable;
        } else {
            Redis::set(RedisKeys::productAvailable($product->id), $product->available);
        }

        return response()->json(new ProductResource($product));
    }

    public function update(UpdateProductRequest $request, Product $product): JsonResponse
    {
        $product->update($request->validated());

        Redis::set(RedisKeys::productAvailable($product->id), $product->available);

        return response()->json([
            'message' => 'Product updated',
            'data' => $product,
        ]);
    }


    public function destroy(Product $product): JsonResponse
    {
        $product->delete();

        Redis::del(RedisKeys::productAvailable($product->id));

        return response()->json([
            'message' => 'Product deleted',
        ], 200);
    }
}
