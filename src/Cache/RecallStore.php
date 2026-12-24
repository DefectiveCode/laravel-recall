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
use DefectiveCode\Recall\Contracts\FencedLocalCache;
use Illuminate\Redis\Connections\PhpRedisConnection;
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
        if (! $this->shouldCacheLocally($key)) {
            return $this->redisStore->get($key);
        }

        if ($this->manager->isQueueMode() && ! $this->manager->processQueueInvalidations()) {
            return $this->redisStore->get($key);
        }

        $redisKey = $this->getRedisKey($key);
        $localCache = $this->local();
        $localValue = $localCache->get($redisKey);

        if ($localValue !== null) {
            return $localValue;
        }

        $fence = $localCache instanceof FencedLocalCache ? $localCache->fence($redisKey) : null;

        $pendingRequest = $this->manager->getTracker()->registerPendingRequest($redisKey);
        $value = $this->redisStore->get($key);

        if ($this->manager->getTracker()->completePendingRequest($pendingRequest) && $value !== null) {
            if ($fence !== null) {
                $localCache->putFenced($redisKey, $value, $fence);
            } else {
                $localCache->put($redisKey, $value);
            }
        }

        return $value;
    }

    /**
     * @param  array<string>  $keys
     * @return array<string, mixed>
     */
    public function many(array $keys): array
    {
        $results = [];

        foreach ($keys as $key) {
            $results[$key] = $this->get($key);
        }

        return $results;
    }

    /**
     * @param  string  $key
     * @param  int  $seconds
     */
    public function add($key, mixed $value, $seconds): bool
    {
        return $this->thenForget(fn (): bool => $this->redisStore->add($key, $value, $seconds), [$key]);
    }

    public function put($key, $value, $seconds): bool
    {
        return $this->thenForget(fn (): bool => $this->redisStore->put($key, $value, $seconds), [$key]);
    }

    /**
     * @param  array<int|string, mixed>  $values
     */
    public function putMany(array $values, $seconds): bool
    {
        return $this->thenForget(fn (): bool => $this->redisStore->putMany($values, $seconds), array_keys($values));
    }

    public function increment($key, $value = 1): int|bool
    {
        return $this->thenForget(fn () => $this->redisStore->increment($key, $value), [$key]);
    }

    public function decrement($key, $value = 1): int|bool
    {
        return $this->thenForget(fn () => $this->redisStore->decrement($key, $value), [$key]);
    }

    public function forever($key, $value): bool
    {
        return $this->thenForget(fn (): bool => $this->redisStore->forever($key, $value), [$key]);
    }

    /**
     * @param  string  $key
     * @param  int  $seconds
     */
    public function touch($key, $seconds): bool
    {
        return $this->thenForget(fn (): bool => (bool) $this->redisStore->connection()->expire(
            $this->redisStore->getPrefix().$key,
            (int) max(1, $seconds),
        ), [$key]);
    }

    public function forget($key): bool
    {
        return $this->thenForget(fn (): bool => $this->redisStore->forget($key), [$key]);
    }

    public function flush(): bool
    {
        try {
            return $this->redisStore->flush();
        } finally {
            if ($this->enabled && $this->manager->isActive()) {
                $this->local()->flush();
                $this->manager->getTracker()->clearPendingRequests();
            }
        }
    }

    public function getPrefix(): string
    {
        return $this->redisStore->getPrefix();
    }

    public function lock($name, $seconds = 0, $owner = null): Lock
    {
        return $this->redisStore->lock($name, $seconds, $owner);
    }

    public function restoreLock($name, $owner): Lock
    {
        return $this->redisStore->restoreLock($name, $owner);
    }

    /**
     * @template TResult
     *
     * @param  Closure(): TResult  $write
     * @param  array<int|string>  $keys
     * @return TResult
     */
    protected function thenForget(Closure $write, array $keys): mixed
    {
        try {
            return $write();
        } finally {
            foreach (array_filter(array_map(strval(...), $keys), $this->shouldCacheLocally(...)) as $key) {
                $this->local()->forget($this->getRedisKey($key));
            }
        }
    }

    protected function local(): LocalCacheInterface
    {
        return $this->localCache instanceof Closure ? ($this->localCache)() : $this->localCache;
    }

    protected function shouldCacheLocally(string $key): bool
    {
        if (! $this->enabled || ! $this->manager->isActive()) {
            return false;
        }

        if (empty($this->cachePrefixes)) {
            return true;
        }

        foreach ($this->cachePrefixes as $prefix) {
            if (str_starts_with($key, $prefix)) {
                return true;
            }
        }

        return false;
    }

    protected function getRedisKey(string $key): string
    {
        return $this->getFullPrefix($this->redisStore->connection()).$key;
    }

    public function getFullPrefix(Connection $connection): string
    {
        return $this->getConnectionPrefix($connection).$this->redisStore->getPrefix();
    }

    protected function getConnectionPrefix(Connection $connection): string
    {
        /** @var string $prefix */
        $prefix = match (true) {
            $connection instanceof PhpRedisConnection && (($client = $connection->client()) instanceof Redis || $client instanceof RedisCluster) => $client->getOption(Redis::OPT_PREFIX) ?: '',
            $connection instanceof PredisConnection => $this->getPredisPrefix($connection),
            default => '',
        };

        return $prefix;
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
