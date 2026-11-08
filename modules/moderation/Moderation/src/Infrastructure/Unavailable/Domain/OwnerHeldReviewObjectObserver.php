<?php

declare(strict_types=1);

namespace Moderation\Infrastructure\Unavailable\Domain;

use DomainException;
use Edufy\Runtime\CapabilityUnavailable;
use Illuminate\Support\Facades\DB;
use Moderation\Application\Ports\HeldReview\HeldReviewObjectObserverPort;

/**
 * Default production adapter for M4 object-owner current-basis observation.
 * Fails closed until cross-service M4 observation contracts are attached.
 */
final class OwnerHeldReviewObjectObserver implements HeldReviewObjectObserverPort
{
    public function observeCurrentObject(
        string $owner,
        string $objectType,
        string $objectId,
        ?string $schoolId,
    ): array {
        if (DB::getFacadeRoot() !== null && DB::transactionLevel() > 0) {
            throw new DomainException('External object-owner observation must not run inside an active SQL transaction.');
        }

        throw new CapabilityUnavailable(
            'moderation.held_review.object_observer',
            $owner !== '' ? $owner : 'moderation',
            'pending:moderation.held_review.object_observer',
        );
    }
}
