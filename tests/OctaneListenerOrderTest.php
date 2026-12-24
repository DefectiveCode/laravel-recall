<?php

declare(strict_types=1);

namespace DefectiveCode\Recall\Tests;

use Illuminate\Support\Facades\Event;
use Laravel\Octane\OctaneServiceProvider;
use Laravel\Octane\Events\RequestReceived;
use DefectiveCode\Recall\RecallServiceProvider;
use DefectiveCode\Recall\Listeners\ProcessInvalidations;
use Laravel\Octane\Listeners\GiveNewApplicationInstanceToLogManager;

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

    public function testItProcessesInvalidationsAfterOctaneHasPreparedTheLogger(): void
    {
        /** @var array<class-string> $listeners */
        $listeners = Event::getRawListeners()[RequestReceived::class];

        $this->assertContains(GiveNewApplicationInstanceToLogManager::class, $listeners);
        $this->assertSame(ProcessInvalidations::class, end($listeners));
    }
}
