<?php

namespace Tests\Feature;

use App\Models\Product;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Redis;
use Tests\TestCase;
use Carbon\Carbon;

abstract class FlashSaleTestCase extends TestCase
{
    use RefreshDatabase;

    protected Product $product;
    protected int $holdTtl;

    protected function setUp(): void
    {
        parent::setUp();
        Redis::flushDb();

        $this->product = Product::create([
            'name' => 'Flash Sale Product',
            'price' => 99.99,
            'available' => 10,
        ]);

        $this->holdTtl = 120;
    }

    protected function tearDown(): void
    {
        // Reset any fake time set by tests
        Carbon::setTestNow();
        parent::tearDown();
    }
}
