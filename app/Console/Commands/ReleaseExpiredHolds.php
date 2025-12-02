<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Carbon;

class ReleaseExpiredHolds extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'holds:release';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Release expired and unused holds and return stock to availability';

    /**
     * Execute the console command.
     */
    public function handle()
    {
        $timestamp = Carbon::now()->timestamp;
        $batchSize = 100; // Process in chunks to avoid blocking Redis for too long
        $redisPrefix = config('database.redis.options.prefix') ? config('cache.prefix')  : '';

        $script = file_get_contents(resource_path('lua/ReleaseHolds.lua'));

        do {
            $released = Redis::eval($script, 1, "holds:expiry", $timestamp, $batchSize, $redisPrefix);

            if ($released > 0) {
                $this->info("Released {$released} expired holds.");
                Log::info("Released {$released} expired holds.");
            } else {
                $this->info("No more expired holds to release.");
                Log::info("No more expired holds to release.");
            }

            // If we processed a full batch, there might be more. Loop again.
        } while ($released == $batchSize);

        return Command::SUCCESS;
    }
}
