<?php

declare(strict_types=1);

namespace Identity\Contracts;

interface SchoolOnboardingService
{
    public function choosePath(string $schoolId, OnboardingChannel $channel): OnboardingDecision;

    public function linkParent(string $schoolId, string $parentId, string $studentId): OnboardingDecision;
}
