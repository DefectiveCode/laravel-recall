<?php

declare(strict_types=1);

namespace DefectiveCode\Recall\Cache;

use Redis;
use Closure;
use Stringable;
use RedisCluster;
use RuntimeException;
use Illuminate\Cache\RedisStore;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Contracts\Cache\Store;
use DefectiveCode\Recall\RecallManager;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Redis\Connections\Connection;
use Predis\Command\Processor\ProcessorInterface;
use Illuminate\Redis\Connections\PredisConnection;
use Illuminate\Redis\Connections\PhpRedisConnection;
use DefectiveCode\Recall\Contracts\RejectsStaleWrites;
use DefectiveCode\Recall\Contracts\LocalCacheInterface;

class RecallStore implements LockProvider, Store
{
    /** @var array<string> */
    protected array $cachePrefixes;

    protected bool $enabled;

    protected RedisStore $redisStore;

    /**
     * @param  LocalCacheInterface|(Closure(): LocalCacheInterface)  $localCache
     * @param  array{enabled?: bool, cache_prefixes?: array<string>}  $config
     */
    public function __construct(
        Store $redisStore,
        protected LocalCacheInterface|Closure $localCache,
        protected RecallManager $manager,
        array $config = [],
    ) {
        if (! $redisStore instanceof RedisStore) {
            throw new RuntimeException('RecallStore requires a RedisStore instance');
        }

        $this->redisStore = $redisStore;
        $this->enabled = $config['enabled'] ?? true;
        $this->cachePrefixes = $config['cache_prefixes'] ?? [];
    }

    public function get($key): mixed
    {
        if (! $this->canReadLocally($key)) {
            return $this->redisStore->get($key);
        }

        return $this->local()->get($this->getRedisKey($key)) ?? $this->fetchAndCache($key);
    }

    /**
     * @param  array<string>  $keys
     * @return array<string, mixed>
     */
    public function many(array $keys): array
    {
        return array_combine($keys, array_map($this->get(...), $keys));
    }

    /**
     * @param  string  $key
     * @param  int  $seconds
     */
    public function add($key, mixed $value, $seconds): bool
    {
        return $this->writeThenForget([$key], fn (): bool => $this->redisStore->add($key, $value, $seconds));
    }

    public function put($key, $value, $seconds): bool
    {
        return $this->writeThenForget([$key], fn (): bool => $this->redisStore->put($key, $value, $seconds));
    }

    /**
     * @param  array<int|string, mixed>  $values
     */
    public function putMany(array $values, $seconds): bool
    {
        return $this->writeThenForget(array_keys($values), fn (): bool => $this->redisStore->putMany($values, $seconds));
    }

    public function increment($key, $value = 1): int|bool
    {
        return $this->writeThenForget([$key], fn () => $this->redisStore->increment($key, $value));
    }

    public function decrement($key, $value = 1): int|bool
    {
        return $this->writeThenForget([$key], fn () => $this->redisStore->decrement($key, $value));
    }

    public function forever($key, $value): bool
    {
        return $this->writeThenForget([$key], fn (): bool => $this->redisStore->forever($key, $value));
    }

    /**
     * @param  string  $key
     * @param  int  $seconds
     */
    public function touch($key, $seconds): bool
    {
        $storeKey = $this->redisStore->getPrefix().$key;
        $ttl = (int) max(1, $seconds);

        return $this->writeThenForget([$key], fn (): bool => (bool) $this->redisStore->connection()->expire($storeKey, $ttl));
    }

    public function forget($key): bool
    {
        return $this->writeThenForget([$key], fn (): bool => $this->redisStore->forget($key));
    }

    public function flush(): bool
    {
        try {
            return $this->redisStore->flush();
        } finally {
            $this->flushLocally();
        }
    }

    public function getPrefix(): string
    {
        return $this->redisStore->getPrefix();
    }

    public function getFullPrefix(Connection $connection): string
    {
        return $this->getConnectionPrefix($connection).$this->redisStore->getPrefix();
    }

    public function lock($name, $seconds = 0, $owner = null): Lock
    {
        return $this->redisStore->lock($name, $seconds, $owner);
    }

    public function restoreLock($name, $owner): Lock
    {
        return $this->redisStore->restoreLock($name, $owner);
    }

    protected function fetchAndCache(string $key): mixed
    {
        $redisKey = $this->getRedisKey($key);
        $tracker = $this->manager->getTracker();

        $snapshot = $this->snapshot($redisKey);
        $pendingRequest = $tracker->registerPendingRequest($redisKey);
        $value = $this->redisStore->get($key);
        $isCurrent = $tracker->completePendingRequest($pendingRequest);

        if ($isCurrent && $value !== null) {
            $this->putLocally($redisKey, $value, $snapshot);
        }

        return $value;
    }

    /**
     * @return array{epoch: int, read_at: int}|null
     */
    protected function snapshot(string $redisKey): ?array
    {
        $localCache = $this->local();

        return $localCache instanceof RejectsStaleWrites ? $localCache->snapshot($redisKey) : null;
    }

    /**
     * @param  array{epoch: int, read_at: int}|null  $snapshot
     */
    protected function putLocally(string $redisKey, mixed $value, ?array $snapshot): bool
    {
        $localCache = $this->local();

        return $localCache instanceof RejectsStaleWrites && $snapshot !== null
            ? $localCache->putIfUnchanged($redisKey, $value, $snapshot)
            : $localCache->put($redisKey, $value);
    }

    /**
     * @template TResult
     *
     * @param  array<int|string>  $keys
     * @param  Closure(): TResult  $write
     * @return TResult
     */
    protected function writeThenForget(array $keys, Closure $write): mixed
    {
        try {
            return $write();
        } finally {
            $this->forgetLocally($keys);
        }
    }

    /**
     * @param  array<int|string>  $keys
     */
    protected function forgetLocally(array $keys): void
    {
        collect($keys)
            ->map(fn (int|string $key): string => (string) $key)
            ->filter(fn (string $key): bool => $this->shouldCacheLocally($key))
            ->each(function (string $key): void {
                $this->local()->forget($this->getRedisKey($key));
            });
    }

    protected function flushLocally(): void
    {
        if (! $this->isActive()) {
            return;
        }

        $this->local()->flush();
        $this->manager->getTracker()->clearPendingRequests();
    }

    protected function local(): LocalCacheInterface
    {
        return $this->localCache instanceof Closure ? ($this->localCache)() : $this->localCache;
    }

    protected function isActive(): bool
    {
        return $this->enabled && $this->manager->isActive();
    }

    protected function shouldCacheLocally(string $key): bool
    {
        return $this->isActive() && $this->matchesCachePrefix($key);
    }

    protected function canReadLocally(string $key): bool
    {
        if (! $this->shouldCacheLocally($key)) {
            return false;
        }

        return ! $this->manager->isQueueMode() || $this->manager->processQueueInvalidations();
    }

    protected function matchesCachePrefix(string $key): bool
    {
        return $this->cachePrefixes === []
            || array_any($this->cachePrefixes, fn (string $prefix): bool => str_starts_with($key, $prefix));
    }

    protected function getRedisKey(string $key): string
    {
        return $this->getFullPrefix($this->redisStore->connection()).$key;
    }

    protected function getConnectionPrefix(Connection $connection): string
    {
        return match (true) {
            $connection instanceof PhpRedisConnection => $this->getPhpRedisPrefix($connection),
            $connection instanceof PredisConnection => $this->getPredisPrefix($connection),
            default => '',
        };
    }

    protected function getPhpRedisPrefix(PhpRedisConnection $connection): string
    {
        $client = $connection->client();

        if (! $client instanceof Redis && ! $client instanceof RedisCluster) {
            return '';
        }

        /** @var string|false|null $prefix */
        $prefix = $client->getOption(Redis::OPT_PREFIX);

        return $prefix ?: '';
    }

    protected function getPredisPrefix(PredisConnection $connection): string
    {
        /** @var ProcessorInterface|null $processor */
        $processor = $connection->getOptions()->prefix;

        return match (true) {
            $processor === null => '',
            $processor instanceof Stringable => (string) $processor,
            default => throw new RuntimeException('Unable to read the key prefix from Predis processor '.$processor::class),
        };
    }
}
