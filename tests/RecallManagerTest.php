<?php

declare(strict_types=1);

namespace DefectiveCode\Recall\Tests;

use Mockery;
use ReflectionClass;
use RuntimeException;
use Illuminate\Redis\RedisManager;
use Predis\Command\CommandInterface;
use DefectiveCode\Recall\RecallManager;
use DefectiveCode\Recall\Cache\LocalCache;
use DefectiveCode\Recall\Cache\RecallStore;
use Illuminate\Redis\Connections\Connection;
use DefectiveCode\Recall\Cache\SwooleTableCache;
use DefectiveCode\Recall\Tracking\ClientTracker;
use Predis\Command\Processor\ProcessorInterface;
use DefectiveCode\Recall\Redis\InvalidationSubscriber;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;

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
        $this->configureRedis();

        $manager = app()->make(RecallManager::class);
        $subscriber = $manager->getSubscriber();

        $this->assertInstanceOf(InvalidationSubscriber::class, $subscriber);
    }

    public function testGetSubscriberLazyInitialization(): void
    {
        $this->configureRedis();

        $manager = app()->make(RecallManager::class);

        $subscriber1 = $manager->getSubscriber();
        $subscriber2 = $manager->getSubscriber();

        $this->assertSame($subscriber1, $subscriber2);
    }

    public function testItGetLocalCacheReturnsApcuByDefault(): void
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

    public function testItGetLocalCacheLazyInitialization(): void
    {
        $manager = app()->make(RecallManager::class);

        $cache1 = $manager->getLocalCache();
        $cache2 = $manager->getLocalCache();

        $this->assertSame($cache1, $cache2);
    }

    public function testGetTrackerReturnsClientTracker(): void
    {
        $this->configureRedis();

        $manager = app()->make(RecallManager::class);
        $tracker = $manager->getTracker();

        $this->assertInstanceOf(ClientTracker::class, $tracker);
    }

    public function testGetTrackerLazyInitialization(): void
    {
        $this->configureRedis();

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

    public function testItBuildTrackingPrefixesAppendsTheFullKeyPrefix(): void
    {
        $this->configureRedis();
        config()->set('cache.stores.redis.prefix', 'laravel_cache_');

        $manager = app()->make(RecallManager::class);

        $method = (new ReflectionClass($manager))->getMethod('buildTrackingPrefixes');

        $prefixes = $method->invoke($manager, ['users:', 'settings:'], Mockery::mock(Connection::class));

        $this->assertSame(['laravel_cache_users:', 'laravel_cache_settings:'], $prefixes);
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

    public function testItExtractsSchemeFromRedisConfig(): void
    {
        $this->configureRedis();
        config()->set('database.redis.default.scheme', 'tls');

        $manager = app()->make(RecallManager::class);

        $reflection = new ReflectionClass($manager);
        $method = $reflection->getMethod('getRedisConnectionConfig');

        /** @var array{scheme: string} $config */
        $config = $method->invoke($manager);

        $this->assertEquals('tls', $config['scheme']);
    }

    public function testItDefaultsSchemeToTcp(): void
    {
        $this->configureRedis();

        $manager = app()->make(RecallManager::class);

        $reflection = new ReflectionClass($manager);
        $method = $reflection->getMethod('getRedisConnectionConfig');

        /** @var array{scheme: string} $config */
        $config = $method->invoke($manager);

        $this->assertEquals('tcp', $config['scheme']);
    }

    public function testItExtractsSslScheme(): void
    {
        $this->configureRedis();
        config()->set('database.redis.default.scheme', 'ssl');

        $manager = app()->make(RecallManager::class);

        $reflection = new ReflectionClass($manager);
        $method = $reflection->getMethod('getRedisConnectionConfig');

        /** @var array{scheme: string} $config */
        $config = $method->invoke($manager);

        $this->assertEquals('ssl', $config['scheme']);
    }
}
