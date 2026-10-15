<?php

declare(strict_types=1);

namespace Identity\Presentation\Internal;

use Edufy\Wire\Server\HandlerResult;
use Edufy\Wire\Server\OperationRequest;
use Identity\Application\Ports\School\CrisisStakeholderReader;

/** Minimal current School facts, never a local reconstruction of membership or legal relationships. */
final readonly class CrisisStakeholderHandlers
{
    public function __construct(private CrisisStakeholderReader $recipients, private IdentityReadScope $scope) {}

    public function recipientUserIds(OperationRequest $request): HandlerResult
    {
        return $this->scope->run($request, fn (): array => $this->recipients->recipientUserIds(
            $request->payload['student_id'], $request->payload['roles'],
        ), true);
    }
}
