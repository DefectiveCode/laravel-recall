<?php

declare(strict_types=1);

namespace DefectiveCode\Recall\Tests;

use Mockery;
use Mockery\MockInterface;
use DefectiveCode\Recall\RecallManager;
use DefectiveCode\Recall\Tracking\ClientTracker;
use Illuminate\Contracts\Foundation\Application;
use DefectiveCode\Recall\Redis\InvalidationSubscriber;
use DefectiveCode\Recall\Contracts\LocalCacheInterface;

class TrackingManager extends RecallManager
{
    public int $flushes = 0;

    public int $enables = 0;

    public function __construct(Application $app, protected object $client, InvalidationSubscriber $subscriber, object $trackedClient)
    {
        parent::__construct($app);

        $this->subscriber = $subscriber;
        $this->trackedClient = $trackedClient;
        $this->trackingEnabled = true;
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

    public function enableTracking(): void
    {
        $this->enables++;
        $this->trackingEnabled = true;
    }

    protected function dataClient(): object
    {
        return $this->client;
    }
}
