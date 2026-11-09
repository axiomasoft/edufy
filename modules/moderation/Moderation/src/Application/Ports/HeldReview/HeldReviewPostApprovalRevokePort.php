<?php

declare(strict_types=1);

namespace Moderation\Application\Ports\HeldReview;

/**
 * Port for M7 post-approval revoke downstream owner consequence enforcement.
 */
interface HeldReviewPostApprovalRevokePort
{
    /**
     * @param  array<string, mixed>  $targetTuple
     */
    public function enforcePostApprovalRevoke(array $targetTuple, string $decisionId, string $reasonCode): void;
}
