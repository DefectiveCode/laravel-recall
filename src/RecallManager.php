<?php

declare(strict_types=1);

namespace DefectiveCode\Recall;

use Closure;
use Swoole\Table;
use Swoole\Http\Server;
use Illuminate\Support\Str;
use Illuminate\Cache\CacheManager;
use Illuminate\Redis\RedisManager;
use Laravel\Octane\Swoole\WorkerState;
use DefectiveCode\Recall\Cache\LocalCache;
use DefectiveCode\Recall\Cache\RecallStore;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Support\ConfigurationUrlParser;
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

    public function warm(): bool
    {
        return $this->rescueOutage(function (): void {
            $this->activate();
            $this->enableTracking();
        });
    }

    public function drainInvalidations(): void
    {
        if (! $this->isConnected()) {
            $this->deactivate();

            return;
        }

        $this->getTracker()->processInvalidations();
    }

    public function tryProcessInvalidations(): bool
    {
        return $this->rescueOutage($this->processInvalidations(...));
    }

    /**
     * @param  Closure(): void  $callback
     */
    protected function rescueOutage(Closure $callback): bool
    {
        return rescue(function () use ($callback): bool {
            $callback();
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
     * @return array{host: string, port: int, password: string|null, username: string|null, database: int, timeout: float, scheme: string, tls_options: array<string, mixed>}
     */
    protected function getRedisConnectionConfig(): array
    {
        $config = $this->app->make(Repository::class);

        /** @var string $redisStoreName */
        $redisStoreName = $config->get('recall.redis_store') ?? 'redis';
        /** @var string $connectionName */
        $connectionName = $config->get("cache.stores.{$redisStoreName}.connection") ?? 'default';
        /** @var array<string, mixed> $connection */
        $connection = $config->get("database.redis.{$connectionName}") ?? [];
        /** @var array{driver?: string, host?: string, port?: int|string, password?: int|string|null, username?: int|string|null, database?: int|string, read_timeout?: float|int|string|null, timeout?: float|int|string|null, scheme?: string, context?: array<string, mixed>, ssl?: array<string, mixed>} $redisConfig */
        $redisConfig = (new ConfigurationUrlParser)->parseConfiguration($connection);

        $host = $redisConfig['host'] ?? '127.0.0.1';
        $context = $redisConfig['context'] ?? $redisConfig['ssl'] ?? [];
        /** @var array<string, mixed> $tlsOptions */
        $tlsOptions = $context['stream'] ?? $context['ssl'] ?? $context;

        return [
            'host' => Str::afterLast($host, '://'),
            'port' => (int) ($redisConfig['port'] ?? 6379),
            'password' => isset($redisConfig['password']) ? (string) $redisConfig['password'] : null,
            'username' => isset($redisConfig['username']) ? (string) $redisConfig['username'] : null,
            'database' => (int) ($redisConfig['database'] ?? 0),
            'timeout' => (float) ($redisConfig['read_timeout'] ?? 0) ?: (float) ($redisConfig['timeout'] ?? 0) ?: 5.0,
            'scheme' => $redisConfig['driver'] ?? $redisConfig['scheme'] ?? (parse_url($host, PHP_URL_SCHEME) ?: 'tcp'),
            'tls_options' => $tlsOptions,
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
