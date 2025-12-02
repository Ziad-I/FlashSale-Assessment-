<?php


namespace App\Services;


use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Facades\File;
use App\Support\RedisKeys;
use Carbon\Carbon;


class HoldService
{
    private int $holdTTL;
    private ?string $createHoldSha = null;
    private string $createHoldScript;


    public function __construct(int $holdTTL = 120)
    {
        $this->holdTTL = $holdTTL;

        // Load the Lua script from resources once during construction
        $path = resource_path('lua/CreateHold.lua');
        if (!File::exists($path)) {
            throw new \RuntimeException("Lua script not found at: {$path}");
        }

        $this->createHoldScript = File::get($path);

        // Attempt to load script into Redis script cache (returns sha)
        try {
            $this->createHoldSha = Redis::script('load', [$this->createHoldScript]);
        } catch (\Throwable $e) {
            // If script load fails, we'll fallback to EVAL when needed
            $this->createHoldSha = null;
        }
    }


    /**
     * Attempt to create a hold by executing the Lua script.
     * Returns int codes as the Lua originally returned (-2, -1, 1)
     */
    public function attemptHold(int $productId, int $qty, string $holdId, Carbon $createdAt, Carbon $expiresAt): int
    {
        $keys = [
            RedisKeys::productAvailable($productId),
            RedisKeys::holdKey($holdId),
            RedisKeys::holdsExpiry(),
        ];

        $args = [
            $qty,
            $holdId,
            $productId,
            $createdAt->toIso8601String(),
            $expiresAt->timestamp,
        ];

        // Try using cached SHA first
        if ($this->createHoldSha) {
            try {
                $result = Redis::evalsha($this->createHoldSha, count($keys), ...array_merge($keys, $args));
                return (int) $result;
            } catch (\Throwable $e) {
                // Could be NOSCRIPT or other error; fall through to EVAL
            }
        }

        // Fallback to EVAL with the full script
        $result = Redis::eval($this->createHoldScript, count($keys), ...array_merge($keys, $args));

        return (int) $result;
    }


    public function getHoldTTL(): int
    {
        return $this->holdTTL;
    }
}
