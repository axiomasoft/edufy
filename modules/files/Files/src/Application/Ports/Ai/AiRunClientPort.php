<?php

declare(strict_types=1);

namespace Files\Application\Ports\Ai;

use Edufy\Wire\Client\WireResult;
use SensitiveParameter;

interface AiRunClientPort
{
    /**
     * @param  array<string, mixed>  $payload
     */
    public function requestRun(
        string $schoolId,
        string $operationId,
        array $payload,
        #[SensitiveParameter] string $actorCredential,
        string $reason,
    ): WireResult;

    public function readRunEvents(
        string $schoolId,
        string $taskId,
        string $runId,
        int $afterSeq,
        ?string $cursor,
        int $limit,
        #[SensitiveParameter] string $actorCredential,
    ): WireResult;
}
