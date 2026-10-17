<?php

declare(strict_types=1);

namespace ContentStudio\Application\Ports\Moderation;

/** Content's consumer of the frozen Moderation request/status operations. */
interface PublicationPrescreen
{
    /** @param array<string, mixed> $request
     * @return array<string, mixed>
     */
    public function request(array $request, string $operationId): array;

    /** @return array<string, mixed> Metadata only; never sufficient to establish request custody. */
    public function status(string $prescreenId, ?string $schoolId): array;
}
