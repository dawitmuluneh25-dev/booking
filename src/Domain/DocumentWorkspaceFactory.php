<?php

declare(strict_types=1);

namespace App\Domain;

/**
 * Supplies the document workspace to `DocumentController` at request time.
 *
 * The workspace carries the repository, the access policy and the storage adapter; building it
 * opens nothing, but the controller only needs it on routes that actually touch documents, and the
 * public routes on the same class must not pay for it. Hence a factory rather than a constructor
 * argument, now with a type the analyser can check.
 */
interface DocumentWorkspaceFactory
{
    public function documentWorkspace(): DocumentWorkspace;
}
