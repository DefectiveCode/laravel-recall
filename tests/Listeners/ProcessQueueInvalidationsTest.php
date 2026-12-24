<?php

declare(strict_types=1);

namespace DefectiveCode\Recall\Tests\Listeners;

use Mockery;
use PHPUnit\Framework\TestCase;
use Illuminate\Contracts\Queue\Job;
use Illuminate\Queue\Events\Looping;
use DefectiveCode\Recall\RecallManager;
use Illuminate\Queue\Events\JobProcessing;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use DefectiveCode\Recall\Listeners\ProcessQueueInvalidations;

class ProcessQueueInvalidationsTest extends TestCase
{
    use MockeryPHPUnitIntegration;

    public function testItActivatesAndDrainsOnLooping(): void
    {
        $manager = Mockery::mock(RecallManager::class);
        $manager->shouldReceive('activateForQueue')->once()->ordered();
        $manager->shouldReceive('isQueueMode')->once()->ordered()->andReturn(true);
        $manager->shouldReceive('processQueueInvalidations')->once()->ordered();

        (new ProcessQueueInvalidations($manager))->handle(new Looping('redis', 'default'));
    }

    public function testItDrainsWithoutActivatingOnJobProcessing(): void
    {
        $manager = Mockery::mock(RecallManager::class);
        $manager->shouldNotReceive('activateForQueue');
        $manager->shouldReceive('isQueueMode')->andReturn(true);
        $manager->shouldReceive('processQueueInvalidations')->once();

        (new ProcessQueueInvalidations($manager))->handle(new JobProcessing('redis', Mockery::mock(Job::class)));
    }

    public function testItIgnoresJobsOutsideQueueMode(): void
    {
        $manager = Mockery::mock(RecallManager::class);
        $manager->shouldReceive('isQueueMode')->andReturn(false);
        $manager->shouldNotReceive('processQueueInvalidations');

        (new ProcessQueueInvalidations($manager))->handle(new JobProcessing('sync', Mockery::mock(Job::class)));
    }
}
