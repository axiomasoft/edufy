<?php

declare(strict_types=1);

namespace Identity\Presentation\Internal;

use Edufy\Wire\ErrorCode;
use Edufy\Wire\Server\HandlerResult;
use Edufy\Wire\Server\OperationRequest;
use Edufy\Wire\WireException;
use Identity\Contracts\PrivacyReviewAuthority;
use Illuminate\Auth\Access\AuthorizationException;

/** Current granting-role query. The acting owner still validates its own principal before an effect. */
final readonly class PrivacyReviewHandlers
{
    public function __construct(private PrivacyReviewAuthority $authority, private IdentityReadScope $scope) {}

    public function authorize(OperationRequest $request): HandlerResult
    {
        try {
            return $this->scope->run($request, fn (): string => $this->authority->authorize(
                $this->scope->actor($request), $request->payload['platform_only'] ?? false,
            ));
        } catch (AuthorizationException) {
            throw new WireException(ErrorCode::Forbidden);
        }
    }
}
