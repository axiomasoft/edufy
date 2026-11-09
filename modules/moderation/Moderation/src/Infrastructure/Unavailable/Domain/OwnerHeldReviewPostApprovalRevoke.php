<?php

declare(strict_types=1);

namespace Moderation\Infrastructure\Unavailable\Domain;

use DomainException;
use Edufy\Runtime\CapabilityUnavailable;
use Illuminate\Support\Facades\DB;
use Moderation\Application\Ports\HeldReview\HeldReviewPostApprovalRevokePort;

/**
 * Default production adapter for M7 post-approval revoke downstream consequence enforcement.
 * Fails closed until owner post-approval withdrawal/recall contracts are attached.
 */
final class OwnerHeldReviewPostApprovalRevoke implements HeldReviewPostApprovalRevokePort
{
    public function enforcePostApprovalRevoke(array $targetTuple, string $decisionId, string $reasonCode): void
    {
        if (DB::getFacadeRoot() !== null && DB::transactionLevel() > 0) {
            throw new DomainException('External post-approval revoke enforcement must not run inside an active SQL transaction.');
        }

        $owner = is_string($targetTuple['owner'] ?? null) && $targetTuple['owner'] !== ''
            ? $targetTuple['owner']
            : 'moderation';

        throw new CapabilityUnavailable(
            'moderation.held_review.post_approval_revoke',
            $owner,
            'pending:moderation.held_review.post_approval_revoke',
        );
    }
}
