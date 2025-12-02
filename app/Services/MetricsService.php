<?php

namespace App\Services;

use Illuminate\Support\Facades\Log;

/**
 * Metrics tracking service for flash-sale operations.
 * Tracks contention, retries, and webhook deduplication.
 *
 * All metrics are written to structured logs only.
 * Disable metrics by setting METRICS_ENABLED=false in .env or phpunit.xml
 */
class MetricsService
{
    /**
     * Check if metrics recording is enabled
     */
    private function isEnabled(): bool
    {
        return env('METRICS_ENABLED', true);
    }

    /**
     * Record a hold creation attempt
     */
    public function recordHoldAttempt(int $productId, int $qty, bool $success, int $attemptNumber = 1, ?string $reason = null): void
    {
        if (!$this->isEnabled()) {
            return;
        }

        Log::channel('metrics')->info('hold_attempt', [
            'product_id' => $productId,
            'qty' => $qty,
            'success' => $success,
            'attempt' => $attemptNumber,
            'reason' => $reason,
            'timestamp' => now()->toIso8601String(),
        ]);
    }

    /**
     * Record cache miss during hold creation
     */
    public function recordCacheMiss(int $productId, string $operation): void
    {
        if (!$this->isEnabled()) {
            return;
        }

        Log::channel('metrics')->info('cache_miss', [
            'product_id' => $productId,
            'operation' => $operation,
            'timestamp' => now()->toIso8601String(),
        ]);
    }

    /**
     * Record lock contention (when lock acquisition fails or times out)
     */
    public function recordLockContention(string $lockName, bool $acquired, ?int $waitTimeMs = null): void
    {
        if (!$this->isEnabled()) {
            return;
        }

        Log::channel('metrics')->info('lock_contention', [
            'lock_name' => $lockName,
            'acquired' => $acquired,
            'wait_time_ms' => $waitTimeMs,
            'timestamp' => now()->toIso8601String(),
        ]);
    }

    /**
     * Record order creation attempt
     */
    public function recordOrderAttempt(string $holdId, bool $success, ?string $reason = null): void
    {
        if (!$this->isEnabled()) {
            return;
        }

        Log::channel('metrics')->info('order_attempt', [
            'hold_id' => $holdId,
            'success' => $success,
            'reason' => $reason,
            'timestamp' => now()->toIso8601String(),
        ]);
    }

    /**
     * Record idempotency key deduplication (duplicate request)
     */
    public function recordIdempotencyDedupe(string $idempotencyKey, string $operation, bool $isDuplicate): void
    {
        if (!$this->isEnabled()) {
            return;
        }

        Log::channel('metrics')->info('idempotency_dedupe', [
            'idempotency_key' => $idempotencyKey,
            'operation' => $operation,
            'is_duplicate' => $isDuplicate,
            'timestamp' => now()->toIso8601String(),
        ]);
    }

    /**
     * Record payment webhook processing
     */
    public function recordWebhookProcessing(
        string $idempotencyKey,
        string $status,
        bool $isNewPayment,
        ?string $orderStatus = null,
        ?int $processingTimeMs = null
    ): void {
        if (!$this->isEnabled()) {
            return;
        }

        Log::channel('metrics')->info('webhook_processing', [
            'idempotency_key' => $idempotencyKey,
            'status' => $status,
            'is_new_payment' => $isNewPayment,
            'order_status' => $orderStatus,
            'processing_time_ms' => $processingTimeMs,
            'timestamp' => now()->toIso8601String(),
        ]);
    }

    /**
     * Record database transaction
     */
    public function recordDatabaseTransaction(string $operation, bool $success, ?int $durationMs = null, ?string $reason = null): void
    {
        if (!$this->isEnabled()) {
            return;
        }

        Log::channel('metrics')->info('db_transaction', [
            'operation' => $operation,
            'success' => $success,
            'duration_ms' => $durationMs,
            'reason' => $reason,
            'timestamp' => now()->toIso8601String(),
        ]);
    }

    /**
     * Record retry attempt
     */
    public function recordRetry(string $operation, int $attempt, bool $success, ?string $reason = null): void
    {
        if (!$this->isEnabled()) {
            return;
        }

        Log::channel('metrics')->info('retry', [
            'operation' => $operation,
            'attempt' => $attempt,
            'success' => $success,
            'reason' => $reason,
            'timestamp' => now()->toIso8601String(),
        ]);
    }

    /**
     * Clear all metrics (no-op since we use logs)
     */
    public function clearMetrics(): void
    {
        Log::channel('metrics')->info('metrics_cleared', [
            'timestamp' => now()->toIso8601String(),
        ]);
    }
}
