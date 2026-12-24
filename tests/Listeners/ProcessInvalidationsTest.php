<?php

declare(strict_types=1);

namespace DefectiveCode\Recall\Tests\Listeners;

use Mockery;
use Illuminate\Http\Request;
use Illuminate\Log\LogManager;
use Illuminate\Container\Container;
use DefectiveCode\Recall\RecallManager;
use Laravel\Octane\Events\TaskReceived;
use Laravel\Octane\Events\TickReceived;
use DefectiveCode\Recall\Tests\TestCase;
use Laravel\Octane\Events\RequestReceived;
use DefectiveCode\Recall\Listeners\ProcessInvalidations;

class ProcessInvalidationsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->requireOctane();
    }

    public function testItProcessesInvalidationsForRequestsTasksAndTicks(): void
    {
        $manager = Mockery::mock(RecallManager::class);
        $manager->shouldReceive('tryProcessInvalidations')->times(3)->andReturn(true);

        $listener = new ProcessInvalidations($manager);

        $listener->handle(new RequestReceived(app(), app(), new Request));
        $listener->handle(new TaskReceived(app(), app(), null));
        $listener->handle(new TickReceived(app(), app()));
    }

    public function testItCanLogAnOutageAfterThePreviousRequestWasFlushed(): void
    {
        $log = app()->make(LogManager::class);
        $previousRequest = clone app();
        $log->setApplication($previousRequest);
        $previousRequest->flush();
        Container::setInstance(app());

        $manager = Mockery::mock(RecallManager::class);
        $manager->shouldReceive('tryProcessInvalidations')->once()->andReturnUsing(function () use ($log): bool {
            $this->assertSame(config('logging.default'), $log->getDefaultDriver());

            return false;
        });

        (new ProcessInvalidations($manager))->handle(new RequestReceived(app(), clone app(), new Request));
    }
}
