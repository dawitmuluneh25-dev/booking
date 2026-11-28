<?php

declare(strict_types=1);

namespace App\Domain;

/**
 * Supplies the schedule workspace to `ScheduleController` at request time.
 *
 * Same reasoning as `BookingServiceFactory`: the controller used to take `Closure(): ScheduleWorkspace`,
 * a contract that existed only in a docblock and that no analyser could follow. Building the
 * workspace costs a read of the schedule and the resource blocks, so it stays lazy — the method name
 * is the workspace's, not a generic `make()`, because a class may implement several of these
 * factories and `make()` would collide across them.
 */
interface ScheduleWorkspaceFactory
{
    public function scheduleWorkspace(): ScheduleWorkspace;
}
