<?php

declare(strict_types=1);

namespace Government\Presentation\Internal;

use Edufy\Wire\Contracts\ContractCatalog;
use Edufy\Wire\ErrorCode;
use Edufy\Wire\Server\CredentialStore;
use Edufy\Wire\Server\HandlerRegistry;
use Edufy\Wire\Server\InMemoryIdempotencyRegistry;
use Edufy\Wire\Server\OperationRequest;
use Edufy\Wire\Server\WireKernel;
use Edufy\Wire\WireException;
use Government\Application\Vetting\ReviewerActorContext;
use Government\Application\Vetting\ReviewerAdmission;
use SensitiveParameter;

final readonly class ReviewerAdmissionHandlers
{
    public function __construct(private ContractCatalog $catalog, private CredentialStore $credentials, private ReviewerAdmission $admission) {}

    public function kernel(#[SensitiveParameter] ?ReviewerActorContext $context): WireKernel
    {
        $handlers = new HandlerRegistry($this->catalog, 'government');
        $unavailable = static fn () => throw new WireException(ErrorCode::NotImplemented);
        $authorize = function (OperationRequest $request) use ($context): never {
            $this->admission->authorize($request, $context);
            // No registry/result read, Files IO or effect entry until the owning integration exists.
            throw new WireException(ErrorCode::NotImplemented);
        };
        $handlers->bind('government.vetting.approve', $unavailable, $authorize);
        $handlers->bind('government.vetting.approval_status', $authorize);

        return new WireKernel($this->catalog, 'government', $this->credentials, $handlers, new InMemoryIdempotencyRegistry);
    }
}
