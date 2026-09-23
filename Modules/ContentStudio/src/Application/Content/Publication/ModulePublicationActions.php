<?php

declare(strict_types=1);

namespace ContentStudio\Application\Content\Publication;

use ContentStudio\Application\Content\Manifest\BuildProductionManifest;
use ContentStudio\Application\Content\Pipeline\ContentModulePipelineActions;
use ContentStudio\Domain\Content\Enums\ContentModuleStatus;
use DateTimeImmutable;

final readonly class ModulePublicationActions
{
    public function __construct(
        private BuildProductionManifest $manifestBuilder,
        private ModulePublicationContext $context,
        private ContentModulePipelineActions $pipelineActions,
    ) {}

    /**
     * @param  array<string, mixed>  $snapshot
     * @param  array<string, mixed>  $payload
     */
    public function preparePublish(array $snapshot, array $payload): null
    {
        $builtAt = new DateTimeImmutable('now', new \DateTimeZone('UTC'));
        $moduleId = $snapshot['id'] ?? null;
        if (! is_string($moduleId) || $moduleId === '') {
            throw new \LogicException('Content module snapshot requires an identifier.');
        }
        $manifest = $this->manifestBuilder->forModule(moduleId: $moduleId);
        $this->context->manifestPayload = $manifest->toArray();
        $this->context->report->manifestCapturedAt = $builtAt;

        $this->pipelineActions->afterTransition(
            snapshot: $snapshot,
            payload: $payload,
            edge: 'module.publish',
            target: ContentModuleStatus::Published->value,
        );

        return null;
    }
}
