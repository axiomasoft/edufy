<?php

declare(strict_types=1);

namespace Billing\Contracts\Segments;

final readonly class ActorSegmentRequest
{
    public function __construct(
        public string $actorId,
        public ServiceContext $serviceContext,
        public ?string $schoolId = null,
        public ?string $studentId = null,
        public ?string $ministryId = null,
        public ?string $regionId = null,
        public ?string $networkId = null,
    ) {
        foreach ([$actorId, $schoolId, $studentId, $ministryId, $regionId, $networkId] as $id) {
            if ($id !== null) {
                CanonicalRef::assertUuid($id);
            }
        }
    }
}
