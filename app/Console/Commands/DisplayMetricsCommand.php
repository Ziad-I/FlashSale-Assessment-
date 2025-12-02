<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;

class DisplayMetricsCommand extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'metrics:display {--json : Output as JSON} {--hours=1 : Hours back to analyze}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Display flash-sale metrics including contention, retries, and webhook deduplication';

    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        try {
            $hours = (int) $this->option('hours');
            $logPath = storage_path('logs/metrics.log');

            if (!file_exists($logPath)) {
                $this->error('Metrics log file not found: ' . $logPath);
                return 1;
            }

            $metrics = $this->parseMetricsLog($logPath, $hours);

            if ($this->option('json')) {
                $this->line(json_encode($metrics, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
            } else {
                $this->displayMetricsTable($metrics);
            }

            return 0;
        } catch (\Exception $e) {
            $this->error('Error retrieving metrics: ' . $e->getMessage());
            return 1;
        }
    }

    private function parseMetricsLog(string $logPath, int $hours): array
    {
        $cutoffTime = now()->subHours($hours);
        $events = [];

        $handle = fopen($logPath, 'r');
        if (!$handle) {
            throw new \Exception("Cannot open log file: {$logPath}");
        }

        while (($line = fgets($handle)) !== false) {
            $decoded = json_decode($line, true);
            if (!$decoded) {
                continue;
            }

            // Parse the timestamp
            $timestamp = isset($decoded['datetime']) ? strtotime($decoded['datetime']) : null;
            if (!$timestamp || $timestamp < $cutoffTime->timestamp) {
                continue;
            }

            $context = $decoded['context'] ?? [];
            $level = $decoded['level'] ?? 'unknown';
            $message = $decoded['message'] ?? 'unknown';

            $events[] = [
                'level' => $level,
                'message' => $message,
                'context' => $context,
                'timestamp' => $timestamp,
            ];
        }
        fclose($handle);

        return $this->aggregateMetrics($events);
    }

    private function aggregateMetrics(array $events): array
    {
        $aggregated = [
            'timestamp' => now()->toIso8601String(),
            'hold_attempts' => [],
            'order_attempts' => [],
            'lock_contention' => [],
            'webhook_processing' => [],
            'idempotency_dedupe' => [],
            'retries' => [],
            'cache_misses' => [],
            'database_transactions' => [],
        ];

        foreach ($events as $event) {
            $message = $event['message'];
            $context = $event['context'];

            match ($message) {
                'hold_attempt' => $this->aggregateHoldAttempt($aggregated, $context),
                'order_attempt' => $this->aggregateOrderAttempt($aggregated, $context),
                'lock_contention' => $this->aggregateLockContention($aggregated, $context),
                'webhook_processing' => $this->aggregateWebhookProcessing($aggregated, $context),
                'idempotency_dedupe' => $this->aggregateIdempotencyDedupe($aggregated, $context),
                'retry' => $this->aggregateRetry($aggregated, $context),
                'cache_miss' => $this->aggregateCacheMiss($aggregated, $context),
                'db_transaction' => $this->aggregateDatabaseTransaction($aggregated, $context),
                default => null,
            };
        }

        return $aggregated;
    }

    private function aggregateHoldAttempt(array &$agg, array $context): void
    {
        if (!isset($agg['hold_attempts']['total_attempts'])) {
            $agg['hold_attempts'] = [
                'total_attempts' => 0,
                'successful' => 0,
                'failed' => 0,
                'retries' => 0,
            ];
        }

        $agg['hold_attempts']['total_attempts']++;
        if ($context['success'] ?? false) {
            $agg['hold_attempts']['successful']++;
        } else {
            $agg['hold_attempts']['failed']++;
        }

        if (($context['attempt'] ?? 1) > 1) {
            $agg['hold_attempts']['retries']++;
        }

        $agg['hold_attempts']['success_rate'] = $this->calculateRate(
            $agg['hold_attempts']['successful'],
            $agg['hold_attempts']['total_attempts']
        );
    }

    private function aggregateOrderAttempt(array &$agg, array $context): void
    {
        if (!isset($agg['order_attempts']['total_attempts'])) {
            $agg['order_attempts'] = [
                'total_attempts' => 0,
                'successful' => 0,
                'failed' => 0,
                'failure_reasons' => [],
            ];
        }

        $agg['order_attempts']['total_attempts']++;
        if ($context['success'] ?? false) {
            $agg['order_attempts']['successful']++;
        } else {
            $agg['order_attempts']['failed']++;
            if ($reason = $context['reason'] ?? null) {
                $agg['order_attempts']['failure_reasons'][$reason] =
                    ($agg['order_attempts']['failure_reasons'][$reason] ?? 0) + 1;
            }
        }

        $agg['order_attempts']['success_rate'] = $this->calculateRate(
            $agg['order_attempts']['successful'],
            $agg['order_attempts']['total_attempts']
        );
    }

    private function aggregateLockContention(array &$agg, array $context): void
    {
        $lockName = $context['lock_name'] ?? 'unknown';

        if (!isset($agg['lock_contention'][$lockName])) {
            $agg['lock_contention'][$lockName] = [
                'total_attempts' => 0,
                'acquired' => 0,
                'failed' => 0,
                'wait_times_ms' => [],
            ];
        }

        $agg['lock_contention'][$lockName]['total_attempts']++;
        if ($context['acquired'] ?? false) {
            $agg['lock_contention'][$lockName]['acquired']++;
        } else {
            $agg['lock_contention'][$lockName]['failed']++;
        }

        if ($waitTime = $context['wait_time_ms'] ?? null) {
            $agg['lock_contention'][$lockName]['wait_times_ms'][] = $waitTime;
        }

        $stats = $agg['lock_contention'][$lockName];
        $this->calculateWaitStats($stats);
        $agg['lock_contention'][$lockName] = $stats;
    }

    private function aggregateWebhookProcessing(array &$agg, array $context): void
    {
        if (!isset($agg['webhook_processing']['total_webhooks'])) {
            $agg['webhook_processing'] = [
                'total_webhooks' => 0,
                'new_payments' => 0,
                'duplicate_webhooks' => 0,
                'status_success' => 0,
                'status_failure' => 0,
                'processing_times_ms' => [],
            ];
        }

        $agg['webhook_processing']['total_webhooks']++;
        if ($context['is_new_payment'] ?? false) {
            $agg['webhook_processing']['new_payments']++;
        } else {
            $agg['webhook_processing']['duplicate_webhooks']++;
        }

        $status = $context['status'] ?? 'unknown';
        $agg['webhook_processing']['status_' . $status] =
            ($agg['webhook_processing']['status_' . $status] ?? 0) + 1;

        if ($processingTime = $context['processing_time_ms'] ?? null) {
            $agg['webhook_processing']['processing_times_ms'][] = $processingTime;
        }

        $agg['webhook_processing']['dedupe_rate'] = $this->calculateRate(
            $agg['webhook_processing']['duplicate_webhooks'],
            $agg['webhook_processing']['total_webhooks']
        );

        $this->calculateProcessingStats($agg['webhook_processing']);
    }

    private function aggregateIdempotencyDedupe(array &$agg, array $context): void
    {
        $operation = $context['operation'] ?? 'unknown';

        if (!isset($agg['idempotency_dedupe'][$operation])) {
            $agg['idempotency_dedupe'][$operation] = [
                'total' => 0,
                'unique' => 0,
                'deduped' => 0,
            ];
        }

        $agg['idempotency_dedupe'][$operation]['total']++;
        if ($context['is_duplicate'] ?? false) {
            $agg['idempotency_dedupe'][$operation]['deduped']++;
        } else {
            $agg['idempotency_dedupe'][$operation]['unique']++;
        }

        $agg['idempotency_dedupe'][$operation]['dedupe_rate'] = $this->calculateRate(
            $agg['idempotency_dedupe'][$operation]['deduped'],
            $agg['idempotency_dedupe'][$operation]['total']
        );
    }

    private function aggregateRetry(array &$agg, array $context): void
    {
        $operation = $context['operation'] ?? 'unknown';
        $attempt = $context['attempt'] ?? 1;

        if (!isset($agg['retries'][$operation])) {
            $agg['retries'][$operation] = [
                'total_retries' => 0,
                'successful_retries' => 0,
                'failure_reasons' => [],
            ];
        }

        $agg['retries'][$operation]['total_retries']++;
        if ($context['success'] ?? false) {
            $agg['retries'][$operation]['successful_retries']++;
        } else {
            if ($reason = $context['reason'] ?? null) {
                $agg['retries'][$operation]['failure_reasons'][$reason] =
                    ($agg['retries'][$operation]['failure_reasons'][$reason] ?? 0) + 1;
            }
        }
    }

    private function aggregateCacheMiss(array &$agg, array $context): void
    {
        $operation = $context['operation'] ?? 'unknown';
        $agg['cache_misses'][$operation] = ($agg['cache_misses'][$operation] ?? 0) + 1;
    }

    private function aggregateDatabaseTransaction(array &$agg, array $context): void
    {
        $operation = $context['operation'] ?? 'unknown';

        if (!isset($agg['database_transactions'][$operation])) {
            $agg['database_transactions'][$operation] = [
                'total' => 0,
                'successful' => 0,
                'failed' => 0,
                'durations_ms' => [],
                'failure_reasons' => [],
            ];
        }

        $agg['database_transactions'][$operation]['total']++;
        if ($context['success'] ?? false) {
            $agg['database_transactions'][$operation]['successful']++;
        } else {
            $agg['database_transactions'][$operation]['failed']++;
            if ($reason = $context['reason'] ?? null) {
                $agg['database_transactions'][$operation]['failure_reasons'][$reason] =
                    ($agg['database_transactions'][$operation]['failure_reasons'][$reason] ?? 0) + 1;
            }
        }

        if ($duration = $context['duration_ms'] ?? null) {
            $agg['database_transactions'][$operation]['durations_ms'][] = $duration;
        }

        $this->calculateDurationStats($agg['database_transactions'][$operation]);
    }

    private function calculateWaitStats(array &$stats): void
    {
        if (empty($stats['wait_times_ms'])) {
            return;
        }

        $times = $stats['wait_times_ms'];
        $stats['max_wait_ms'] = max($times);
        $stats['min_wait_ms'] = min($times);
        $stats['avg_wait_ms'] = round(array_sum($times) / count($times), 2);
        unset($stats['wait_times_ms']);
    }

    private function calculateProcessingStats(array &$stats): void
    {
        if (empty($stats['processing_times_ms'])) {
            return;
        }

        $times = $stats['processing_times_ms'];
        $stats['max_processing_ms'] = max($times);
        $stats['min_processing_ms'] = min($times);
        $stats['avg_processing_ms'] = round(array_sum($times) / count($times), 2);
        unset($stats['processing_times_ms']);
    }

    private function calculateDurationStats(array &$stats): void
    {
        if (empty($stats['durations_ms'])) {
            return;
        }

        $durations = $stats['durations_ms'];
        $stats['max_duration_ms'] = max($durations);
        $stats['min_duration_ms'] = min($durations);
        $stats['avg_duration_ms'] = round(array_sum($durations) / count($durations), 2);
        unset($stats['durations_ms']);
    }

    private function calculateRate(int $count, int $total): string
    {
        if ($total === 0) {
            return '0%';
        }
        return round(($count / $total) * 100, 2) . '%';
    }

    private function displayMetricsTable(array $metrics): void
    {
        $this->info('');
        $this->info('=================================');
        $this->info('FLASH-SALE METRICS REPORT');
        $this->info('=================================');
        $this->info('Timestamp: ' . $metrics['timestamp']);
        $this->info('');

        if (!empty($metrics['hold_attempts'])) {
            $this->displaySection('HOLD ATTEMPTS', $metrics['hold_attempts']);
        }

        if (!empty($metrics['order_attempts'])) {
            $this->displaySection('ORDER ATTEMPTS', $metrics['order_attempts']);
        }

        if (!empty($metrics['lock_contention'])) {
            $this->info('LOCK CONTENTION:');
            foreach ($metrics['lock_contention'] as $lockName => $data) {
                $this->line("  {$lockName}:");
                foreach ($data as $key => $value) {
                    $this->line("    {$key}: {$value}");
                }
            }
            $this->info('');
        }

        if (!empty($metrics['webhook_processing'])) {
            $this->displaySection('WEBHOOK PROCESSING', $metrics['webhook_processing']);
        }

        if (!empty($metrics['idempotency_dedupe'])) {
            $this->info('IDEMPOTENCY DEDUPLICATION:');
            foreach ($metrics['idempotency_dedupe'] as $op => $data) {
                $this->line("  {$op}:");
                foreach ($data as $key => $value) {
                    $this->line("    {$key}: {$value}");
                }
            }
            $this->info('');
        }

        if (!empty($metrics['retries'])) {
            $this->info('RETRIES:');
            foreach ($metrics['retries'] as $op => $data) {
                $this->line("  {$op}:");
                foreach ($data as $key => $value) {
                    if (is_array($value)) {
                        $this->line("    {$key}: " . json_encode($value));
                    } else {
                        $this->line("    {$key}: {$value}");
                    }
                }
            }
            $this->info('');
        }

        if (!empty($metrics['cache_misses'])) {
            $this->info('CACHE MISSES:');
            foreach ($metrics['cache_misses'] as $op => $count) {
                $this->line("  {$op}: {$count}");
            }
            $this->info('');
        }

        if (!empty($metrics['database_transactions'])) {
            $this->info('DATABASE TRANSACTIONS:');
            foreach ($metrics['database_transactions'] as $op => $data) {
                $this->line("  {$op}:");
                foreach ($data as $key => $value) {
                    if (is_array($value)) {
                        $this->line("    {$key}: " . json_encode($value));
                    } else {
                        $this->line("    {$key}: {$value}");
                    }
                }
            }
            $this->info('');
        }

        $this->info('=================================');
    }

    private function displaySection(string $title, array $data): void
    {
        $this->info($title . ':');
        foreach ($data as $key => $value) {
            if (is_array($value)) {
                $this->line("  {$key}: " . json_encode($value));
            } else {
                $this->line("  {$key}: {$value}");
            }
        }
        $this->info('');
    }
}
