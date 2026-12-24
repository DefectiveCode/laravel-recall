<?php

declare(strict_types=1);

namespace DefectiveCode\Recall\Tests;

use Illuminate\Support\Facades\Event;
use Laravel\Octane\OctaneServiceProvider;
use Laravel\Octane\Events\RequestReceived;
use DefectiveCode\Recall\RecallServiceProvider;
use DefectiveCode\Recall\Listeners\DrainInvalidations;
use DefectiveCode\Recall\Listeners\ProcessInvalidations;

class OctaneListenerOrderTest extends TestCase
{
    protected function setUp(): void
    {
        $this->requireOctane();
        parent::setUp();
    }

    protected function getPackageProviders($app): array
    {
        return [
            RecallServiceProvider::class,
            OctaneServiceProvider::class,
        ];
    }

    public function testItDrainsBeforeAndReconnectsAfterOctaneListeners(): void
    {
        /** @var array<class-string> $listeners */
        $listeners = Event::getRawListeners()[RequestReceived::class];

        $this->assertGreaterThan(2, count($listeners));
        $this->assertSame(DrainInvalidations::class, $listeners[0]);
        $this->assertSame(ProcessInvalidations::class, end($listeners));
    }
}
