<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Domain\DocumentWorkspace;
use App\Domain\DocumentWorkspaceFactory;

/**
 * Hands back a workspace that was built by the test.
 *
 * See `FixedScheduleWorkspaceFactory` for why this is a named class rather than an anonymous one at
 * each call site.
 */
final class FixedDocumentWorkspaceFactory implements DocumentWorkspaceFactory
{
    public function __construct(private readonly DocumentWorkspace $workspace)
    {
    }

    public function documentWorkspace(): DocumentWorkspace
    {
        return $this->workspace;
    }
}
