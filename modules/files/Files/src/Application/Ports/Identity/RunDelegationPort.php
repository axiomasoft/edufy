<?php

declare(strict_types=1);

namespace Files\Application\Ports\Identity;

use Edufy\Wire\Client\WireResult;
use SensitiveParameter;

interface RunDelegationPort
{
    /**
     * @param  list<string>  $permissions
     * @param  list<string>  $operations
     */
    public function delegateAsyncRun(
        string $schoolId,
        string $runId,
        #[SensitiveParameter] string $liveSchoolSourceCredential,
        int $ttlSeconds,
        array $permissions,
        array $operations,
    ): WireResult;

    public function revokeDelegation(
        string $schoolId,
        string $delegationId,
        string $runId,
        string $reason,
    ): WireResult;
}
