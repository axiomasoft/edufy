<?php

declare(strict_types=1);

namespace ContentStudio\Infrastructure\StateMachine;

use ContentStudio\Application\Knowledge\Publication\KbEntryPublicationActions;
use ContentStudio\Application\Knowledge\Publication\PublicationGuards;
use ContentStudio\Domain\Knowledge\Enums\KbEntryStatus;
use Edufy\Kernel\StateMachine\NamedTransition;
use Edufy\Kernel\Support\ModelSnapshot;

final readonly class KbEntryStatusMachine
{
    /** @return list<NamedTransition> */
    public function transitions(): array
    {
        $actions = fn (): KbEntryPublicationActions => app(KbEntryPublicationActions::class);
        $guards = fn (): PublicationGuards => app(PublicationGuards::class);
        $snapshot = static fn (array $data): array => ModelSnapshot::assertStringKeys($data);

        return [
            new NamedTransition(
                name: 'kb_entry.submit',
                from: [KbEntryStatus::Draft->value],
                to: fn (array $snapshotData, array $payload): string => $actions()->submitTarget(
                    snapshot: $snapshot($snapshotData),
                    payload: $snapshot($payload),
                ),
                guard: fn (array $snapshotData, array $payload): bool => $actions()->runSubmitPrescreen(
                    snapshot: $snapshot($snapshotData),
                    payload: $snapshot($payload),
                ),
                policy: static fn (?string $actorId, array $snapshotData, array $payload): bool => true,
                action: fn (array $snapshotData, array $payload): null => $actions()->submitAction(
                    snapshot: $snapshot($snapshotData),
                    payload: $snapshot($payload),
                ),
            ),
            new NamedTransition(
                name: 'kb_entry.publish',
                from: [KbEntryStatus::PendingModeration->value],
                to: KbEntryStatus::Published->value,
                guard: fn (array $snapshotData, array $payload): bool => $guards()->canPublish(
                    snapshot: $snapshot($snapshotData),
                    payload: $snapshot($payload),
                ),
                policy: static fn (?string $actorId, array $snapshotData, array $payload): bool => true,
                action: fn (array $snapshotData, array $payload): null => $actions()->preparePublish(
                    snapshot: $snapshot($snapshotData),
                    payload: $snapshot($payload),
                ),
            ),
            new NamedTransition(
                name: 'kb_entry.reject',
                from: [KbEntryStatus::PendingModeration->value],
                to: KbEntryStatus::Draft->value,
                guard: static fn (): bool => true,
                policy: static fn (?string $actorId, array $snapshotData, array $payload): bool => true,
                action: static fn (array $snapshotData, array $payload): null => null,
            ),
            new NamedTransition(
                name: 'kb_entry.archive',
                from: [KbEntryStatus::Published->value, KbEntryStatus::Draft->value],
                to: KbEntryStatus::Archived->value,
                guard: static fn (): bool => true,
                policy: static fn (?string $actorId, array $snapshotData, array $payload): bool => true,
                action: fn (array $snapshotData, array $payload): null => $actions()->archiveAction(
                    snapshot: $snapshot($snapshotData),
                    payload: $snapshot($payload),
                ),
            ),
        ];
    }
}
