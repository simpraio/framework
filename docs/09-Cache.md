# Cache

`core\cache\Cache` is a two-tier static facade: a per-request in-memory store backed by APCu for cross-request persistence. Reads check memory first, then APCu (promoting hits to memory). TTL applies to APCu only; memory entries live for the duration of the current request. "Request" means the PHP process's run: a long-lived CLI job keeps the first value it read for as long as it runs, even after the APCu entry expires or another process changes it. `once()` is the exception: its flag lives in APCu alone, so the work becomes due again when the TTL passes, even within one process.

The database lookups behind route aliases, SEO, translation and the registry fall back to defaults when
the query throws - a page renders without them rather than failing - and the key that failed is not tried
again in that process. For a web request that is the rest of the request. A long-lived CLI job that
hits one such failure keeps the fallback for that key until it exits, so restart a worker after a database
outage rather than expecting it to recover. The fallback itself is never stored in APCu.

APCu is required for cache entries to persist across requests. When APCu is unavailable the facade degrades gracefully: memory-only caching still works for the current request, and `once()` falls back to a file sentinel that records when the work last completed. Sentinels live in the bundle directory (`cache/`, or `SIMPRA_BUNDLE_DIR`) as `once-*` files, never in the shared system temporary directory, where another account could plant a link at a predictable name; the bundle directory must be writable by no other account anyway (see [Configuration](02-Configuration.md)). Code that calls `once()` without `Kernel::boot()` has no such directory, and its callback runs unguarded.

## Basic usage

```php
// Store with an optional TTL in seconds (0 = no expiry)
Cache::set('config.limits', $limits, 3600);

// Read with an optional default
$limits = Cache::get('config.limits', []);

// Check existence
if (Cache::has('config.limits')) { ... }

// Delete a specific key
Cache::delete('config.limits');

// Delete all keys sharing a prefix
Cache::deletePrefix('config.');
```

## Get or compute

```php
// Fetch from cache, or run the callback, store, and return the result
$rows = Cache::remember('products.featured', function (): array {
    return Db::select('SELECT * FROM products WHERE featured = 1');
}, ttl: 300);
```

Under concurrent load, `remember()` uses an APCu atomic-add lock so that usually one process computes on a cold miss. This is best-effort, not a guarantee: other processes wait 5 ms and re-check, then compute themselves, and without APCu every process computes. Do not rely on it to run work only once.

## Run once per TTL

```php
// Callback runs once per $ttl seconds on this host, best-effort
Cache::once('maintenance.purge', function (): void {
    Db::execute('DELETE FROM sessions WHERE expires_at < ?', [time()]);
}, ttl: 86400);
```

`once()` returns `true` if the callback ran, `false` if it was skipped (already ran within the TTL). It suppresses repeats on one host and is not an exactly-once guarantee: hosts do not coordinate, a process that cannot take the lock skips - with APCu after waiting up to `$waitSeconds`, 0 by default - and without a bundle directory, or where its sentinel cannot be opened, the callback runs unguarded. `Db::lock()` provides mutual exclusion, not deduplication: sequential callers each run its callback. Prevent repeats with a durable completion check or idempotency constraint; see [Advisory locks](07-Database.md#advisory-locks) for connection-loss limits. A `$ttl` of `0` runs it once with no expiry. The error-log extension uses this pattern to throttle its purge queries. Use a fixed key: without APCu each key is a file in the bundle directory, and nothing removes it.

## Atomic counter

```php
// Atomically increment a counter (creates the key if absent)
$hits = Cache::inc('page.hits.' . $routeId, step: 1, ttl: 3600);
```

`inc()` invalidates the in-memory tier so the updated value is visible on the next read within the same request. Returns `false` when APCu is unavailable.

## Conditional store

```php
// Store only if the key does not already exist (cross-process atomic via APCu add)
$acquired = Cache::add('lock.invoice.' . $id, 1, ttl: 30);
if ($acquired) {
    // exclusive section
}
```

`add()` only touches APCu and does not write to the in-memory tier, since its semantics are only meaningful in a cross-process context. Without APCu it always returns `false`, so the section above never runs - including in CLI jobs, where `apc.enable_cli` is off by default. Use `Db::lock()` where the exclusion must hold without APCu.

## Public API

| Call | Returns | Description |
| --- | --- | --- |
| `Cache::get($key, $default)` | `mixed` | Read from memory, then APCu. Returns `$default` on miss. |
| `Cache::has($key)` | `bool` | Return `true` if the key exists in either tier. |
| `Cache::set($key, $value, $ttl)` | `bool` | Write to both tiers. `$ttl = 0` means no APCu expiry. |
| `Cache::add($key, $value, $ttl)` | `bool` | Write to APCu only if the key is absent. Returns `true` on success, and always `false` without APCu. |
| `Cache::inc($key, $step, $ttl)` | `int\|false` | Atomically increment a counter in APCu. Returns the new value or `false`. |
| `Cache::delete($key)` | `void` | Remove from both tiers. |
| `Cache::deletePrefix($prefix)` | `void` | Remove all keys that start with `$prefix` from both tiers. |
| `Cache::remember($key, $callback, $ttl)` | `mixed` | Return cached value or compute, store, and return it. Concurrent computation on a miss is limited best-effort. |
| `Cache::once($key, $callback, $ttl, $waitSeconds)` | `bool` | Run `$callback` once per `$ttl` seconds on this host, best-effort, or once with no expiry when `$ttl` is `0`. Returns `true` if it ran. |
