<?php

declare(strict_types=1);

namespace Social\Infrastructure\SocKit;

final readonly class EdufySocialActorPolicySnapshot
{
    /** @param list<string> $roles */
    public function __construct(
        public bool $belongsToTargetSchool,
        public bool $belongsToTargetContour,
        public ?string $contourLevel,
        public ?string $requestedScope,
        public array $roles,
    ) {}
}
