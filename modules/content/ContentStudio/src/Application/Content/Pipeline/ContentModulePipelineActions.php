<?php

declare(strict_types=1);

namespace ContentStudio\Application\Content\Pipeline;

use ContentStudio\Domain\Content\Enums\ContentModuleStatus;
use ContentStudio\Domain\Content\Events\ModuleAssembled;
use ContentStudio\Domain\Content\Events\ModulePublished;
use ContentStudio\Domain\Content\Events\ModuleStatusChanged;

final readonly class ContentModulePipelineActions
{
    public function __construct(private ContentEvents|false|null $events = null) {}

    /**
     * @param  array<string, mixed>  $snapshot
     * @param  array<string, mixed>  $payload
     */
    public function afterTransition(array $snapshot, array $payload, string $edge, string $target): void
    {
        $actorId = is_string($payload['_actor_id'] ?? null) ? $payload['_actor_id'] : null;

        $moduleId = $snapshot['id'] ?? null;
        if (! is_string($moduleId) || $moduleId === '') {
            throw new \LogicException('Content module snapshot requires an identifier.');
        }

        $from = $snapshot['status'] ?? '';
        if ($from instanceof \BackedEnum) {
            $from = $from->value;
        }
        if (! is_string($from)) {
            throw new \LogicException('Content module snapshot requires a string status.');
        }

        \ContentStudio\Infrastructure\Composition\OwnerAdmission::resolve($this->events, \ContentStudio\Application\Content\Pipeline\ContentEvents::class)->publish(
            class: ModuleStatusChanged::class,
            payload: [
                'module_id' => $moduleId,
                'edge' => $edge,
                'from_status' => $from,
                'to_status' => $target,
            ],
            actorId: $actorId,
        );

        if ($edge === 'module.assemble') {
            \ContentStudio\Infrastructure\Composition\OwnerAdmission::resolve($this->events, \ContentStudio\Application\Content\Pipeline\ContentEvents::class)->publish(
                class: ModuleAssembled::class,
                payload: ['module_id' => $moduleId],
                actorId: $actorId,
            );
        }

        if ($edge === 'module.publish' && $target === ContentModuleStatus::Published->value) {
            \ContentStudio\Infrastructure\Composition\OwnerAdmission::resolve($this->events, \ContentStudio\Application\Content\Pipeline\ContentEvents::class)->publish(
                class: ModulePublished::class,
                payload: ['module_id' => $moduleId],
                actorId: $actorId,
            );
        }
    }
}
