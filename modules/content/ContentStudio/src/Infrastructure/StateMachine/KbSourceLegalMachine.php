<?php

declare(strict_types=1);

namespace ContentStudio\Infrastructure\StateMachine;

use ContentStudio\Application\Knowledge\Legal\KbSourceLegalPolicy;
use ContentStudio\Domain\Knowledge\Enums\KbLegalStatus;
use Edufy\Kernel\StateMachine\NamedTransition;
use Edufy\Kernel\Support\ModelSnapshot;

final readonly class KbSourceLegalMachine
{
    /** @return list<NamedTransition> */
    public function transitions(): array
    {
        $policy = fn (): KbSourceLegalPolicy => app(KbSourceLegalPolicy::class);
        $snapshot = static fn (array $data): array => ModelSnapshot::assertStringKeys($data);
        $noop = static fn (array $snapshotData, array $payload): null => null;

        return [
            new NamedTransition(
                name: 'kb_source.submit_for_review',
                from: [KbLegalStatus::Unreviewed->value],
                to: KbLegalStatus::LegalReviewPending->value,
                guard: static fn (): bool => true,
                policy: static fn (?string $actorId, array $snapshotData, array $payload): bool => $policy()->submit(
                    $actorId,
                    $snapshot($snapshotData),
                    $snapshot($payload),
                ),
                action: $noop,
            ),
            new NamedTransition(
                name: 'kb_source.approve',
                from: [KbLegalStatus::LegalReviewPending->value],
                to: KbLegalStatus::Approved->value,
                guard: static fn (): bool => true,
                policy: static fn (?string $actorId, array $snapshotData, array $payload): bool => $policy()->approve(
                    $actorId,
                    $snapshot($snapshotData),
                    $snapshot($payload),
                ),
                action: $noop,
            ),
            new NamedTransition(
                name: 'kb_source.reject',
                from: [KbLegalStatus::LegalReviewPending->value],
                to: KbLegalStatus::Rejected->value,
                guard: static fn (): bool => true,
                policy: static fn (?string $actorId, array $snapshotData, array $payload): bool => $policy()->reject(
                    $actorId,
                    $snapshot($snapshotData),
                    $snapshot($payload),
                ),
                action: $noop,
            ),
            new NamedTransition(
                name: 'kb_source.reopen',
                from: [KbLegalStatus::Approved->value, KbLegalStatus::Rejected->value],
                to: KbLegalStatus::LegalReviewPending->value,
                guard: static fn (): bool => true,
                policy: static fn (?string $actorId, array $snapshotData, array $payload): bool => $policy()->reopen(
                    $actorId,
                    $snapshot($snapshotData),
                    $snapshot($payload),
                ),
                action: $noop,
            ),
        ];
    }
}
