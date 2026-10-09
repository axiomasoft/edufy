<?php

declare(strict_types=1);

namespace ContentStudio\Application\Content\Publication;

use ContentStudio\Application\Content\Manifest\BuildProductionManifest;
use ContentStudio\Application\Content\Pipeline\ContentModulePipelineActions;
use ContentStudio\Domain\Content\Enums\ContentModuleStatus;
use ContentStudio\Infrastructure\Composition\OwnerAdmission;
use DateTimeImmutable;

final readonly class ModulePublicationActions
{
    public function __construct(
        private BuildProductionManifest|false|null $manifestBuilder = null,
        private ModulePublicationContext|false|null $context = null,
        private ContentModulePipelineActions|false|null $pipelineActions = null,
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
        $manifest = OwnerAdmission::resolve($this->manifestBuilder, BuildProductionManifest::class)->forModule(moduleId: $moduleId);
        OwnerAdmission::resolve($this->context, ModulePublicationContext::class)->manifestPayload = $manifest->toArray();
        OwnerAdmission::resolve($this->context, ModulePublicationContext::class)->report->manifestCapturedAt = $builtAt;

        OwnerAdmission::resolve($this->pipelineActions, ContentModulePipelineActions::class)->afterTransition(
            snapshot: $snapshot,
            payload: $payload,
            edge: 'module.publish',
            target: ContentModuleStatus::Published->value,
        );

        return null;
    }
}
