<?php

declare(strict_types=1);

namespace Moderation\Application\Ports\HeldReview;

use Carbon\CarbonImmutable;
use SensitiveParameter;

/**
 * Port to external authority guard (`azguard` + Identity ephemeral `moderation`-audience credential)
 * for verifying H02 human reviewer principal, current session/grant revisions, and action-specific
 * object/scope authority (`read`, `decide`, `correct`, `revoke`, `decision-status`, `reconcile`)
 * outside SQL transactions.
 */
interface HeldReviewAuthorityPort
{
    /**
     * @param  array{
     *   owner: string,
     *   object_type: string,
     *   object_id: string,
     *   object_revision: int,
     *   content_hash: string,
     *   prescreen_id: string,
     *   held_id: string,
     *   case_id: string|null,
     *   school_id: string|null,
     *   policy_version: int,
     *   verdict_revision: int
     * }  $targetTuple
     * @return array{
     *   actor_id: string,
     *   authority_issuer: string,
     *   authority_policy_version: string,
     *   authority_grant_version: string,
     *   authority_assignment_ref: string|null,
     *   authority_receipt_ref: string,
     *   observed_at: CarbonImmutable,
     *   expires_at: CarbonImmutable
     * }
     */
    public function observeReviewerAuthority(
        #[SensitiveParameter] string $credential,
        string $action,
        array $targetTuple,
        ?CarbonImmutable $at = null,
    ): array;
}
