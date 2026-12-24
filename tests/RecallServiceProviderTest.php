<?php

declare(strict_types=1);

namespace DefectiveCode\Recall\Tests;

use Redis;
use Illuminate\Support\Str;
use Illuminate\Cache\Repository;
use Illuminate\Cache\RateLimiter;
use Illuminate\Events\Dispatcher;
use Illuminate\Cache\CacheManager;
use Illuminate\Queue\Events\Looping;
use Illuminate\Support\Facades\Event;
use DefectiveCode\Recall\RecallManager;
use Laravel\Octane\Events\TaskReceived;
use Laravel\Octane\Events\WorkerStarting;
use Illuminate\Queue\Events\JobProcessing;
use Laravel\Octane\Events\RequestReceived;
use DefectiveCode\Recall\Cache\RecallStore;
use Illuminate\Queue\Events\WorkerStopping;
use Orchestra\Testbench\Attributes\WithConfig;
use PHPUnit\Framework\Attributes\DataProvider;
use DefectiveCode\Recall\RecallServiceProvider;

class RecallServiceProviderTest extends TestCase
{
    public function testItRegistersOctaneListenersWhenEnabled(): void
    {
        $this->requireOctane();

        $this->assertTrue(Event::hasListeners(WorkerStarting::class));
        $this->assertTrue(Event::hasListeners(RequestReceived::class));
    }

    public function testItDoesNotRegisterOctaneListenersWhenDisabled(): void
    {
        $this->requireOctane();

        config()->set('recall.enabled', false);
        $events = new Dispatcher(app());
        app()->instance('events', $events);

        (new RecallServiceProvider(app()))->boot();

        $this->assertFalse($events->hasListeners(WorkerStarting::class));
        $this->assertFalse($events->hasListeners(RequestReceived::class));
    }

    public function testItSharesTheBootedRecallManagerWithOctaneSandboxes(): void
    {
        $this->requireOctane();

        $sandbox = clone app();

        $this->assertSame(app()->make(RecallManager::class), $sandbox->make(RecallManager::class));
    }

    public function testRegistersRecallManagerSingleton(): void
    {
        $manager1 = app()->make(RecallManager::class);
        $manager2 = app()->make(RecallManager::class);

        $this->assertSame($manager1, $manager2);
    }

    public function testRegistersRecallAlias(): void
    {
        $manager = app()->make('recall');

        $this->assertInstanceOf(RecallManager::class, $manager);
    }

    public function testMergesConfig(): void
    {
        $this->assertTrue(config()->has('recall'));
        $this->assertTrue(config()->has('recall.enabled'));
        $this->assertTrue(config()->has('recall.local_cache'));
    }

    public function testRegistersCacheDriver(): void
    {
        $this->requireApcu();

        config()->set('cache.stores.recall_test', [
            'driver' => 'recall',
        ]);
        config()->set('cache.stores.redis', [
            'driver' => 'redis',
            'connection' => 'default',
        ]);
        config()->set('database.redis.default', [
            'host' => '127.0.0.1',
            'port' => 6379,
            'database' => 0,
        ]);

        $cache = app(CacheManager::class)->store('recall_test');

        $this->assertInstanceOf(Repository::class, $cache);
    }

    public function testConfigDefaultValues(): void
    {
        $this->assertTrue(config('recall.enabled'));
        $this->assertEquals('redis', config('recall.redis_store'));
        $this->assertEquals([], config('recall.cache_prefixes'));
        $this->assertEquals('apcu', config('recall.local_cache.driver'));
        $this->assertEquals('recall:', config('recall.local_cache.key_prefix'));
        $this->assertEquals(3600, config('recall.local_cache.default_ttl'));
        $this->assertTrue(config('recall.listeners.warm'));
        $this->assertFalse(config('recall.listeners.tick'));
        $this->assertTrue(config('recall.listeners.queue'));
        $this->assertFalse(config('recall.local_cache.shared'));
        $this->assertSame(1000, config('recall.queue.max_entries'));
    }

    public function testItRegistersOctaneTablesOnlyWhenSharedWithSwoole(): void
    {
        $this->registerWith(['driver' => 'swoole', 'shared' => false]);
        $this->assertNull(config()->get('octane.tables'));

        $this->registerWith(['driver' => 'apcu', 'shared' => true]);
        $this->assertNull(config()->get('octane.tables'));

        $this->registerWith(['driver' => 'swoole', 'shared' => true, 'table_size' => 128]);

        $tables = config()->array('octane.tables');
        $this->assertSame(['value' => 'string:8192', 'expires_at' => 'int', 'epoch' => 'int', 'read_at' => 'int'], $tables['recall:128']);
        $this->assertSame(['epoch' => 'int'], $tables['recall_epochs:256']);
    }

    public function testItDoesNotRegisterOctaneTablesWhenDisabled(): void
    {
        config()->set('recall.enabled', false);

        $this->registerWith(['driver' => 'swoole', 'shared' => true]);

        $this->assertNull(config()->get('octane.tables'));
    }

    public function testItRegistersQueueAndTaskListeners(): void
    {
        $events = $this->bootWith(['recall.listeners.queue' => true]);

        $this->assertTrue($events->hasListeners(TaskReceived::class));
        $this->assertTrue($events->hasListeners(Looping::class));
        $this->assertTrue($events->hasListeners(JobProcessing::class));
        $this->assertTrue($events->hasListeners(WorkerStopping::class));
    }

    public function testItDoesNotRegisterQueueListenersWhenTurnedOff(): void
    {
        $this->assertFalse($this->bootWith(['recall.listeners.queue' => false])->hasListeners(Looping::class));
        $this->assertFalse($this->bootWith(['recall.listeners.queue' => true, 'recall.enabled' => false])->hasListeners(Looping::class));
    }

    /**
     * @param  array<string, bool>  $config
     */
    protected function bootWith(array $config): Dispatcher
    {
        config()->set($config);
        $events = new Dispatcher(app());
        app()->instance('events', $events);

        (new RecallServiceProvider(app()))->boot();

        return $events;
    }

    public function testItKeepsExistingOctaneTablesWhenRegisteringSharedTables(): void
    {
        $existing = ['example:1000' => ['name' => 'string:1000']];
        config()->set('octane.tables', $existing);

        $this->registerWith(['driver' => 'swoole', 'shared' => true, 'table_size' => 128]);
        $this->registerWith(['driver' => 'swoole', 'shared' => true, 'table_size' => 128]);

        $tables = config()->array('octane.tables');
        $this->assertSame($existing['example:1000'], $tables['example:1000']);
        $this->assertCount(3, $tables);
    }

    /**
     * @param  array<string, int>  $options
     */
    #[WithConfig('cache.default', 'recall')]
    #[WithConfig('cache.stores.recall', ['driver' => 'recall'])]
    #[DataProvider('packedConnections')]
    public function testItCountsRateLimiterHitsWhenRecallIsTheDefaultStore(array $options): void
    {
        config()->set('cache.stores.redis', ['driver' => 'redis', 'connection' => 'default']);
        config()->set('database.redis.client', 'phpredis');
        config()->set('database.redis.options', $options);
        config()->set('database.redis.default', ['host' => '127.0.0.1', 'port' => 6379, 'database' => 0]);

        $this->assertInstanceOf(RecallStore::class, cache()->getStore());

        $limiter = app(RateLimiter::class);
        $key = 'recall-limiter-'.Str::uuid();

        $this->assertSame(1, $limiter->hit($key));
        $this->assertSame(2, $limiter->hit($key));
        $this->assertSame(3, $limiter->hit($key));
        $this->assertTrue($limiter->tooManyAttempts($key, 3));

        $limiter->clear($key);
    }

    /**
     * @return array<string, array{array<string, int>}>
     */
    public static function packedConnections(): array
    {
        return [
            'serializer' => [['serializer' => Redis::SERIALIZER_PHP]],
            ...(defined('Redis::COMPRESSION_LZ4') ? ['compression' => [['compression' => Redis::COMPRESSION_LZ4]]] : []),
        ];
    }

    public function testItPointsTheRateLimiterAtTheWrappedRedisStoreWhenRecallIsTheDefault(): void
    {
        config()->set('cache.stores.fast', ['driver' => 'recall']);
        config()->set('cache.default', 'fast');
        config()->set('recall.redis_store', 'backing');

        (new RecallServiceProvider(app()))->register();

        $this->assertSame('backing', config('cache.limiter'));
    }

    public function testItLeavesAnExplicitRateLimiterStoreAlone(): void
    {
        config()->set('cache.stores.fast', ['driver' => 'recall']);
        config()->set('cache.default', 'fast');
        config()->set('cache.limiter', 'fast');

        (new RecallServiceProvider(app()))->register();

        $this->assertSame('fast', config('cache.limiter'));
    }

    public function testItLeavesTheRateLimiterStoreUnsetWhenRecallIsNotTheDefault(): void
    {
        config()->set('cache.stores.recall', ['driver' => 'recall']);
        config()->set('cache.default', 'redis');

        (new RecallServiceProvider(app()))->register();

        $this->assertNull(config('cache.limiter'));
    }

    /**
     * @param  array<string, mixed>  $localCache
     */
    protected function registerWith(array $localCache): void
    {
        config()->set('recall.local_cache', $localCache + (array) config('recall.local_cache'));

        (new RecallServiceProvider(app()))->register();
    }
}
