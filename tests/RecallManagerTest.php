<?php

declare(strict_types=1);

namespace DefectiveCode\Recall\Tests;

use Mockery;
use Swoole\Table;
use ReflectionMethod;
use RuntimeException;
use ReflectionProperty;
use Swoole\Http\Server;
use Illuminate\Redis\RedisManager;
use Predis\Command\CommandInterface;
use Laravel\Octane\Swoole\WorkerState;
use DefectiveCode\Recall\RecallManager;
use DefectiveCode\Recall\Cache\LocalCache;
use Illuminate\Support\Facades\Exceptions;
use DefectiveCode\Recall\Cache\RecallStore;
use Illuminate\Redis\Connections\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use DefectiveCode\Recall\Cache\ArrayLocalCache;
use DefectiveCode\Recall\Cache\SwooleTableCache;
use DefectiveCode\Recall\Tracking\ClientTracker;
use Predis\Command\Processor\ProcessorInterface;
use DefectiveCode\Recall\Cache\SharedSwooleTableCache;
use DefectiveCode\Recall\Redis\InvalidationSubscriber;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use DefectiveCode\Recall\Exceptions\ConnectionException;

class RecallManagerTest extends TestCase
{
    use MockeryPHPUnitIntegration;

    protected function setUp(): void
    {
        parent::setUp();
        $this->requireApcu();
    }

    protected function configureRedis(): void
    {
        config()->set('cache.stores.redis', [
            'driver' => 'redis',
            'connection' => 'default',
        ]);
        config()->set('database.redis.default', [
            'host' => '127.0.0.1',
            'port' => 6379,
            'database' => 0,
        ]);
    }

    public function testStoreReturnsRecallStoreInstance(): void
    {
        $this->configureRedis();

        $manager = app()->make(RecallManager::class);
        $store = $manager->store();

        $this->assertInstanceOf(RecallStore::class, $store);
    }

    public function testStoreLazyInitialization(): void
    {
        $this->configureRedis();

        $manager = app()->make(RecallManager::class);

        $store1 = $manager->store();
        $store2 = $manager->store();

        $this->assertSame($store1, $store2);
    }

    public function testGetSubscriberReturnsInstance(): void
    {
        $this->configurePredis('');

        $manager = app()->make(RecallManager::class);
        $subscriber = $manager->getSubscriber();

        $this->assertInstanceOf(InvalidationSubscriber::class, $subscriber);
    }

    public function testGetSubscriberLazyInitialization(): void
    {
        $this->configurePredis('');

        $manager = app()->make(RecallManager::class);

        $subscriber1 = $manager->getSubscriber();
        $subscriber2 = $manager->getSubscriber();

        $this->assertSame($subscriber1, $subscriber2);
    }

    public function testGetLocalCacheReturnsApcuByDefault(): void
    {
        config()->set('recall.local_cache.driver', 'apcu');

        $manager = app()->make(RecallManager::class);
        $localCache = $manager->getLocalCache();

        $this->assertInstanceOf(LocalCache::class, $localCache);
    }

    public function testItGetLocalCacheReturnsSwooleWhenConfigured(): void
    {
        $this->requireSwoole();

        config()->set('recall.local_cache.driver', 'swoole');

        $manager = app()->make(RecallManager::class);
        $localCache = $manager->getLocalCache();

        $this->assertInstanceOf(SwooleTableCache::class, $localCache);
    }

    public function testGetLocalCacheLazyInitialization(): void
    {
        $manager = app()->make(RecallManager::class);

        $cache1 = $manager->getLocalCache();
        $cache2 = $manager->getLocalCache();

        $this->assertSame($cache1, $cache2);
    }

    public function testGetTrackerReturnsClientTracker(): void
    {
        $this->configurePredis('');

        $manager = app()->make(RecallManager::class);
        $tracker = $manager->getTracker();

        $this->assertInstanceOf(ClientTracker::class, $tracker);
    }

    public function testGetTrackerLazyInitialization(): void
    {
        $this->configurePredis('');

        $manager = app()->make(RecallManager::class);

        $tracker1 = $manager->getTracker();
        $tracker2 = $manager->getTracker();

        $this->assertSame($tracker1, $tracker2);
    }

    public function testIsConnectedReturnsFalseInitially(): void
    {
        $manager = app()->make(RecallManager::class);

        $this->assertFalse($manager->isConnected());
    }

    public function testDisconnectWhenNotConnected(): void
    {
        $manager = app()->make(RecallManager::class);

        $manager->disconnect();

        $this->assertFalse($manager->isConnected());
    }

    public function testFlushLocalCache(): void
    {
        $manager = app()->make(RecallManager::class);
        $localCache = $manager->getLocalCache();

        $localCache->put('test_key', 'test_value');
        $this->assertEquals('test_value', $localCache->get('test_key'));

        $manager->flushLocalCache();

        $this->assertNull($localCache->get('test_key'));
    }

    public function testUsesCustomRedisStore(): void
    {
        config()->set('recall.redis_store', 'custom_redis');
        config()->set('cache.stores.custom_redis', [
            'driver' => 'redis',
            'connection' => 'cache',
        ]);
        config()->set('database.redis.cache', [
            'host' => '127.0.0.1',
            'port' => 6380,
            'database' => 1,
        ]);

        $manager = app()->make(RecallManager::class);

        $this->assertFalse($manager->isConnected());
    }

    public function testItTracksTheWholeStorePrefixWithoutCachePrefixes(): void
    {
        $this->assertSame(['laravel_cache_'], $this->trackingPrefixes([]));
    }

    public function testItTracksOnlyTheConfiguredCachePrefixes(): void
    {
        $this->assertSame(['laravel_cache_users:', 'laravel_cache_settings:'], $this->trackingPrefixes(['users:', 'settings:']));
    }

    /**
     * @param  array<string>  $cachePrefixes
     */
    protected function trackingPrefixes(array $cachePrefixes): mixed
    {
        $this->configurePredis('');
        config()->set('cache.stores.redis.prefix', 'laravel_cache_');
        config()->set('recall.cache_prefixes', $cachePrefixes);

        return (new ReflectionMethod(RecallManager::class, 'trackingPrefixes'))->invoke(app()->make(RecallManager::class));
    }

    public function testItUsesABoundedArrayCacheInQueueMode(): void
    {
        config()->set('recall.queue.max_entries', 1);

        $manager = $this->queueManager();
        $cache = $manager->getLocalCache();
        $cache->put('a', 1);
        $cache->put('b', 2);

        $this->assertTrue($manager->isQueueMode());
        $this->assertInstanceOf(ArrayLocalCache::class, $cache);
        $this->assertNull($cache->get('a'));
        $this->assertSame(2, $cache->get('b'));
    }

    public function testItDoesNotEnterQueueModeWhenAlreadyActive(): void
    {
        $manager = new RecallManager(app());
        $manager->activate();
        $manager->activateForQueue();

        $this->assertTrue($manager->isActive());
        $this->assertFalse($manager->isQueueMode());
    }

    public function testItResetsQueueStateInAForkedProcess(): void
    {
        $manager = $this->queueManager();
        (new ReflectionProperty(RecallManager::class, 'activePid'))->setValue($manager, getmypid() + 1);

        $this->assertFalse($manager->isActive());

        $manager->activateForQueue();

        $this->assertTrue($manager->isQueueMode());
    }

    public function testItDiscardsLocalValuesAfterTheInvalidationConnectionDrops(): void
    {
        $subscriber = Mockery::mock(InvalidationSubscriber::class);
        $subscriber->shouldReceive('isConnected')->andReturn(true, true, true, false, true);
        $subscriber->shouldReceive('close')->twice();
        $subscriber->shouldReceive('connect')->twice();
        $subscriber->shouldReceive('subscribe')->twice();
        $subscriber->shouldReceive('readInvalidations')->andReturn([]);

        $manager = $this->queueManager($subscriber);
        $manager->processInvalidations();
        $manager->getLocalCache()->put('k', 'v');

        $manager->processInvalidations();
        $this->assertSame('v', $manager->getLocalCache()->get('k'));

        $manager->processInvalidations();
        $this->assertNull($manager->getLocalCache()->get('k'));
    }

    public function testItFallsBackToRedisAndReportsAnOutageOnce(): void
    {
        $exceptions = Exceptions::fake();
        $subscriber = Mockery::mock(InvalidationSubscriber::class);
        $subscriber->shouldReceive('close');
        $subscriber->shouldReceive('connect')->andThrow(new ConnectionException('down'));

        $manager = $this->queueManager($subscriber);

        $this->assertFalse($manager->tryProcessInvalidations());
        $this->assertFalse($manager->isActive());

        $manager->activateForQueue();
        $this->useSubscriber($manager, $subscriber);

        $this->assertFalse($manager->tryProcessInvalidations());
        $exceptions->assertReportedCount(1);
    }

    public function testItDrainsInvalidationsWithoutReconnecting(): void
    {
        $subscriber = Mockery::mock(InvalidationSubscriber::class, ['close' => null, 'isConnected' => true]);
        $subscriber->shouldReceive('readInvalidations')->once()->andReturn(['k']);
        $subscriber->shouldNotReceive('connect');

        $manager = $this->queueManager($subscriber);
        $manager->getLocalCache()->put('k', 'v');
        $manager->drainInvalidations();

        $this->assertNull($manager->getLocalCache()->get('k'));
        $this->assertTrue($manager->isActive());
    }

    public function testItStopsReadingLocallyWhenTheConnectionIsLost(): void
    {
        $subscriber = Mockery::mock(InvalidationSubscriber::class, ['close' => null, 'isConnected' => false]);
        $subscriber->shouldNotReceive('connect');

        $manager = $this->queueManager($subscriber);
        $manager->drainInvalidations();

        $this->assertFalse($manager->isActive());
    }

    public function testItResumesLocalCachingAfterAWorkerStartsDuringAnOutage(): void
    {
        $exceptions = Exceptions::fake();
        $this->configurePredis('');
        config()->set('recall.local_cache.driver', 'swoole');
        $this->requireSwoole();

        $down = Mockery::mock(InvalidationSubscriber::class, ['close' => null]);
        $down->shouldReceive('connect')->andThrow(new ConnectionException('down'));
        $up = Mockery::mock(InvalidationSubscriber::class, ['close' => null, 'connect' => null, 'subscribe' => null, 'isConnected' => true, 'readInvalidations' => []]);

        $manager = new RecallManager(app());
        $this->useSubscriber($manager, $down);
        $this->assertFalse($manager->warm());
        $this->assertFalse($manager->isActive());

        $this->useSubscriber($manager, $down);
        $this->assertFalse($manager->tryProcessInvalidations());
        $exceptions->assertReportedCount(1);

        $this->useSubscriber($manager, $up);
        $this->assertTrue($manager->tryProcessInvalidations());
        $this->assertTrue($manager->isActive());

        $this->useSubscriber($manager, $down);
        (new ReflectionProperty(RecallManager::class, 'trackingEnabled'))->setValue($manager, false);
        $this->assertFalse($manager->tryProcessInvalidations());
        $exceptions->assertReportedCount(2);
    }

    protected function queueManager(?InvalidationSubscriber $subscriber = null): RecallManager
    {
        $manager = new RecallManager(app());
        $manager->activateForQueue();
        $this->useSubscriber($manager, $subscriber);

        return $manager;
    }

    protected function useSubscriber(RecallManager $manager, ?InvalidationSubscriber $subscriber): void
    {
        (new ReflectionProperty(RecallManager::class, 'subscriber'))->setValue($manager, $subscriber);
    }

    public function testItSharesTheOctaneTablesWithoutCachePrefixes(): void
    {
        $this->configureShared(['recall' => $this->table(), 'recall_epochs' => $this->table()]);

        $this->assertInstanceOf(SharedSwooleTableCache::class, app()->make(RecallManager::class)->getLocalCache());
    }

    public function testItUsesAPerWorkerTableWhenTheOctaneTablesDoNotExist(): void
    {
        $this->configureShared([]);

        $this->assertNotInstanceOf(SharedSwooleTableCache::class, app()->make(RecallManager::class)->getLocalCache());
    }

    public function testItUsesAPerWorkerTableOutsideOctane(): void
    {
        $this->configureShared(['recall' => $this->table(), 'recall_epochs' => $this->table()]);
        app()->offsetUnset(Server::class);

        $this->assertNotInstanceOf(SharedSwooleTableCache::class, app()->make(RecallManager::class)->getLocalCache());
    }

    public function testItClearsApcuWhenAWorkerStarts(): void
    {
        config()->set('recall.local_cache.driver', 'apcu');
        $subscriber = Mockery::mock(InvalidationSubscriber::class, ['close' => null, 'connect' => null, 'subscribe' => null]);

        $previous = new RecallManager(app());
        $previous->getLocalCache()->put('k', 'v1');

        $manager = new RecallManager(app());
        $this->useSubscriber($manager, $subscriber);

        $this->assertTrue($manager->warm());
        $this->assertNull($manager->getLocalCache()->get('k'));
    }

    public function testItIgnoresSharedRowsFromBeforeAWorkerSubscribed(): void
    {
        $this->configureShared(['recall' => $this->table(), 'recall_epochs' => $this->table()]);
        $subscriber = Mockery::mock(InvalidationSubscriber::class, ['close' => null, 'connect' => null, 'subscribe' => null]);

        $previous = new RecallManager(app());
        $previous->getLocalCache()->put('k', 'v1');

        $manager = new RecallManager(app());
        $this->useSubscriber($manager, $subscriber);
        $manager->enableTracking();

        $this->assertSame('v1', $previous->getLocalCache()->get('k'));
        $this->assertNull($manager->getLocalCache()->get('k'));
    }

    /**
     * @param  array<string, Table>  $tables
     */
    protected function configureShared(array $tables): void
    {
        $this->requireSwoole();
        require_once __DIR__.'/../vendor/laravel/octane/bin/WorkerState.php';

        config()->set('recall.local_cache.driver', 'swoole');
        config()->set('recall.local_cache.shared', true);
        app()->bind(Server::class, fn () => null);

        $state = new WorkerState;
        $state->tables = $tables;
        app()->instance(WorkerState::class, $state);
    }

    protected function table(): Table
    {
        $table = new Table(64, 1);
        $table->column('value', Table::TYPE_STRING, 1024);
        $table->column('expires_at', Table::TYPE_INT);
        $table->column('epoch', Table::TYPE_INT);
        $table->column('read_at', Table::TYPE_INT);
        $table->create();

        return $table;
    }

    public function testGetFullPrefixWithStorePrefix(): void
    {
        $this->configureRedis();
        config()->set('cache.stores.redis.prefix', 'myapp_');

        $manager = app()->make(RecallManager::class);

        $this->assertEquals('myapp_', $manager->store()->getFullPrefix(Mockery::mock(Connection::class)));
    }

    public function testGetFullPrefixFallsBackToCachePrefix(): void
    {
        $this->configureRedis();
        config()->set('cache.prefix', 'fallback_');

        $manager = app()->make(RecallManager::class);

        $this->assertEquals('fallback_', $manager->store()->getFullPrefix(Mockery::mock(Connection::class)));
    }

    public function testGetFullPrefixIncludesThePredisConnectionPrefix(): void
    {
        $this->configurePredis('app_');

        $store = app()->make(RecallManager::class)->store();

        $this->assertEquals('app_store_', $store->getFullPrefix(app(RedisManager::class)->connection('default')));
    }

    public function testGetFullPrefixThrowsWhenThePredisPrefixCannotBeRead(): void
    {
        $this->configurePredis(new class implements ProcessorInterface
        {
            public function process(CommandInterface $command): void {}
        });

        $store = app()->make(RecallManager::class)->store();

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Unable to read the key prefix from Predis processor');

        $store->getFullPrefix(app(RedisManager::class)->connection('default'));
    }

    protected function configurePredis(string|ProcessorInterface $prefix): void
    {
        $this->configureRedis();
        config()->set('database.redis.client', 'predis');
        config()->set('database.redis.options', ['prefix' => $prefix]);
        config()->set('cache.stores.redis.prefix', 'store_');
    }

    /**
     * @param  array<string, mixed>  $connection
     * @param  array<string, mixed>  $expected
     */
    #[DataProvider('redisConnections')]
    public function testItConnectsTheWayLaravelDoes(array $connection, array $expected): void
    {
        $this->configureRedis();
        config()->set('database.redis.default', [...['host' => 'localhost', 'port' => 6379], ...$connection]);

        /** @var array<string, mixed> $config */
        $config = (new ReflectionMethod(RecallManager::class, 'getRedisConnectionConfig'))->invoke(new RecallManager(app()));

        $this->assertSame($expected, array_intersect_key($config, $expected));
    }

    /**
     * @return array<string, array{array<string, mixed>, array<string, mixed>}>
     */
    public static function redisConnections(): array
    {
        $verifyOff = ['verify_peer' => false];

        return [
            'url' => [['url' => 'redis://cache.test:6380/2'], ['host' => 'cache.test', 'port' => 6380, 'database' => 2, 'scheme' => 'tcp']],
            'url with tls and credentials' => [['url' => 'rediss://app:123@cache.test:6380'], ['host' => 'cache.test', 'password' => '123', 'username' => 'app', 'scheme' => 'tls']],
            'empty url' => [['url' => null], ['host' => 'localhost', 'password' => null, 'username' => null, 'scheme' => 'tcp']],
            'scheme in the host' => [['host' => 'tls://cache.test'], ['host' => 'cache.test', 'scheme' => 'tls']],
            'zero read timeout' => [['read_timeout' => 0, 'timeout' => 2], ['timeout' => 2.0]],
            'no timeouts' => [['read_timeout' => 0, 'timeout' => 0], ['timeout' => 5.0]],
            'unlimited read timeout' => [['read_timeout' => -1], ['timeout' => -1.0]],
            'stream context' => [['context' => ['stream' => $verifyOff]], ['tls_options' => $verifyOff]],
            'ssl context' => [['context' => ['ssl' => $verifyOff]], ['tls_options' => $verifyOff]],
            'flat context' => [['context' => $verifyOff], ['tls_options' => $verifyOff]],
            'predis ssl options' => [['ssl' => $verifyOff], ['tls_options' => $verifyOff]],
        ];
    }
}
