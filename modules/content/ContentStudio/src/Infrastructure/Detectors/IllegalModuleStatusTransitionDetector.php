<?php

declare(strict_types=1);

namespace ContentStudio\Infrastructure\Detectors;

use ContentStudio\Application\Ports\Platform\EventOutboxReader;
use ContentStudio\Domain\Content\Events\ModuleStatusChanged;
use ContentStudio\Infrastructure\Composition\OwnerAdmission;

/** Invariant 66 — audit tail for module status transitions outside FSM topology. */
final readonly class IllegalModuleStatusTransitionDetector
{
    /** @var array<string, list<string>> */
    private const array ALLOWED = [
        'decomposed' => ['scripted'],
        'scripted' => ['storyboarded'],
        'storyboarded' => ['generating'],
        'generating' => ['consistency_checked'],
        'consistency_checked' => ['assembled'],
        'assembled' => ['qa_pending'],
        'qa_pending' => ['published', 'rejected'],
        'rejected' => ['decomposed'],
        'published' => ['archived'],
    ];

    public function isIllegalTransition(string $fromStatus, string $toStatus): bool
    {
        $allowed = self::ALLOWED[$fromStatus] ?? [];

        return ! in_array($toStatus, $allowed, true);
    }

    public function violationCount(): int
    {
        OwnerAdmission::require('content.infrastructure.detectors.illegalmodulestatustransitiondetector.violationCount');
        $violations = 0;
        foreach (app(EventOutboxReader::class)->payloadsByName(ModuleStatusChanged::name()) as $payload) {
            $fromValue = $payload['from_status'] ?? null;
            $toValue = $payload['to_status'] ?? null;
            if (! is_string($fromValue) || ! is_string($toValue)) {
                continue;
            }
            if ($this->isIllegalTransition(fromStatus: $fromValue, toStatus: $toValue)) {
                $violations++;
            }
        }

        return $violations;
    }
}
