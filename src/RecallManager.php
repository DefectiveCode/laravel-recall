<?php

declare(strict_types=1);

namespace DefectiveCode\Recall;

use Swoole\Table;
use Swoole\Http\Server;
use Illuminate\Cache\CacheManager;
use Illuminate\Redis\RedisManager;
use Laravel\Octane\Swoole\WorkerState;
use DefectiveCode\Recall\Cache\LocalCache;
use DefectiveCode\Recall\Cache\RecallStore;
use Illuminate\Contracts\Config\Repository;
use DefectiveCode\Recall\Cache\ArrayLocalCache;
use DefectiveCode\Recall\Cache\SwooleTableCache;
use DefectiveCode\Recall\Tracking\ClientTracker;
use Illuminate\Contracts\Foundation\Application;
use DefectiveCode\Recall\Cache\SharedSwooleTableCache;
use DefectiveCode\Recall\Redis\InvalidationSubscriber;
use DefectiveCode\Recall\Contracts\LocalCacheInterface;

class RecallManager
{
    protected ?InvalidationSubscriber $subscriber = null;

    protected ?LocalCacheInterface $localCache = null;

    protected ?ClientTracker $tracker = null;

    protected ?RecallStore $store = null;

    protected bool $trackingEnabled = false;

    protected bool $active = false;

    protected bool $queueMode = false;

    protected bool $outageReported = false;

    protected int $activePid = 0;

    public function __construct(
        protected Application $app,
    ) {}

    public function store(): RecallStore
    {
        if ($this->store !== null) {
            return $this->store;
        }

        /** @var string $redisStoreName */
        $redisStoreName = $this->app->make(Repository::class)->get('recall.redis_store') ?? 'redis';
        $redisStore = $this->app->make(CacheManager::class)->store($redisStoreName)->getStore();

        /** @var array{enabled?: bool, cache_prefixes?: array<string>} $config */
        $config = [
            'enabled' => $this->app->make(Repository::class)->get('recall.enabled') ?? true,
            'cache_prefixes' => $this->app->make(Repository::class)->get('recall.cache_prefixes') ?? [],
        ];

        $this->store = new RecallStore(
            redisStore: $redisStore,
            localCache: fn (): LocalCacheInterface => $this->getLocalCache(),
            manager: $this,
            config: $config,
        );

        return $this->store;
    }

    public function activate(): void
    {
        if ($this->isActive()) {
            return;
        }

        $this->active = true;
        $this->activePid = (int) getmypid();
    }

    public function activateForQueue(): void
    {
        if ($this->isActive()) {
            return;
        }

        $this->activate();
        $this->queueMode = true;
        $this->tracker = null;

        /** @var array{default_ttl?: int, value_size?: int} $localCacheConfig */
        $localCacheConfig = $this->app->make(Repository::class)->get('recall.local_cache') ?? [];
        /** @var array{max_entries?: int} $queueConfig */
        $queueConfig = $this->app->make(Repository::class)->get('recall.queue') ?? [];

        $this->localCache = new ArrayLocalCache([...$localCacheConfig, ...$queueConfig]);
    }

    public function isActive(): bool
    {
        if ($this->active && getmypid() !== $this->activePid) {
            $this->reset();
        }

        return $this->active;
    }

    public function deactivate(): void
    {
        $this->disconnect();
        $this->reset();
    }

    protected function reset(): void
    {
        $this->subscriber = null;
        $this->tracker = null;
        $this->localCache = null;
        $this->trackingEnabled = false;
        $this->active = false;
        $this->queueMode = false;
    }

    public function isQueueMode(): bool
    {
        return $this->isActive() && $this->queueMode;
    }

    public function getSubscriber(): InvalidationSubscriber
    {
        return $this->subscriber ??= new InvalidationSubscriber([
            ...$this->getRedisConnectionConfig(),
            'tracking_prefixes' => $this->trackingPrefixes(),
        ]);
    }

    public function getLocalCache(): LocalCacheInterface
    {
        if ($this->localCache !== null) {
            return $this->localCache;
        }

        $driver = $this->app->make(Repository::class)->get('recall.local_cache.driver') ?? 'apcu';
        /** @var array{key_prefix?: string, default_ttl?: int, table_size?: int, value_size?: int, shared?: bool} $config */
        $config = $this->app->make(Repository::class)->get('recall.local_cache') ?? [];

        return $this->localCache = match ($driver) {
            'swoole' => $this->makeSwooleCache($config),
            default => new LocalCache($config),
        };
    }

    /**
     * @param  array{key_prefix?: string, default_ttl?: int, table_size?: int, value_size?: int, shared?: bool}  $config
     */
    protected function makeSwooleCache(array $config): LocalCacheInterface
    {
        if (! ($config['shared'] ?? false) || ! $this->app->bound(Server::class)) {
            return new SwooleTableCache($config);
        }

        /** @var array<string, Table> $tables */
        $tables = $this->app->make(WorkerState::class)->tables;

        if (! isset($tables[RecallServiceProvider::DATA_TABLE], $tables[RecallServiceProvider::EPOCH_TABLE])) {
            return new SwooleTableCache($config);
        }

        return new SharedSwooleTableCache(
            $tables[RecallServiceProvider::DATA_TABLE],
            $tables[RecallServiceProvider::EPOCH_TABLE],
            $config,
        );
    }

    public function getTracker(): ClientTracker
    {
        return $this->tracker ??= new ClientTracker(
            $this->getSubscriber(),
            $this->getLocalCache(),
        );
    }

    public function enableTracking(): void
    {
        if ($this->trackingEnabled) {
            return;
        }

        $subscriber = $this->getSubscriber();
        $subscriber->close();
        $subscriber->connect();
        $subscriber->subscribe();

        $this->trackingEnabled = true;

        $localCache = $this->getLocalCache();

        if ($localCache instanceof SharedSwooleTableCache) {
            $localCache->ignoreEarlierRows();
        }
    }

    public function processInvalidations(): void
    {
        $this->activate();

        if (! $this->trackingEnabled || ! $this->isConnected()) {
            $this->trackingEnabled = false;
            $this->enableTracking();

            if (! $this->getLocalCache() instanceof SharedSwooleTableCache) {
                $this->flushLocalCache();
            }

            $this->getTracker()->clearPendingRequests();
        }

        $this->getTracker()->processInvalidations();
    }

    public function processQueueInvalidations(): bool
    {
        return rescue(function (): bool {
            $this->processInvalidations();
            $this->outageReported = false;

            return true;
        }, function (): bool {
            $this->deactivate();
            $this->outageReported = true;

            return false;
        }, ! $this->outageReported);
    }

    public function flushLocalCache(): void
    {
        $this->getLocalCache()->flush();
    }

    public function disconnect(): void
    {
        if ($this->subscriber !== null) {
            $this->subscriber->close();
        }

        $this->trackingEnabled = false;
    }

    public function isConnected(): bool
    {
        return $this->subscriber !== null && $this->subscriber->isConnected();
    }

    /**
     * @return array{host: string, port: int, password?: string|null, username?: string|null, database?: int, timeout?: float, scheme?: string}
     */
    protected function getRedisConnectionConfig(): array
    {
        /** @var string $redisStoreName */
        $redisStoreName = $this->app->make(Repository::class)->get('recall.redis_store') ?? 'redis';
        /** @var string $connectionName */
        $connectionName = $this->app->make(Repository::class)->get("cache.stores.{$redisStoreName}.connection") ?? 'default';
        /** @var array{host?: string, port?: int|string, password?: ?string, username?: ?string, database?: int|string, read_timeout?: float|int|string, timeout?: float|int|string, scheme?: string} $redisConfig */
        $redisConfig = $this->app->make(Repository::class)->get("database.redis.{$connectionName}") ?? [];

        return [
            'host' => $redisConfig['host'] ?? '127.0.0.1',
            'port' => (int) ($redisConfig['port'] ?? 6379),
            'password' => $redisConfig['password'] ?? null,
            'username' => $redisConfig['username'] ?? null,
            'database' => (int) ($redisConfig['database'] ?? 0),
            'timeout' => (float) ($redisConfig['read_timeout'] ?? $redisConfig['timeout'] ?? 5.0),
            'scheme' => $redisConfig['scheme'] ?? 'tcp',
        ];
    }

    /**
     * @return array<string>
     */
    protected function trackingPrefixes(): array
    {
        /** @var string $redisStoreName */
        $redisStoreName = $this->app->make(Repository::class)->get('recall.redis_store') ?? 'redis';
        /** @var string|null $connectionName */
        $connectionName = $this->app->make(Repository::class)->get("cache.stores.{$redisStoreName}.connection");
        /** @var array<string> $cachePrefixes */
        $cachePrefixes = $this->app->make(Repository::class)->get('recall.cache_prefixes') ?: [''];

        $fullPrefix = $this->store()->getFullPrefix($this->app->make(RedisManager::class)->connection($connectionName));

        return array_map(fn (string $prefix): string => $fullPrefix.$prefix, $cachePrefixes);
    }
}
