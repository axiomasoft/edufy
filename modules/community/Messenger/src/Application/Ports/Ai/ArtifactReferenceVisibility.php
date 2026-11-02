<?php

declare(strict_types=1);

namespace Messenger\Application\Ports\Ai;

interface ArtifactReferenceVisibility
{
    /**
     * Current owner display grants; no artifact body.
     *
     * @param  list<string>  $artifactIds
     * @return array<string,bool>
     */
    public function visible(string $accountId, array $artifactIds): array;
}
