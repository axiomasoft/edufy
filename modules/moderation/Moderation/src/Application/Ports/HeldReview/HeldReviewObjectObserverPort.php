<?php

declare(strict_types=1);

namespace Moderation\Application\Ports\HeldReview;

/**
 * Port to object-owning services (M4) for observing current object basis `(V, B, H, R, school_id)`
 * outside SQL transactions before mutating held-review verdicts.
 */
interface HeldReviewObjectObserverPort
{
    /**
     * @return array{
     *   owner: string,
     *   object_type: string,
     *   object_id: string,
     *   object_revision: int,
     *   content_hash: string,
     *   school_id: string|null,
     *   awaiting_held_resolution: bool
     * }
     */
    public function observeCurrentObject(
        string $owner,
        string $objectType,
        string $objectId,
        ?string $schoolId,
    ): array;
}
