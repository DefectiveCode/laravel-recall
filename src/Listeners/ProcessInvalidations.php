<?php

declare(strict_types=1);

namespace DefectiveCode\Recall\Listeners;

use DefectiveCode\Recall\RecallManager;
use Laravel\Octane\Events\TaskReceived;
use Laravel\Octane\Events\TickReceived;
use Laravel\Octane\Events\RequestReceived;
use Laravel\Octane\Listeners\GiveNewApplicationInstanceToLogManager;

class ProcessInvalidations
{
    public function __construct(
        protected RecallManager $manager,
    ) {}

    public function handle(RequestReceived|TickReceived|TaskReceived $event): void
    {
        (new GiveNewApplicationInstanceToLogManager)->handle($event);

        $this->manager->tryProcessInvalidations();
    }
}
