<?php

declare(strict_types=1);

namespace ContentStudio\Application\Content\Publication;

use ContentStudio\Application\Content\Pipeline\FireContentModuleEdge;
use Edufy\Runtime\Composition\RuntimeOwnerAdmission;

final readonly class PublishModule
{
    public function __construct(
        private FireContentModuleEdge|false|null $edges = null,
        private ModulePublicationContext|false|null $context = null,
    ) {}

    /** @param array<string, mixed> $payload */
    public function execute(string $moduleId, ?string $actorId = null, array $payload = []): PublicationReport
    {
        RuntimeOwnerAdmission::resolveCollaborator($this->context, ModulePublicationContext::class)->reset();
        $context = RuntimeOwnerAdmission::resolveCollaborator($this->context, ModulePublicationContext::class);
        try {
            $context->prepared = app(ModulePublicationBinding::class)->prepare($moduleId);
            $context->scope = $context->prepared['scope'];
            RuntimeOwnerAdmission::resolveCollaborator($this->edges, FireContentModuleEdge::class)->execute(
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
