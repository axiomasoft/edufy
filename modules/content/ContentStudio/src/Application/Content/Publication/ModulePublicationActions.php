<?php

declare(strict_types=1);

namespace ContentStudio\Application\Content\Publication;

use ContentStudio\Application\Content\Pipeline\ContentModulePipelineActions;
use ContentStudio\Domain\Content\Enums\ContentModuleStatus;
use ContentStudio\Domain\Content\Models\CntModulePrescreenObservation;
use ContentStudio\Domain\Content\Models\CntModulePublication;
use DateTimeImmutable;
use Edufy\Kernel\Audit\AuditPort;
use Edufy\Kernel\Audit\AuditRecord;
use Edufy\Runtime\Composition\RuntimeOwnerAdmission;

final readonly class ModulePublicationActions
{
    public function __construct(
        private ModulePublicationContext|false|null $context = null,
        private ContentModulePipelineActions|false|null $pipelineActions = null,
    ) {}

    /**
     * @param  array<string, mixed>  $snapshot
     * @param  array<string, mixed>  $payload
     */
    public function preparePublish(array $snapshot, array $payload): null
    {
        $moduleId = $snapshot['id'] ?? null;
        if (! is_string($moduleId) || $moduleId === '') {
            throw new \LogicException('Content module snapshot requires an identifier.');
        }
        $context = RuntimeOwnerAdmission::resolveCollaborator($this->context, ModulePublicationContext::class);
        $prepared = $context->prepared ?? throw new \LogicException('Module publication requires prepared prescreen custody.');
        $request = app(ModulePublicationBinding::class)->accept($moduleId, $prepared);
        $basis = $request->materialBasis;
        $accepted = CntModulePrescreenObservation::query()->where('request_id', $request->id)->where('kind', 'accepted')->orderByDesc('sequence')->firstOrFail();
        CntModulePublication::query()->updateOrCreate(['module_id' => $moduleId], ['accepted_id' => $accepted->id, 'school_id' => $request->school_id]);
        $context->manifestPayload = $basis->material['module']['production_manifest'];
        $context->report->manifestCapturedAt = new DateTimeImmutable($context->manifestPayload['built_at']);
        app(AuditPort::class)->write(new AuditRecord(
            action: 'content.module.publication_bound', actorId: $payload['_actor_id'] ?? null, schoolId: $request->school_id,
            objectType: 'cnt_module', objectId: $moduleId, payload: [
                'request_id' => $request->id, 'material_basis_id' => $basis->id, 'object_revision' => $basis->material_revision,
                'material_hash' => $basis->content_hash, 'policy_hash' => $basis->policy_hash,
                'content_hash' => $request->request['content_hash'], 'qa_id' => $request->qa_id,
                'verdict_id' => $prepared['result']['prescreen_id'], 'policy_version' => $prepared['result']['policy_version'],
                'verdict_revision' => $prepared['result']['revision'], 'response_id' => $prepared['response_id'], 'status_id' => $prepared['status_id'],
            ],
        ));

        RuntimeOwnerAdmission::resolveCollaborator($this->pipelineActions, ContentModulePipelineActions::class)->afterTransition(
            snapshot: $snapshot,
            payload: $payload,
            edge: 'module.publish',
            target: ContentModuleStatus::Published->value,
        );

        return null;
    }
}
