<?php

declare(strict_types=1);

namespace Identity\Contracts;

final readonly class OnboardingDecision
{
    public function __construct(
        public string $mode,
        public OnboardingChannel $channel,
        public bool $schoolCreatesChildAccount,
        public bool $invitesParent,
        public bool $requiresParentLink,
    ) {}
}
