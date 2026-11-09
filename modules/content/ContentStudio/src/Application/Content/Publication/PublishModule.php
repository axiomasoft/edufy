<?php

declare(strict_types=1);

namespace ContentStudio\Application\Content\Publication;

use ContentStudio\Application\Content\Pipeline\FireContentModuleEdge;
use ContentStudio\Infrastructure\Composition\OwnerAdmission;

final readonly class PublishModule
{
    public function __construct(
        private FireContentModuleEdge|false|null $edges = null,
        private ModulePublicationContext|false|null $context = null,
    ) {}

    /** @param array<string, mixed> $payload */
    public function execute(string $moduleId, ?string $actorId = null, array $payload = []): PublicationReport
    {
        OwnerAdmission::resolve($this->context, ModulePublicationContext::class)->reset();
        $context = OwnerAdmission::resolve($this->context, ModulePublicationContext::class);
        try {
            $context->prepared = app(ModulePublicationBinding::class)->prepare($moduleId);
            $context->scope = $context->prepared['scope'];
            OwnerAdmission::resolve($this->edges, FireContentModuleEdge::class)->execute(
                edge: 'module.publish', moduleId: $moduleId, actorId: $actorId, payload: $payload,
            );

            return $context->report;
        } finally {
            $context->prepared = null;
            $context->scope = null;
            $context->manifestPayload = null;
        }
    }
}
