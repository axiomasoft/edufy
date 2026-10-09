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
        $manifest = \ContentStudio\Infrastructure\Composition\OwnerAdmission::resolve($this->manifestBuilder, \ContentStudio\Application\Content\Manifest\BuildProductionManifest::class)->forModule(moduleId: $moduleId);
        \ContentStudio\Infrastructure\Composition\OwnerAdmission::resolve($this->context, \ContentStudio\Application\Content\Publication\ModulePublicationContext::class)->manifestPayload = $manifest->toArray();
        \ContentStudio\Infrastructure\Composition\OwnerAdmission::resolve($this->context, \ContentStudio\Application\Content\Publication\ModulePublicationContext::class)->report->manifestCapturedAt = $builtAt;

        \ContentStudio\Infrastructure\Composition\OwnerAdmission::resolve($this->pipelineActions, \ContentStudio\Application\Content\Pipeline\ContentModulePipelineActions::class)->afterTransition(
            snapshot: $snapshot,
            payload: $payload,
            edge: 'module.publish',
            target: ContentModuleStatus::Published->value,
        );

        return null;
    }
}
