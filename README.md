# Flash-Sale Checkout API

A high-concurrency API for managing limited-stock flash sales with robust handling of locks, holds, orders, and idempotent payment webhooks.

---

## Quick Start

### Prerequisites

- PHP 8.2+
- MySQL 8.0+
- Redis (required)
- Composer

> **Note:** Redis is a critical component of this system. There is no automatic fallback that preserves the same concurrency guarantees if Redis is unavailable.

### Setup

```bash
# Clone and install
composer install

# Configure environment
cp .env.example .env
# Edit .env with DB_*, REDIS_*, and other settings

# Setup database and seed test data
php artisan migrate --seed

# Start server (development)
php artisan serve
```

### Run Tests

```bash
# Run full test suite
php artisan test

# Or run a specific test file
php artisan test tests/Feature/ConcurrencyTest.php
```

---

## Overview

This service provides a minimal set of API endpoints to support flash-sale flows:
- Retrieve product information
- Create short-lived *holds* (temporary reservations)
- Convert a hold into an *order* (idempotent)
- Process payment provider webhooks (idempotent)

Key properties:
- Holds reserve stock for a short TTL (default 2 minutes)
- Orders are idempotent via `Idempotency-Key` headers
- Payment webhooks are idempotent and may arrive before or after the order creation
- Redis is the source of truth for availability while the DB stores durable records

---

## API Endpoints

### 1. Get Product

**Request:**
```http
GET /api/products/{id}
```

**Response:**
```json
{
  "id": 1,
  "name": "Flash Sale Product",
  "price": 99.99,
  "available": 10
}
```

### 2. Create Hold

Creates a temporary reservation (default TTL: 2 minutes) that reduces availability for other customers.

**Request:**
```http
POST /api/holds
Content-Type: application/json

{
  "product_id": 1,
  "qty": 2
}
```

**Success Response (201):**
```json
{
  "hold_id": "uuid",
  "expires_at": "2025-12-02T10:32:45.123456Z"
}
```

**Error Response (409 Conflict):**
```json
{
  "error": "Insufficient stock"
}
```

### 3. Create Order

Converts a hold into an order (pending payment state). Each hold may only be used once. This endpoint **requires** an `Idempotency-Key` header to ensure idempotent behavior.

**Request:**
```http
POST /api/orders
Content-Type: application/json
Idempotency-Key: unique-uuid

{
  "hold_id": "uuid"
}
```

**Success Response (201):**
```json
{
  "id": 1,
  "hold_id": "uuid",
  "product_id": 1,
  "idempotency_key": "unique-uuid",
  "qty": 2,
  "amount": 199.98,
  "status": "pending",
  "created_at": "2025-12-02T10:30:45.123456Z",
  "updated_at": "2025-12-02T10:30:45.123456Z"
}
```

**Error Responses:**
- `404` — Hold not found
- `409` — Hold already used
- `410` — Hold expired
- `423` — Lock timeout (retry the request with the same idempotency key)

### 4. Payment Webhook

Idempotent endpoint for the payment gateway to notify the system about payment status. This endpoint **requires** an `Idempotency-Key` header.

**Request:**
```http
POST /api/payments/webhook
Content-Type: application/json
Idempotency-Key: unique-uuid

{
  "status": "success",
  "payload": {
    "transaction_id": "txn_12345",
    "amount": 199.98
  }
}
```

**Success Response (201):**
```json
{
  "id": 1,
  "idempotency_key": "unique-uuid",
  "order_id": 1,
  "status": "success",
  "payload": {
    "transaction_id": "txn_12345",
    "amount": 199.98
  },
  "processed_at": "2025-12-02T10:30:50.123456Z",
  "created_at": "2025-12-02T10:30:50.123456Z",
  "updated_at": "2025-12-02T10:30:50.123456Z"
}
```

**Behavioral notes:**
- If a webhook arrives **before** the corresponding order exists, the payment record is stored and applied when/if the order is later created.
- If a webhook arrives **after** the order exists, the order status is updated immediately.
- Duplicate webhooks with the same `Idempotency-Key` return the same response and do not cause duplicate side effects.

---

## Assumptions

1. **Hold TTL:** 2 minutes (configurable as `HOLDS_TTL` in `.env`) is sufficient for completing payment flows.
2. **Idempotency Key:** Clients provide a unique UUID per logical operation and retry use the same key.
3. **Atomicity:** Database transactions plus Redis Lua scripts provide the atomic guarantees required.
4. **Cache Availability:** Redis is required for normal operation—no equivalent fallback preserves the same concurrency guarantees.
5. **Ordering:** A payment webhook may legally arrive before the order creation response.
6. **Refunds/Cancellations:** Refunds and full cancellation flows are out of scope for this repository.
7. **Stock Authority:** Product stock in Redis/DB is the source of truth; care is taken to avoid double-decrement.

---

## Core Concepts & Invariants

### Redis Usage

Redis is the primary store for fast availability checks and hold tracking. All Redis keys are prefixed with `flashsale:` (configurable via `REDIS_PREFIX` / `REDIS_PREFIX` in `.env`).

#### Cache Keys

| Key Pattern | Type | Purpose | TTL |
|-------------|------|---------|-----|
| `flashsale:product:{id}:stock` | String (integer) | Available stock count for product | ∞ |
| `flashsale:holds:{hold_id}` | Hash | Hold metadata (`product_id`, `qty`, `created_at`, `expires_at`, `used`) | 2 min (`HOLDS_TTL`) |
| `flashsale:hold:expiry_set` | Sorted Set | Holds indexed by expiry timestamp for batch cleanup | 2 min |
| `flashsale:lock:hold:{id}:lock` | String | Distributed lock for order creation per hold | 10 sec (auto-release) |


### Holds (Temporary Reservations)

- Created with a configurable TTL (default 2 minutes).
- Immediately reduce available stock in Redis (via atomic Lua script).
- Can be released explicitly by API or automatically on expiry.
- Each hold may be used exactly once to create an order.

**Invariant:** A hold can be converted into at most one order (`Hold → Order` is 1-to-1).

### Orders (Pre-Payment State)

- Created from a valid, unexpired hold.
- Idempotent when clients send the same `Idempotency-Key` header.
- Typical status lifecycle: `pending` → `paid` (or `cancelled` depending on out-of-scope flows).

**Invariant:** Re-issuing the same order request (same idempotency key) returns the original order without side effects.

### Payments (Webhook-Driven)

- Payment records are created/merged from webhooks.
- Webhooks are deduplicated by `Idempotency-Key`.
- Webhooks can arrive before or after the order; the system reconciles the final order state deterministically.

**Invariant:** A payment webhook with a given `Idempotency-Key` only produces the same outcome regardless of how many times it is delivered.

### Concurrency & Locks

- Hold creation uses a Lua script to atomically check and decrement stock in Redis.
- Order creation uses distributed locks to prevent race conditions when converting holds to orders.
- Payment processing uses database transactions to ensure consistency between payments and orders.

**Invariant:** The system prevents overselling even under high concurrency.

### Idempotency

- `Idempotency-Key` is required for order creation and payment webhook endpoints.
- Duplicate requests with the same key return the cached response instead of re-running business logic.

**Invariant:** Retries produce the same result whether they are done 1 or 1,000 times.

---

## Automatic Hold Expiry & Release

Holds are temporary reservations with a configurable TTL (`HOLDS_TTL`, default 2 minutes). When a hold expires, its reserved stock is automatically released back to availability.

### How it works

1. **Hold Creation** — On create, each hold is added to a Redis sorted set `flashsale:hold:expiry_set` with its expiry timestamp as the score.

2. **Background Job** — A scheduled command runs periodically to release expired holds. For Laravel, configure this in `app/Console/Kernel.php` (scheduler):

```php
// app/Console/Kernel.php
protected function schedule(Schedule $schedule)
{
    $schedule->command(ReleaseExpiredHolds::class)->everyMinute();
}
```

3. **Lua Script Execution** — The scheduled command executes `resources/lua/ReleaseHolds.lua`, which:
   - Queries Redis for holds with `expiry_time <= now`.
   - For each expired hold:
     - Verifies the hold was not already used to create an order.
     - Atomically returns the held quantity to the product's available stock.
     - Deletes the hold record.
   - Processes holds in configurable batches (e.g., 100) to avoid blocking Redis.

4. **No Double-Release** — The release logic checks a `used` flag on each hold; if `used = 1`, stock is not re-incremented.

---

## Payment Processing (Database Transaction)

Payment webhook handlers run inside `DB::transaction()` to guarantee atomic updates:

- Lookup or create the `Payment` record (idempotent by `Idempotency-Key`).
- Update the linked `Order` status as required.
- Apply final stock adjustments (stock remains decremented from hold creation; on failure ensure holds are returned or compensating actions are taken).
- If any step fails, the transaction rolls back to keep the system consistent.

---

## Structured Logging & Metrics

The system records contention, retries, and webhook deduplication metrics in JSON logs and exposes CLI tools for inspection.

### View Metrics

```bash
# Display metrics in console
php artisan metrics:display

# Export as JSON
php artisan metrics:display --json

# Display and clear
php artisan metrics:display --clear
```

### Available Metrics

1. Hold attempts (success rate, retries, cache misses)
2. Lock contention (acquisition failures, wait times)
3. Order attempts (failures by reason)
4. Webhook deduplication (new vs duplicate)
5. Idempotency deduplication (duplicate request rate per operation)
6. Retries by operation and reason
7. Cache misses
8. Database transaction duration and failures

### Log Files

All metrics and events are written to JSON logs in `storage/logs/`:

```bash
# View metrics log
tail -f storage/logs/metrics.log

# View contention-specific events
tail -f storage/logs/contention.log

# View webhook processing events
tail -f storage/logs/webhook.log
```

**See** `METRICS.md` for full metrics and instrumentation details.

---

## Performance Characteristics (approximate)

- **Stock checks:** O(1) via Redis GET
- **Hold creation:** O(1) via atomic Lua script
- **Order creation:** Average 10–50ms (lock + DB transaction); may be higher under heavy contention
- **Payment processing:** Average 20–100ms per webhook; deduplication via idempotency lookup is O(1)

---


## Directory Structure

```
app/
  Console/Commands/
    ReleaseExpiredHolds.php            # command to clean up expired holds
    DisplayMetricsCommand.php          # Metrics CLI command
  Http/Controllers/Api/
    HoldController.php                 # Hold creation
    OrderController.php                # Order creation with lock
    PaymentController.php              # Webhook processing
    ProductController.php              # Product lookup
  Models/
    Order.php
    Payment.php
    Product.php
  Services/
    HoldService.php                    # hold management
    MetricsService.php                 # metrics collection
  Support/
    RedisKeys.php                      # centralized redis key helpers
config/
  logging.php                          # Logging & metrics channels
database/
  migrations/                          # database migrations
  factories/
    ProductFactory.php                 # Product factory
  seeders/
    ProductSeeder.php                  # Seed test product(s)
resources/
  lua/
    CreateHold.lua                     # Atomic hold creation script
    ReleaseHolds.lua                   # Batch hold release on expiry
storage/
  logs/
    metrics.log                        # Metrics events (JSON)
    contention.log                     # Lock contention events
    webhook-{$date}.log                # Webhook processing events
tests/
  Feature/
    ConcurrencyTest.php                # Overselling prevention, race conditions
    EndToEndTest.php                   # Full workflow tests
    HoldTest.php                       # Hold-specific tests
    OrderTest.php                      # Order creation tests
    PaymentWebhookTest.php             # Webhook idempotency tests
    ProductTest.php                    # Product endpoint tests
```

---

## License

MIT

