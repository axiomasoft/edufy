<?php

declare(strict_types=1);

namespace ContentStudio\Domain\Content\Fsm;

use Closure;
use ContentStudio\Application\Content\Pipeline\ContentModuleGuards;
use ContentStudio\Application\Content\Pipeline\ContentModulePipelineActions;
use ContentStudio\Application\Content\Publication\ModulePublicationActions;
use ContentStudio\Domain\Content\Enums\ContentModuleStatus;
use ContentStudio\Domain\Content\Models\CntModulePrescreenObservation;
use ContentStudio\Domain\Content\Models\CntModulePrescreenRequest;
use ContentStudio\Domain\Content\Models\CntModulePublication;
use ContentStudio\Domain\Content\Models\CntModuleRevisionWithdrawal;
use Edufy\Kernel\StateMachine\NamedTransition;
use Edufy\Kernel\Support\ModelSnapshot;

final readonly class ContentModuleMachine
{
    /**
     * @param  Closure(): self  $resolve
     * @return list<NamedTransition>
     */
    public function transitions(Closure $resolve): array
    {
        $allow = static fn (): bool => true;
        $guards = fn (): ContentModuleGuards => app(ContentModuleGuards::class);
        $actions = fn (): ContentModulePipelineActions => app(ContentModulePipelineActions::class);
        $publication = fn (): ModulePublicationActions => app(ModulePublicationActions::class);
        $snapshot = static fn (array $data): array => ModelSnapshot::assertStringKeys($data);

        $after = static function (string $edge, string $target) use ($actions, $snapshot): callable {
            return function (array $snapshotData, array $payload) use ($edge, $target, $actions, $snapshot): null {
                $actions()->afterTransition(
                    snapshot: $snapshot($snapshotData),
                    payload: $snapshot($payload),
                    edge: $edge,
                    target: $target,
                );

                return null;
            };
        };

        return [
            new NamedTransition(
                name: 'module.withdraw',
                from: [ContentModuleStatus::Published->value],
                to: ContentModuleStatus::Archived->value,
                guard: static fn (array $snapshot, array $payload): bool => self::allowsWithdrawal($snapshot, $payload),
                policy: static fn (?string $actorId): bool => $actorId === null,
                action: static fn (): null => null,
            ),
            new NamedTransition(
                name: 'module.script',
                from: [ContentModuleStatus::Decomposed->value],
                to: ContentModuleStatus::Scripted->value,
                guard: fn (array $snapshotData, array $payload): bool => $guards()->canScript(
                    snapshot: $snapshot($snapshotData),
                    payload: $snapshot($payload),
                ),
                policy: $allow,
                action: $after('module.script', ContentModuleStatus::Scripted->value),
            ),
            new NamedTransition(
                name: 'module.storyboard',
                from: [ContentModuleStatus::Scripted->value],
                to: ContentModuleStatus::Storyboarded->value,
                guard: fn (array $snapshotData, array $payload): bool => $guards()->canStoryboard(
                    snapshot: $snapshot($snapshotData),
                    payload: $snapshot($payload),
                ),
                policy: $allow,
                action: $after('module.storyboard', ContentModuleStatus::Storyboarded->value),
            ),
            new NamedTransition(
                name: 'module.generate',
                from: [ContentModuleStatus::Storyboarded->value],
                to: ContentModuleStatus::Generating->value,
                guard: fn (array $snapshotData, array $payload): bool => $guards()->canGenerate(
                    snapshot: $snapshot($snapshotData),
                    payload: $snapshot($payload),
                ),
                policy: $allow,
                action: $after('module.generate', ContentModuleStatus::Generating->value),
            ),
            new NamedTransition(
                name: 'module.consistency_pass',
                from: [ContentModuleStatus::Generating->value],
                to: ContentModuleStatus::ConsistencyChecked->value,
                guard: fn (array $snapshotData, array $payload): bool => $guards()->canConsistencyPass(
                    snapshot: $snapshot($snapshotData),
                    payload: $snapshot($payload),
                ),
                policy: $allow,
                action: $after('module.consistency_pass', ContentModuleStatus::ConsistencyChecked->value),
            ),
            new NamedTransition(
                name: 'module.assemble',
                from: [ContentModuleStatus::ConsistencyChecked->value],
                to: ContentModuleStatus::Assembled->value,
                guard: fn (array $snapshotData, array $payload): bool => $guards()->canAssemble(
                    snapshot: $snapshot($snapshotData),
                    payload: $snapshot($payload),
                ),
                policy: $allow,
                action: $after('module.assemble', ContentModuleStatus::Assembled->value),
            ),
            new NamedTransition(
                name: 'module.submit_qa',
                from: [ContentModuleStatus::Assembled->value],
                to: ContentModuleStatus::QaPending->value,
                guard: fn (array $snapshotData, array $payload): bool => $guards()->canSubmitQa(
                    snapshot: $snapshot($snapshotData),
                    payload: $snapshot($payload),
                ),
                policy: $allow,
                action: $after('module.submit_qa', ContentModuleStatus::QaPending->value),
            ),
            new NamedTransition(
                name: 'module.publish',
                from: [ContentModuleStatus::QaPending->value],
                to: ContentModuleStatus::Published->value,
                guard: fn (array $snapshotData, array $payload): bool => $guards()->canPublish(
                    snapshot: $snapshot($snapshotData),
                    payload: $snapshot($payload),
                ),
                policy: $allow,
                action: fn (array $snapshotData, array $payload): null => $publication()->preparePublish(
                    snapshot: $snapshot($snapshotData),
                    payload: $snapshot($payload),
                ),
            ),
            new NamedTransition(
                name: 'module.reject',
                from: [ContentModuleStatus::QaPending->value],
                to: ContentModuleStatus::Rejected->value,
                guard: $allow,
                policy: $allow,
                action: $after('module.reject', ContentModuleStatus::Rejected->value),
            ),
            new NamedTransition(
                name: 'module.restart',
                from: [ContentModuleStatus::Rejected->value],
                to: ContentModuleStatus::Decomposed->value,
                guard: $allow,
                policy: $allow,
                action: $after('module.restart', ContentModuleStatus::Decomposed->value),
            ),
            new NamedTransition(
                name: 'module.archive',
                from: [ContentModuleStatus::Published->value],
                to: ContentModuleStatus::Archived->value,
                guard: $allow,
                policy: $allow,
                action: $after('module.archive', ContentModuleStatus::Archived->value),
            ),
        ];
    }

    private static function allowsWithdrawal(array $snapshot, array $payload): bool
    {
        return is_string($payload['withdrawal_id'] ?? null) && is_string($payload['event_id'] ?? null)
            && CntModuleRevisionWithdrawal::query()->whereKey($payload['withdrawal_id'])->where('event_id', $payload['event_id'])
                ->where('effect', 'withdrawn')->whereIn('material_basis_id', CntModulePrescreenRequest::query()->select('material_basis_id')
                ->whereIn('id', CntModulePrescreenObservation::query()->select('request_id')
                    ->whereIn('id', CntModulePublication::query()->select('accepted_id')->where('module_id', $snapshot['id'] ?? null))))->exists();
    }
}
