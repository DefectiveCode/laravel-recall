# Introduction

**Recall** is a high-performance Redis client-side caching package for Laravel. It leverages Redis 6's
[client-side caching](https://redis.io/docs/latest/develop/reference/client-side-caching/) feature with automatic
invalidation to
dramatically reduce Redis round trips and latency. Built specifically for Laravel Octane environments, it uses APCu or
Swoole Table as a local cache layer that stays synchronized with Redis through invalidation messages.

When you fetch a value from Redis, Recall stores it locally. When that value changes in Redis (from any client), Redis
automatically notifies Recall to invalidate the local copy. This gives you the speed of in-memory caching with the
consistency guarantees of Redis.

## Key Features

- **Automatic Invalidation**: Redis notifies your application when cached keys change, ensuring cache coherence
- **Zero Configuration**: Works out of the box with sensible defaults
- **Octane Integration**: Automatic connection warming, request-based invalidation processing, and graceful shutdown
- **Dual Driver Support**: APCu for all Octane servers, Swoole Table for Swoole/OpenSwoole environments
- **Selective Caching**: Configure which key prefixes to cache locally
- **Race Condition Protection**: Pending request tracking prevents caching stale data during concurrent invalidations

## Example

```php
// Configure recall as your cache driver
// config/cache.php
'stores' => [
    'recall' => [
        'driver' => 'recall',
    ],
],

// Use it like any Laravel cache
use Illuminate\Support\Facades\Cache;

// First call: fetches from Redis, stores locally
$user = Cache::store('recall')->get('user:1');

// Subsequent calls: served from local APCu/Swoole Table (microseconds)
$user = Cache::store('recall')->get('user:1');

// When user:1 is updated anywhere, Redis notifies Recall to invalidate
Cache::store('recall')->put('user:1', $newUserData, 3600);
// Local cache is automatically invalidated on all workers
```

# Installation

Install the package via Composer:

```bash
composer require defectivecode/laravel-recall
```

## Requirements

- PHP >= 8.5
- Laravel 12.71+ or 13.40+
- Laravel Octane
- Redis 6.0+ (for client-side caching support)
- ext-redis (PhpRedis, Laravel's default client) OR predis/predis with the `predis` client
- ext-apcu OR ext-swoole (at least one required for local cache)

# Usage

## Basic Setup

1. Add the Recall cache store to your `config/cache.php`:

```php
'stores' => [
    // ... other stores

    'recall' => [
        'driver' => 'recall',
    ],
],
```

2. Use the cache store in your application:

```php
use Illuminate\Support\Facades\Cache;

// Store a value (writes to Redis)
Cache::store('recall')->put('key', 'value', 3600);

// Retrieve a value (first call hits Redis, subsequent calls use local cache)
$value = Cache::store('recall')->get('key');

// Delete a value
Cache::store('recall')->forget('key');
```

## How It Works

This example uses `'cache_prefixes' => ['users:']`, so only keys starting with `users:` are cached locally:

```text
                 Worker              Local cache                Redis
                    │                     │                       │
1. First request    │── get users:1 ─────>│── not cached yet ────>│
                    │<─ value ────────────│<─ value, saved ───────│
                    │                     │                       │
2. Second request   │── get users:1 ─────>│                       │
                    │<─ value ────────────│  Redis not contacted  │
                    │                     │                       │
3. Third request    │── get users:1 ─────>│                       │
                    │<─ value ────────────│  Redis not contacted  │
                    │                     │                       │
4. Value changes    │                     │<─ users:1 changed ────│
                    │                     │  local copy removed   │
                    │                     │                       │
5. Next request     │── get users:1 ─────>│── not cached ────────>│
                    │<─ new value ────────│<─ new value, saved ───│
                    │                     │                       │
6. Other prefix     │── get reports:1 ───────────────────────────>│
                    │<─ value, never saved locally ───────────────│
```

- **Request 1**: There is no local copy yet, so the value is read from Redis and saved locally.
- **Requests 2 and 3**: The value comes from the local cache. This continues until the value changes, expires or is
  removed to make room.
- **Step 4**: When any application changes the key, Redis tells every worker that caches locally, and the local copy is
  removed.
- **Request 5**: The new value is read from Redis and saved locally again.
- **Request 6**: Keys that do not match a prefix always go directly to Redis. If `cache_prefixes` is empty, every key is
  cached locally.

Octane workers check for changes at the start of each request or task. Queue workers check before each job and before
each local read.

## Octane Integration

Recall automatically integrates with Laravel Octane when available:

- **Worker Starting**: Establishes Redis invalidation connection (warm start)
- **Request and Task Received**: Processes any pending invalidation messages
- **Worker Stopping**: Gracefully closes connections

No additional configuration is required. The integration is automatic when Octane is installed.

## Where Values Are Cached

Recall only caches values locally in processes that stay running and can listen for changes:

| Process                                                 | Local cache                  |
| ------------------------------------------------------- | ---------------------------- |
| Octane workers                                          | APCu or Swoole Table         |
| Queue workers (`queue:work`, Horizon)                   | PHP memory, one per worker   |
| Artisan commands, the scheduler and `queue:work --once` | None, Redis is used directly |

To use local caching in your own long-running process, see
[Manual Invalidation Processing](#manual-invalidation-processing).

## Queue Workers

Queue workers cache values locally by default. No extra setup is required, and you do not need APCu or Swoole.

Each worker keeps its own cache in PHP memory. The cache is not shared with other workers and is cleared when the worker
stops.

The `local_cache.driver` option only applies to Octane. Queue workers run as separate PHP processes, so they cannot share
APCu memory or a Swoole Table.

By default, each worker stores up to 1,000 values. When the cache is full, the least recently used value is removed. You
can change the limit in your `.env` file:

```ini
RECALL_QUEUE_MAX_ENTRIES=5000
```

A higher limit uses more memory in every worker, so keep it within the `--memory` limit of your queue workers.

Recall checks for changes before each job and before each local read, so long-running jobs also see updated values. If
Recall cannot listen for changes, such as during a Redis outage, the worker reads from Redis directly and tries again
before a later job.

To turn off local caching in queue workers:

```ini
RECALL_LISTEN_QUEUE=false
```

> **Note:** Recall starts caching when Laravel fires the `Looping` queue event. If your application has its own `Looping`
> listener, make sure it does not return a value. Otherwise, Recall may not start and the worker will read from Redis
> directly.

## Invalidation Connection

Each process that caches values locally opens a second Redis connection, which Redis uses to tell Recall when a key
changes. This connection is separate from the one Laravel uses for reads and writes.

If the connection is lost, Recall reconnects the next time it checks for changes and stops using the values it cached
before.

When a worker starts or reconnects, it does not use values cached before it connected. With the APCu driver, this clears
Recall's values for every worker that shares the same APCu memory.

### Redis Outages

If Redis is unavailable, Recall reports the error once per worker for each outage, stops caching locally and tries to reconnect at the
start of each request, task or job. Local caching resumes when the connection is restored.

During an outage, requests that do not use the cache continue to work. Cache reads and writes fail with the same
exception as Laravel's Redis store. To keep them working, use Laravel's `failover` driver with Recall as the first store:

```php
'stores' => [
    'recall' => [
        'driver' => 'recall',
    ],

    'failover' => [
        'driver' => 'failover',
        'stores' => ['recall', 'database'],
    ],
],
```

Then set `CACHE_STORE=failover` in your `.env` file.

Values written during an outage are saved to the next store, not to Redis. Redis may return older values after it
recovers.

If Redis accepts connections but does not respond, a worker that needs to reconnect waits for the connection to time out.
Set `timeout` and `read_timeout` on the Redis connection used by your cache store to limit this delay.

By default, Redis sends a message for every change to a key in your cache store. If your application writes to the cache
often, use [`cache_prefixes`](#selective-caching-with-prefixes) to reduce the number of messages.

# Configuration

Publish the configuration file:

```bash
php artisan vendor:publish --tag=recall-config
```

This creates `config/recall.php` with the following options:

## Enable/Disable

```php
'enabled' => env('RECALL_ENABLED', true),
```

When disabled, Recall passes through directly to Redis without using the local cache layer. Useful for debugging or
gradual rollout.

## Redis Store

```php
'redis_store' => env('RECALL_REDIS_STORE', 'redis'),
```

The Laravel cache store to use for Redis operations. This should reference a Redis store configured in your
`config/cache.php`.

Recall uses the same connection settings as this store, including `REDIS_URL`, TLS and custom certificate options. Unix
sockets are not supported.

### Rate Limiting

When Recall is your default cache store and `cache.limiter` is not set, Recall sets `cache.limiter` to this Redis store,
so Laravel's rate limiter counts directly in Redis. A counter that PhpRedis has compressed or serialized cannot be
incremented, and Laravel only turns compression and serialization off for counters kept in its own Redis store. Without
this, a connection that uses PhpRedis compression or a serializer never reaches its rate limits.

Recall does not change a `cache.limiter` value you have set. A rate limiter that you create yourself with a Recall store
is not covered, so give it the Redis store instead.

## Cache Prefixes

```php
'cache_prefixes' => [],
```

Only cache keys matching these prefixes locally. Leave empty to cache all keys.

```php
// Only cache user and settings keys locally
'cache_prefixes' => ['users:', 'settings:', 'config:'],
```

This is useful when you have high-volume keys that change frequently and shouldn't be cached locally.

## Local Cache Configuration

```php
'local_cache' => [
    // Driver: "apcu" or "swoole"
    'driver' => env('RECALL_LOCAL_DRIVER', 'apcu'),

    // Prefix for local cache keys
    'key_prefix' => env('RECALL_LOCAL_PREFIX', 'recall:'),

    // Default TTL in seconds (safety net if invalidation is missed)
    'default_ttl' => (int) env('RECALL_LOCAL_TTL', 3600),

    // Swoole Table size (power of 2, only for swoole driver)
    'table_size' => (int) env('RECALL_SWOOLE_TABLE_SIZE', 65536),

    // Max bytes per serialized value stored locally (Swoole Table and queue worker cache)
    'value_size' => (int) env('RECALL_SWOOLE_VALUE_SIZE', 8192),

    // Share one table across all Octane workers (swoole driver + Octane only)
    'shared' => env('RECALL_SHARED_TABLE', false),
],
```

### APCu Driver (Default)

The APCu driver works with every Octane server. On Swoole and FrankenPHP, all workers on a server share one cache. On
RoadRunner, each worker has its own.

**Requirements:**

- ext-apcu installed and enabled
- `apc.enable_cli=1` in php.ini for CLI usage

### Swoole Table Driver

The Swoole Table driver uses Swoole's shared memory tables, providing consistent access across coroutines within the
same worker. Best for Swoole/OpenSwoole environments.

**Configuration tips:**

- `table_size`: Must be a power of 2 (e.g., 65536, 131072). Determines max number of entries.
- `value_size`: Maximum size of a cached value in bytes. Larger values are always read from Redis. This limit also applies to
  queue workers.

### Shared Swoole Table

By default, each Octane worker has its own Swoole Table. A value cached by one worker is not available to the others, and
each table uses its own memory.

To share one table between all Octane workers on a server, set the following in your `.env` file:

```ini
RECALL_LOCAL_DRIVER=swoole
RECALL_SHARED_TABLE=true
```

Recall adds the tables it needs to Octane for you. Stop and start Octane for the change to take effect. Running
`octane:reload` is not enough. The same applies when you change `table_size` or `value_size`.

When using a shared table:

- `table_size` and `value_size` set the size of the one shared table.
- If the table is full, new values are read from Redis until space is available.
- A new worker reads each key from Redis once before using the shared copy, because the value may have changed before the
  worker started.

## Octane Listeners

```php
'listeners' => [
    // Warm connection on worker start (reduces first request latency)
    'warm' => env('RECALL_LISTEN_WARM', true),

    // Process invalidations on tick events (more responsive, slight overhead)
    'tick' => env('RECALL_LISTEN_TICK', false),

    // Local cache and invalidation processing for queue daemon workers
    'queue' => env('RECALL_LISTEN_QUEUE', true),
],

'queue' => [
    // Max entries in each queue worker's local cache (least recently used evicted first)
    'max_entries' => (int) env('RECALL_QUEUE_MAX_ENTRIES', 1000),
],
```

### Warm Connections

When enabled, Recall establishes the Redis invalidation subscription when the Octane worker starts. This eliminates
connection latency on the first request.

### Tick Processing

When enabled, Recall processes invalidation messages on Octane tick events in addition to request events. This provides
more responsive cache invalidation at the cost of slight additional overhead.

# Advanced Usage

## Manual Invalidation Processing

If you need to manually process invalidations (e.g., in a long-running process):

```php
use DefectiveCode\Recall\RecallManager;

$manager = app(RecallManager::class);
$manager->processInvalidations();
```

The first call turns on local caching for the process. Call this method regularly, such as once per loop, so Recall can
remove values that have changed.

## Flushing Local Cache

To clear only the local cache without affecting Redis:

```php
use DefectiveCode\Recall\RecallManager;

$manager = app(RecallManager::class);
$manager->flushLocalCache();
```

If Octane workers share a local cache, this clears it for all of them. Workers share a cache when using a shared Swoole
Table, or APCu on Swoole or FrankenPHP. Otherwise, only the current worker's cache is cleared.

## Connection Management

```php
use DefectiveCode\Recall\RecallManager;

$manager = app(RecallManager::class);

// Check if invalidation subscription is connected
if ($manager->isConnected()) {
    // ...
}

// Manually disconnect
$manager->disconnect();
```

# Optimization

## Worker Request Limits

Laravel Octane cycles workers after a configurable number of requests to prevent memory leaks. A new worker
starts with an empty Swoole Table or, when using a shared table, reads each key from Redis once. Increasing this limit lets
workers use their local cache for longer, which improves cache hit rates.

In your `config/octane.php`:

```php
// Default is 500 requests before cycling
'max_requests' => 10000,
```

Higher values mean better cache utilization but require confidence that your application doesn't have memory leaks.
Monitor your worker memory usage when adjusting this value.

## Selective Caching with Prefixes

Use `cache_prefixes` to control which keys are cached locally. This is valuable when:

- **High-churn keys**: Some keys change so frequently that local caching provides little benefit
- **Large values**: Reduce memory pressure by only caching smaller, frequently-read keys
- **Sensitive data**: Keep certain data only in Redis for security or compliance reasons

```php
// config/recall.php
'cache_prefixes' => [
    'users:',      // Cache user data locally
    'settings:',   // Cache application settings
    'products:',   // Cache product catalog
],
```

Keys not matching these prefixes will still work but bypass local caching, going directly to Redis. Redis also only sends
change messages for keys that match a prefix.

## Memory Considerations

### APCu Memory

On Swoole and FrankenPHP, the APCu memory limit covers all Octane workers on a server. On RoadRunner, it applies to each
worker separately. Configure the limit in `php.ini`:

```ini
; Default is 32MB, increase for larger cache needs
apc.shm_size = 128M
```

Monitor APCu usage with `apcu_cache_info()`:

```php
$info = apcu_cache_info();
$memory = $info['mem_size']; // Current memory usage in bytes
```

### Swoole Table Sizing

Swoole Tables have fixed capacity configured at creation. Plan for your expected cache size:

```php
'local_cache' => [
    // Maximum entries (must be power of 2)
    'table_size' => 65536,  // 64K entries

    // Maximum serialized value size in bytes
    'value_size' => 8192,   // 8KB per value
],
```

Memory usage: `table_size × (value_size + overhead)`. A table with 65536 entries and 8KB values uses approximately
512MB.

# Common Patterns

## Application Configuration

```php
// Cache feature flags and settings
$features = Cache::store('recall')->remember('config:features', 3600, function () {
    return Feature::all()->pluck('enabled', 'name')->toArray();
});

// When settings change, all workers automatically receive updates
```

## Frequently Accessed Reference Data

```php
// Cache product categories
$categories = Cache::store('recall')->remember('categories:all', 3600, function () {
    return Category::with('children')->whereNull('parent_id')->get();
});

// Cache currency exchange rates
$rates = Cache::store('recall')->remember('rates:exchange', 300, function () {
    return ExchangeRate::all()->pluck('rate', 'currency')->toArray();
});
```

## Cache Tags Alternative

Recall doesn't support cache tags, but you can achieve similar functionality with prefixes:

```php
// Instead of tags, use consistent prefixes
Cache::store('recall')->put("blog:posts:{$id}", $post, 3600);
Cache::store('recall')->put("blog:comments:{$postId}", $comments, 3600);

// Clear all blog-related cache by prefix (requires manual implementation)
// Or rely on automatic invalidation when data changes
```

# Limitations

## Redis Cluster Mode

Recall does not support Redis Cluster mode. Recall listens for invalidations on a single Redis node. In a cluster, keys are distributed across multiple nodes based on hash slots, making it impossible to receive invalidations for keys stored on different nodes.

For clustered Redis deployments, consider:

- Using a single Redis instance for cached data that benefits from client-side caching
- Using Redis Cluster for other data while keeping frequently-read, stable data on a standalone instance
