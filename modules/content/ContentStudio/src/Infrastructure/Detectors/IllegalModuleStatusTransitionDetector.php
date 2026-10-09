<?php

declare(strict_types=1);

namespace ContentStudio\Infrastructure\Detectors;

use ContentStudio\Domain\Content\Events\ModuleStatusChanged;
use Platform\Domain\Models\DomainEventOutbox;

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
        \ContentStudio\Infrastructure\Composition\OwnerAdmission::require('content.infrastructure.detectors.illegalmodulestatustransitiondetector.violationCount');
        $rows = DomainEventOutbox::query()
            ->where('name', ModuleStatusChanged::name())
            ->get(['payload']);

        $violations = 0;
        foreach ($rows as $row) {
            $payload = $row->payload;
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
