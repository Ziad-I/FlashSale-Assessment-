# Flash-Sale Checkout API — Structured Logging & Metrics

## Overview

This document covers the structured logging and metrics system implemented for the Flash-Sale Checkout API. The system tracks **contention**, **retries**, and **webhook deduplication** to provide visibility into system behavior under load and help diagnose concurrency issues.

---

## Metrics Collection Architecture

### Core Components

1. **MetricsService** (`app/Services/MetricsService.php`)
   - Central service for recording metrics across the application
   - Stores metrics in Laravel Cache with 24-hour retention
   - Provides methods for recording specific events: holds, orders, payments, lock contention, retries, etc.

2. **Enhanced Controllers**
   - `HoldController`: Tracks hold attempts, cache misses, and retries
   - `OrderController`: Tracks order creation, lock acquisition, and idempotency deduplication
   - `PaymentController`: Tracks webhook processing, deduplication, and order status transitions

3. **Logging Channels** (in `config/logging.php`)
   - `metrics`: JSON-formatted structured logs for all metrics events
   - `contention`: Warnings and issues related to lock contention and resource conflicts
   - `webhook`: Detailed webhook processing logs with timing information

4. **Metrics Display Command**
   - `php artisan metrics:display`: View all collected metrics in a human-readable format
   - `php artisan metrics:display --json`: Export metrics as JSON for further analysis
   - `php artisan metrics:display --clear`: Display and clear metrics in one command

---

## Key Metrics

### 1. Hold Attempts (`hold_attempts`)
Tracks all attempts to create product holds.

**Fields:**
- `total_attempts`: Total number of hold requests
- `successful`: Number of successfully created holds
- `failed`: Number of failed hold attempts
- `retries`: Number of retried hold operations (typically due to cache miss)
- `success_rate`: Percentage of successful holds

**Why it matters:** 
- Indicates how often hold creation succeeds
- High retries suggest frequent cache evictions or synchronization issues

**Example log:**
```json
{
  "message": "hold_attempt",
  "product_id": 1,
  "qty": 2,
  "success": true,
  "attempt": 1,
  "timestamp": "2025-12-02T10:30:45.123456Z"
}
```

### 2. Lock Contention (`lock_contention`)
Measures contention on distributed locks used during order creation.

**Fields:**
- `total_attempts`: Total lock acquisition attempts
- `acquired`: Successful lock acquisitions
- `failed`: Failed lock acquisitions (timeout or in-use)
- `max_wait_ms`: Maximum wait time observed
- `min_wait_ms`: Minimum wait time observed
- `avg_wait_ms`: Average wait time
- `contention_rate`: Percentage of failed acquisitions

**Why it matters:**
- High contention rate indicates multiple concurrent order attempts on same hold
- Long wait times suggest lock holders are slow (DB transactions, I/O bottlenecks)

**Example log:**
```json
{
  "message": "lock_contention",
  "lock_name": "hold:uuid:lock",
  "acquired": true,
  "wait_time_ms": 15,
  "timestamp": "2025-12-02T10:30:46.123456Z"
}
```

### 3. Order Attempts (`order_attempts`)
Tracks order creation requests and their outcomes.

**Fields:**
- `total_attempts`: Total order requests
- `successful`: Orders successfully created
- `failed`: Failed order requests
- `failure_reasons`: Breakdown of failure causes (e.g., `hold_expired`, `lock_timeout`, `hold_not_found`)
- `success_rate`: Percentage of successful orders

**Possible failure reasons:**
- `lock_timeout`: Could not acquire lock within timeout
- `hold_not_found`: Referenced hold doesn't exist
- `hold_already_used`: Hold was already converted to an order
- `hold_expired`: Hold's time-to-live expired

**Example log:**
```json
{
  "message": "order_attempt",
  "hold_id": "uuid",
  "success": false,
  "reason": "hold_expired",
  "timestamp": "2025-12-02T10:30:47.123456Z"
}
```

### 4. Idempotency Deduplication (`dedupe`)
Tracks idempotent request handling across order and payment operations.

**Fields per operation:**
- `total`: Total requests with that operation type
- `unique`: First requests (non-duplicate)
- `deduped`: Duplicate requests that were served cached responses
- `dedupe_rate`: Percentage of duplicate requests

**Why it matters:**
- Shows how often clients retry the same request
- Validates idempotency implementation

**Example log:**
```json
{
  "message": "idempotency_dedupe",
  "idempotency_key": "uuid",
  "operation": "order",
  "is_duplicate": false,
  "timestamp": "2025-12-02T10:30:48.123456Z"
}
```

### 5. Webhook Processing (`webhook_processing`)
Monitors payment webhook handling and deduplication.

**Fields:**
- `total_webhooks`: Total webhook requests received
- `new_payments`: New payment records created (first time seeing this idempotency key)
- `duplicate_webhooks`: Duplicate webhook calls (same idempotency key)
- `dedupe_rate`: Percentage of duplicate webhooks
- `status_success`: Webhooks with success status
- `status_failure`: Webhooks with failure status
- `max_processing_ms`: Maximum processing time
- `avg_processing_ms`: Average processing time

**Why it matters:**
- High dedupe rate shows payment gateway often retries
- Processing time helps detect bottlenecks in webhook handling
- Status breakdown shows payment success/failure distribution

**Example log:**
```json
{
  "message": "webhook_processing",
  "idempotency_key": "uuid",
  "status": "success",
  "is_new_payment": true,
  "order_status": "paid",
  "processing_time_ms": 45,
  "timestamp": "2025-12-02T10:30:49.123456Z"
}
```

### 6. Retries (`retries`)
Tracks all retry operations across the system.

**Fields per operation:**
- `total_retries`: Total retry attempts
- `successful_retries`: Retries that eventually succeeded
- `failure_reasons`: Why retries failed (e.g., `cache_miss`, `deadlock`, `timeout`)

**Operations tracked:**
- `hold_creation`: Retries due to cache misses or script errors
- `order_creation`: Retries due to transient failures
- `payment_processing`: Retries due to processing errors

**Why it matters:**
- Indicates which operations are most unstable
- Helps identify patterns in failures (e.g., all failures are deadlocks)

**Example log:**
```json
{
  "message": "retry",
  "operation": "hold_creation",
  "attempt": 2,
  "success": true,
  "reason": null,
  "timestamp": "2025-12-02T10:30:50.123456Z"
}
```

### 7. Cache Misses (`cache_misses`)
Tracks when cache keys don't exist (forcing database fallback).

**Operations tracked:**
- `hold_creation`: Cache miss on available stock key
- `order_creation`: Cache miss on hold data
- `product_lookup`: Cache miss on product data

**Why it matters:**
- High cache misses reduce performance
- May indicate cache driver issues or improper hydration

### 8. Database Transactions (`db_transaction`)
Monitors database transaction performance and failures.

**Fields per operation:**
- `total`: Total transactions
- `successful`: Successful transactions
- `failed`: Failed transactions
- `max_duration_ms`: Slowest transaction
- `avg_duration_ms`: Average transaction time
- `failure_reasons`: Why transactions failed

**Why it matters:**
- Long transactions block other operations (increases contention)
- Frequent failures indicate data consistency or lock issues

---

## Viewing Metrics

### 1. Display Metrics in Console

```bash
# Human-readable format
php artisan metrics:display

# JSON format (for parsing/export)
php artisan metrics:display --json

# Display and clear
php artisan metrics:display --clear
```


## Architecture Decisions

### Why Cache for Metrics?
- **Fast writes**: No database overhead during normal operations
- **TTL-based retention**: Automatic cleanup of old data (24-hour default)
- **No blocking**: Metric recording won't cause transaction delays

### Why Multiple Log Channels?
- **Separation of concerns**: Metrics, contention, and webhooks are independent analysis streams
- **JSON formatting**: Enables structured parsing and export to monitoring systems
- **Selective querying**: Can tail specific logs for focused debugging

### Why Microtime Tracking?
- Database transaction durations and lock wait times are measured in milliseconds
- Provides sub-second precision for identifying performance bottlenecks
- Helps distinguish between normal variance and actual issues

---
