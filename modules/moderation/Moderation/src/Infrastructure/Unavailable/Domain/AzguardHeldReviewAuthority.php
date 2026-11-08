<?php

declare(strict_types=1);

namespace Moderation\Infrastructure\Unavailable\Domain;

use Carbon\CarbonImmutable;
use DomainException;
use Edufy\Runtime\CapabilityUnavailable;
use Illuminate\Support\Facades\DB;
use Moderation\Application\Ports\HeldReview\HeldReviewAuthorityPort;
use SensitiveParameter;

/**
 * Default production adapter for external `azguard` H02 held-review human authority.
 * Fails closed until live external `azguard` / Identity authority wiring is attached.
 */
final class AzguardHeldReviewAuthority implements HeldReviewAuthorityPort
{
    public function observeReviewerAuthority(
        #[SensitiveParameter] string $credential,
        string $action,
        array $targetTuple,
        ?CarbonImmutable $at = null,
    ): array {
        if (DB::getFacadeRoot() !== null && DB::transactionLevel() > 0) {
            throw new DomainException('External azguard held-review authority check must not run inside an active SQL transaction.');
        }

        throw new CapabilityUnavailable(
            'moderation.azguard.held_review_authority',
            'azguard',
            'pending:moderation.azguard.held_review_authority',
        );
    }
}
