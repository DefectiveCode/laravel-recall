<?php

declare(strict_types=1);

namespace DefectiveCode\Recall;

use Redis;
use Throwable;
use Swoole\Table;
use Predis\Client;
use RuntimeException;
use ReflectionProperty;
use Swoole\Http\Server;
use Illuminate\Cache\CacheManager;
use Illuminate\Redis\RedisManager;
use Predis\Response\ErrorInterface;
use Laravel\Octane\Swoole\WorkerState;
use DefectiveCode\Recall\Cache\LocalCache;
use DefectiveCode\Recall\Cache\RecallStore;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Redis\Connections\Connection;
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

    protected ?object $trackedClient = null;

    protected bool $active = false;

    protected bool $queueMode = false;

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

        $config = $this->app->make(Repository::class);
        /** @var int|string $defaultTtl */
        $defaultTtl = $config->get('recall.local_cache.default_ttl') ?? 3600;
        /** @var int|string $maxEntries */
        $maxEntries = $config->get('recall.queue.max_entries') ?? 1000;
        /** @var int|string $valueSize */
        $valueSize = $config->get('recall.local_cache.value_size') ?? 8192;

        $this->localCache = new ArrayLocalCache([
            'default_ttl' => (int) $defaultTtl,
            'max_entries' => (int) $maxEntries,
            'value_size' => (int) $valueSize,
        ]);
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
        $this->trackedClient = null;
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
        return $this->subscriber ??= new InvalidationSubscriber($this->getRedisConnectionConfig() + [
            'tracking_prefixes' => $this->broadcastsTracking()
                ? $this->buildTrackingPrefixes($this->cachePrefixes(), $this->dataConnection())
                : [],
        ]);
    }

    public function getLocalCache(): LocalCacheInterface
    {
        if ($this->localCache !== null) {
            return $this->localCache;
        }

        $driver = $this->app->make(Repository::class)->get('recall.local_cache.driver') ?? 'apcu';
        /** @var array{key_prefix?: string, default_ttl?: int, table_size?: int, value_size?: int, shared?: bool, epoch_stripes?: int} $config */
        $config = $this->app->make(Repository::class)->get('recall.local_cache') ?? [];

        return $this->localCache = match ($driver) {
            'swoole' => $this->makeSwooleCache($config),
            default => new LocalCache($config),
        };
    }

    /**
     * @param  array{key_prefix?: string, default_ttl?: int, table_size?: int, value_size?: int, shared?: bool, epoch_stripes?: int}  $config
     */
    protected function makeSwooleCache(array $config): LocalCacheInterface
    {
        $tables = $this->sharedTables($config);

        if ($tables !== null) {
            return new SharedSwooleTableCache($tables[0], $tables[1], $tables[2]);
        }

        return new SwooleTableCache($config);
    }

    /**
     * @param  array{key_prefix?: string, default_ttl?: int, table_size?: int, value_size?: int, shared?: bool, epoch_stripes?: int}  $config
     * @return array{0: Table, 1: Table, 2: array{key_prefix?: string, default_ttl?: int, table_size?: int, value_size?: int, shared?: bool, epoch_stripes?: int}}|null
     */
    protected function sharedTables(array $config): ?array
    {
        if (
            ! ($config['shared'] ?? false)
            || ! $this->broadcastsTracking()
            || ! $this->app->bound(Server::class)
            || ! class_exists(WorkerState::class)
        ) {
            return null;
        }

        /** @var array<string, Table> $tables */
        $tables = $this->app->make(WorkerState::class)->tables ?? [];
        $data = $tables[RecallServiceProvider::DATA_TABLE] ?? null;
        $epochs = $tables[RecallServiceProvider::EPOCH_TABLE] ?? null;

        if (! $data instanceof Table || ! $epochs instanceof Table) {
            return null;
        }

        /** @var array<string, array{0: int, 1: int}> $columns */
        $columns = property_exists($data, 'columns') ? (new ReflectionProperty($data, 'columns'))->getValue($data) : [];
        $config['value_size'] = (int) ($columns['value'][1] ?? $config['value_size'] ?? 8192);
        // @phpstan-ignore function.alreadyNarrowedType
        $config['epoch_stripes'] = intdiv(method_exists($epochs, 'getSize') ? $epochs->getSize() : 2 * (int) ($config['epoch_stripes'] ?? 1024), 2);

        return $config['epoch_stripes'] < 1 ? null : [$data, $epochs, $config];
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

        try {
            if (! $subscriber->isConnected()) {
                $subscriber->connect();
                $subscriber->subscribe();
            }

            if (! $this->broadcastsTracking()) {
                $this->enableClientTracking($subscriber->getConnectionId());
                $this->trackedClient = $this->dataClient();
            }
        } catch (Throwable $e) {
            $subscriber->close();

            throw $e;
        }

        $this->trackingEnabled = true;
    }

    public function processInvalidations(): void
    {
        if ($this->trackingEnabled && $this->trackingLost()) {
            $this->getLocalCache()->flush();
            $this->getTracker()->clearPendingRequests();
            $this->disconnect();
        }

        if (! $this->trackingEnabled) {
            $this->enableTracking();
        }

        $this->getTracker()->processInvalidations();
    }

    protected function trackingLost(): bool
    {
        if (! $this->getSubscriber()->isConnected()) {
            return true;
        }

        return ! $this->broadcastsTracking() && $this->trackedClient !== $this->dataClient();
    }

    protected function dataClient(): object
    {
        /** @var Redis|Client $client */
        $client = $this->dataConnection()->client();

        return $client;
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

        $this->trackedClient = null;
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

    protected function enableClientTracking(int $redirectId): void
    {
        /** @var Redis|Client $client */
        $client = $this->dataConnection()->client();

        $this->rawCommand($client, ['CLIENT', 'TRACKING', 'OFF']);
        $this->rawCommand($client, ['CLIENT', 'TRACKING', 'ON', 'REDIRECT', (string) $redirectId]);
    }

    /**
     * @param  Redis|Client  $client
     * @param  array<string>  $args
     */
    protected function rawCommand(object $client, array $args): void
    {
        $result = $client instanceof Redis
            ? $client->rawCommand(...$args)
            : $client->executeRaw($args);

        if ($result === false || $result instanceof ErrorInterface) {
            $error = $client instanceof Redis ? $client->getLastError() : ($result instanceof ErrorInterface ? $result->getMessage() : null);

            if ($client instanceof Redis) {
                $client->clearLastError();
            }

            throw new RuntimeException('Failed to run '.implode(' ', array_slice($args, 0, 3)).': '.($error ?? 'unknown error'));
        }
    }

    /**
     * @param  array<string>  $cachePrefixes
     * @return array<string>
     */
    protected function buildTrackingPrefixes(array $cachePrefixes, Connection $connection): array
    {
        $fullPrefix = $this->store()->getFullPrefix($connection);

        return array_map(fn (string $prefix): string => $fullPrefix.$prefix, $cachePrefixes);
    }

    protected function dataConnection(): Connection
    {
        /** @var string $redisStoreName */
        $redisStoreName = $this->app->make(Repository::class)->get('recall.redis_store') ?? 'redis';
        /** @var string $connectionName */
        $connectionName = $this->app->make(Repository::class)->get("cache.stores.{$redisStoreName}.connection") ?? 'default';

        return $this->app->make(RedisManager::class)->connection($connectionName);
    }

    protected function broadcastsTracking(): bool
    {
        return $this->cachePrefixes() !== [];
    }

    /**
     * @return array<string>
     */
    protected function cachePrefixes(): array
    {
        /** @var array<string> $cachePrefixes */
        $cachePrefixes = $this->app->make(Repository::class)->get('recall.cache_prefixes') ?? [];

        return $cachePrefixes;
    }
}
