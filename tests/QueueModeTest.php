<?php

declare(strict_types=1);

namespace DefectiveCode\Recall\Tests;

use Mockery;
use stdClass;
use RuntimeException;
use ReflectionProperty;
use Mockery\MockInterface;
use Illuminate\Cache\RedisStore;
use Illuminate\Events\Dispatcher;
use Illuminate\Contracts\Queue\Job;
use Illuminate\Queue\Events\Looping;
use Illuminate\Support\Facades\Event;
use DefectiveCode\Recall\RecallManager;
use Laravel\Octane\Events\TaskReceived;
use Illuminate\Queue\Events\JobProcessing;
use DefectiveCode\Recall\Cache\RecallStore;
use Illuminate\Redis\Connections\Connection;
use DefectiveCode\Recall\Cache\ArrayLocalCache;
use DefectiveCode\Recall\RecallServiceProvider;
use DefectiveCode\Recall\Tracking\ClientTracker;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Contracts\Foundation\Application;
use DefectiveCode\Recall\Tracking\PendingRequest;
use DefectiveCode\Recall\Redis\InvalidationSubscriber;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use DefectiveCode\Recall\Contracts\LocalCacheInterface;
use DefectiveCode\Recall\Listeners\ProcessQueueInvalidations;

class QueueModeTest extends TestCase
{
    use MockeryPHPUnitIntegration;

    public function testItPassesThroughWhenTheManagerIsInactive(): void
    {
        $redisStore = Mockery::mock(RedisStore::class);
        $redisStore->shouldReceive('get')->with('key')->once()->andReturn('value');
        $redisStore->shouldReceive('put')->with('key', 'new', 10)->once()->andReturn(true);

        $localCache = Mockery::mock(LocalCacheInterface::class);
        $localCache->shouldNotReceive('get');
        $localCache->shouldNotReceive('put');
        $localCache->shouldNotReceive('forget');

        $store = new RecallStore($redisStore, $localCache, new RecallManager(app()));

        $this->assertSame('value', $store->get('key'));
        $this->assertTrue($store->put('key', 'new', 10));
    }

    public function testItActivatesOnLooping(): void
    {
        $manager = Mockery::mock(RecallManager::class);
        $manager->shouldReceive('activateForQueue')->once();
        $manager->shouldReceive('isQueueMode')->andReturn(true);
        $manager->shouldReceive('processInvalidations')->once();

        (new ProcessQueueInvalidations($manager))->handle(new Looping('redis', 'default'));
    }

    public function testItDrainsInvalidationsOnJobProcessingWhenActive(): void
    {
        $manager = Mockery::mock(RecallManager::class);
        $manager->shouldNotReceive('activateForQueue');
        $manager->shouldReceive('isQueueMode')->andReturn(true);
        $manager->shouldReceive('processInvalidations')->once();

        (new ProcessQueueInvalidations($manager))->handle(new JobProcessing('redis', Mockery::mock(Job::class)));
    }

    public function testItDoesNotDrainOnJobProcessingWhenNotInQueueMode(): void
    {
        $manager = Mockery::mock(RecallManager::class);
        $manager->shouldReceive('isQueueMode')->andReturn(false);
        $manager->shouldNotReceive('deactivate');
        $manager->shouldNotReceive('processInvalidations');

        (new ProcessQueueInvalidations($manager))->handle(new JobProcessing('redis', Mockery::mock(Job::class)));
    }

    public function testItUsesAnArrayLocalCacheInQueueMode(): void
    {
        config()->set('recall.queue.max_entries', 5);
        $manager = new RecallManager(app());

        $this->assertFalse($manager->isActive());

        $manager->activateForQueue();

        $this->assertTrue($manager->isActive());
        $this->assertTrue($manager->isQueueMode());
        $this->assertInstanceOf(ArrayLocalCache::class, $manager->getLocalCache());
    }

    public function testItDoesNotEnterQueueModeWhenAlreadyActive(): void
    {
        $manager = new RecallManager(app());
        $manager->activate();
        $manager->activateForQueue();

        $this->assertTrue($manager->isActive());
        $this->assertFalse($manager->isQueueMode());
    }

    public function testItDrainsInvalidationsBeforeServingAQueueModeLocalHit(): void
    {
        $redisStore = Mockery::mock(RedisStore::class);
        $redisStore->shouldReceive('getPrefix')->andReturn('p:');
        $redisStore->shouldReceive('connection')->andReturn(Mockery::mock(Connection::class));

        $cache = new ArrayLocalCache;
        $cache->put('p:key', 'stale');

        $manager = Mockery::mock(RecallManager::class);
        $manager->shouldReceive('isActive')->andReturn(true);
        $manager->shouldReceive('isQueueMode')->andReturn(true);
        $manager->shouldReceive('processInvalidations')->once()->andReturnUsing(function () use ($cache): void {
            $cache->forget('p:key');
        });
        $manager->shouldReceive('getTracker')->andReturn(
            Mockery::mock(ClientTracker::class, function (MockInterface $tracker): void {
                $tracker->shouldReceive('registerPendingRequest')->andReturn(new PendingRequest('p:key'));
                $tracker->shouldReceive('completePendingRequest')->andReturn(false);
            })
        );
        $redisStore->shouldReceive('get')->with('key')->once()->andReturn('fresh');

        $store = new RecallStore($redisStore, $cache, $manager);

        $this->assertSame('fresh', $store->get('key'));
    }

    public function testItResetsQueueStateWhenThePidChanges(): void
    {
        $manager = new RecallManager(app());
        $manager->activateForQueue();

        $pid = new ReflectionProperty(RecallManager::class, 'activePid');
        $pid->setValue($manager, getmypid() + 1);

        $this->assertFalse($manager->isActive());
        $this->assertFalse($manager->isQueueMode());

        $manager->activateForQueue();

        $this->assertTrue($manager->isQueueMode());
    }

    public function testItRegistersQueueListenersWhenEnabled(): void
    {
        $this->bootProviderWith(true, true);

        $this->assertTrue(Event::hasListeners(Looping::class));
        $this->assertTrue(Event::hasListeners(JobProcessing::class));
    }

    public function testItDoesNotRegisterQueueListenersWhenQueueListenerIsOff(): void
    {
        $this->bootProviderWith(true, false);

        $this->assertFalse(Event::hasListeners(Looping::class));
        $this->assertFalse(Event::hasListeners(JobProcessing::class));
    }

    public function testItDoesNotRegisterQueueListenersWhenRecallIsDisabled(): void
    {
        $this->bootProviderWith(false, true);

        $this->assertFalse(Event::hasListeners(Looping::class));
    }

    protected function bootProviderWith(bool $enabled, bool $queue): void
    {
        config()->set('recall.enabled', $enabled);
        config()->set('recall.listeners.queue', $queue);
        app()->instance('events', new Dispatcher(app()));

        (new RecallServiceProvider(app()))->boot();
    }

    public function testItDeactivatesAndStaysPassThroughWhenEnablingTrackingFails(): void
    {
        $manager = Mockery::mock(RecallManager::class);
        $manager->shouldReceive('activateForQueue')->once();
        $manager->shouldReceive('isQueueMode')->andReturn(true);
        $manager->shouldReceive('processInvalidations')->once()->andThrow(new RuntimeException('redis down'));
        $manager->shouldReceive('deactivate')->once();

        $handler = Mockery::mock(ExceptionHandler::class);
        $handler->shouldReceive('report')->once();
        app()->instance(ExceptionHandler::class, $handler);

        (new ProcessQueueInvalidations($manager))->handle(new Looping('redis', 'default'));
    }

    public function testItFlushesAndReEnablesTrackingWhenTheSubscriberIsDisconnected(): void
    {
        $client = new stdClass;
        $subscriber = Mockery::mock(InvalidationSubscriber::class);
        $subscriber->shouldReceive('isConnected')->andReturn(false);
        $subscriber->shouldReceive('close')->once();
        $manager = new TrackingManager(app(), $client, $subscriber, $client);

        $manager->processInvalidations();

        $this->assertSame(1, $manager->flushes);
        $this->assertSame(1, $manager->enables);
    }

    public function testItFlushesAndReEnablesTrackingWhenTheDataClientIsReplaced(): void
    {
        $subscriber = Mockery::mock(InvalidationSubscriber::class);
        $subscriber->shouldReceive('isConnected')->andReturn(true);
        $subscriber->shouldReceive('close')->once();
        $manager = new TrackingManager(app(), new stdClass, $subscriber, new stdClass);

        $manager->processInvalidations();

        $this->assertSame(1, $manager->flushes);
        $this->assertSame(1, $manager->enables);
    }

    public function testItDoesNotFlushWhenTrackingIsIntact(): void
    {
        $client = new stdClass;
        $subscriber = Mockery::mock(InvalidationSubscriber::class);
        $subscriber->shouldReceive('isConnected')->andReturn(true);
        $manager = new TrackingManager(app(), $client, $subscriber, $client);

        $manager->processInvalidations();

        $this->assertSame(0, $manager->flushes);
        $this->assertSame(0, $manager->enables);
    }

    public function testItFlushesTheLocalCacheAfterRedisOnFlush(): void
    {
        $order = [];

        $redisStore = Mockery::mock(RedisStore::class);
        $redisStore->shouldReceive('flush')->once()->andReturnUsing(function () use (&$order): bool {
            $order[] = 'redis';

            return true;
        });

        $cache = Mockery::mock(LocalCacheInterface::class);
        $cache->shouldReceive('flush')->once()->andReturnUsing(function () use (&$order): bool {
            $order[] = 'local';

            return true;
        });

        $tracker = Mockery::mock(ClientTracker::class);
        $tracker->shouldReceive('clearPendingRequests')->once();

        $manager = Mockery::mock(RecallManager::class);
        $manager->shouldReceive('isActive')->andReturn(true);
        $manager->shouldReceive('getTracker')->andReturn($tracker);

        (new RecallStore($redisStore, $cache, $manager))->flush();

        $this->assertSame(['redis', 'local'], $order);
    }

    public function testItReconnectsWithoutDataConnectionTrackingWhenOnlyTheSubscriberDies(): void
    {
        config()->set('recall.cache_prefixes', ['users:']);
        $client = new stdClass;

        $subscriber = Mockery::mock(InvalidationSubscriber::class);
        $subscriber->shouldReceive('isConnected')->andReturn(false, false, true);
        $subscriber->shouldReceive('close');
        $subscriber->shouldReceive('connect')->once();
        $subscriber->shouldReceive('subscribe')->once();

        $manager = new class(app(), $client, $subscriber) extends RecallManager
        {
            public int $flushes = 0;

            public int $dataTrackingCalls = 0;

            public function __construct(Application $app, protected object $client, protected InvalidationSubscriber $fake)
            {
                parent::__construct($app);
                $this->trackingEnabled = true;
                $this->trackedClient = $client;
            }

            public function getSubscriber(): InvalidationSubscriber
            {
                return $this->fake;
            }

            public function getLocalCache(): LocalCacheInterface
            {
                return Mockery::mock(LocalCacheInterface::class, function (MockInterface $cache): void {
                    $cache->shouldReceive('flush')->andReturnUsing(function (): bool {
                        $this->flushes++;

                        return true;
                    });
                });
            }

            public function getTracker(): ClientTracker
            {
                return Mockery::mock(ClientTracker::class, function (MockInterface $tracker): void {
                    $tracker->shouldReceive('clearPendingRequests');
                    $tracker->shouldReceive('processInvalidations');
                });
            }

            protected function enableClientTracking(int $redirectId): void
            {
                $this->dataTrackingCalls++;
            }

            protected function dataClient(): object
            {
                return $this->client;
            }
        };

        $manager->processInvalidations();

        $this->assertSame(1, $manager->flushes);
        $this->assertSame(0, $manager->dataTrackingCalls);
    }

    public function testItSendsTrackingOffBeforeOnInDefaultMode(): void
    {
        $client = new class
        {
            /** @var array<int, array<string>> */
            public array $commands = [];

            /**
             * @param  array<string>  $args
             */
            public function executeRaw(array $args): string
            {
                $this->commands[] = $args;

                return 'OK';
            }
        };

        $manager = new class(app(), $client) extends RecallManager
        {
            public function __construct(Application $app, protected object $fake)
            {
                parent::__construct($app);
            }

            public function enable(int $id): void
            {
                $this->enableClientTracking($id);
            }

            protected function dataConnection(): Connection
            {
                return Mockery::mock(Connection::class, ['client' => $this->fake]);
            }
        };

        $manager->enable(9);

        $this->assertSame(['CLIENT', 'TRACKING', 'OFF'], $client->commands[0]);
        $this->assertSame(['CLIENT', 'TRACKING', 'ON', 'REDIRECT', '9'], $client->commands[1]);
    }

    public function testItFailsWhenTrackingCommandReturnsFalse(): void
    {
        $client = new class
        {
            /**
             * @param  array<string>  $args
             */
            public function executeRaw(array $args): bool
            {
                return false;
            }
        };

        $manager = new class(app(), $client) extends RecallManager
        {
            public function __construct(Application $app, protected object $fake)
            {
                parent::__construct($app);
            }

            public function enable(int $id): void
            {
                $this->enableClientTracking($id);
            }

            protected function dataConnection(): Connection
            {
                return Mockery::mock(Connection::class, ['client' => $this->fake]);
            }
        };

        $this->expectException(RuntimeException::class);

        $manager->enable(9);
    }

    public function testItReportsAnOutageOnlyOnce(): void
    {
        $manager = Mockery::mock(RecallManager::class);
        $manager->shouldReceive('activateForQueue');
        $manager->shouldReceive('isQueueMode')->andReturn(true);
        $manager->shouldReceive('processInvalidations')->andThrow(new RuntimeException('down'));
        $manager->shouldReceive('deactivate');

        $handler = Mockery::mock(ExceptionHandler::class);
        $handler->shouldReceive('report')->once();
        app()->instance(ExceptionHandler::class, $handler);

        $listener = new ProcessQueueInvalidations($manager);
        $listener->handle(new Looping('redis', 'default'));
        $listener->handle(new Looping('redis', 'default'));
    }

    public function testItRegistersTheTaskReceivedListener(): void
    {
        $this->bootProviderWith(true, true);

        $this->assertTrue(Event::hasListeners(TaskReceived::class));
    }

    public function testItDoesNotDeactivateAnOctaneWorkerOnJobProcessing(): void
    {
        $manager = new RecallManager(app());
        $manager->activate();

        (new ProcessQueueInvalidations($manager))->handle(new JobProcessing('sync', Mockery::mock(Job::class)));

        $this->assertTrue($manager->isActive());
    }
}
