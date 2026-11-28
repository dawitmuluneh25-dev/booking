<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Domain\ScheduleWorkspace;
use App\Domain\ScheduleWorkspaceFactory;

/**
 * Hands back a workspace that was built by the test.
 *
 * The controller used to take a closure, so a test could pass `static fn () => $workspace` and be
 * done. With the factory typed, the same thing needs a class — and a named one is worth the file:
 * the alternative is an anonymous class repeated in every test that constructs the controller.
 */
final class FixedScheduleWorkspaceFactory implements ScheduleWorkspaceFactory
{
    public function __construct(private readonly ScheduleWorkspace $workspace)
    {
    }

    public function scheduleWorkspace(): ScheduleWorkspace
    {
        return $this->workspace;
    }
}
