<?php

declare(strict_types=1);

namespace Showcase\Contracts;

interface PublicSchoolCardOwnerPort
{
    /**
     * @param  array<string, mixed>  $extraPayload
     * @return array<string, mixed>
     */
    public function read(
        string $schoolId,
        string $publicRef,
        int $expectedRevision,
        string $operationId,
        string $caller = 'public',
        array $extraPayload = [],
    ): array;

    /**
     * @return array<string, mixed>
     */
    public function snapshot(
        string $schoolId,
        ?string $cursor = null,
        int $limit = 100,
        string $caller = 'public',
    ): array;

    /**
     * @return array<string, mixed>
     */
    public function changes(
        string $schoolId,
        string $generation,
        int $afterRevision,
        ?string $cursor = null,
        int $limit = 100,
        string $caller = 'public',
    ): array;
}
