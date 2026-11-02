<?php

declare(strict_types=1);

namespace Messenger\Infrastructure\Chatom;

use AgenTools\Chatom\Bridge\BridgeKeys;
use AgenTools\Chatom\Data\IncomingInput;
use AgenToolsPlatform\Chatom\OwnerReference;
use AgenToolsPlatform\Chatom\OwnerReferenceProducer;
use AgenToolsPlatform\Core\Common\ContractViolation;
use AgenToolsPlatform\Core\Common\ErrorCode;
use AgenToolsPlatform\Core\Security\ExecutionContext;
use Edufy\Kernel\Tenancy\TenantContext;
use Messenger\Application\Ports\Ai\ArtifactReferenceVisibility;
use Messenger\Application\Ports\Content\ContentReferenceVisibility;

/** Trusted publication selection, scoped to the actual admitted input. IDs never supply grants. */
final readonly class TranscriptOwnerReferenceProducer implements OwnerReferenceProducer
{
    /** @param array<string,list<OwnerReference>> $selections Native private channel ID => owning refs. */
    public function __construct(private TenantContext $tenant, private ContentReferenceVisibility $content,
        private ArtifactReferenceVisibility $artifacts, private array $selections) {}

    public function pin(): string
    {
        $rows = [];
        foreach ($this->selections as $input => $references) {
            $rows[$input] = array_map(static fn (OwnerReference $reference): array => ['source' => $reference->source->toArray(), 'revision' => $reference->revision], $references);
        }
        ksort($rows);

        return 'owner-publications.v1.'.BridgeKeys::hash($rows);
    }

    public function export(ExecutionContext $context, IncomingInput $input): array
    {
        $scope = $this->tenant->key();
        $account = $context->identity->actorRef->value;

        if ($scope->type !== 'school' || $scope->id === null || $context->purpose !== 'chatom.delivery'
            || $context->session->tenant->value !== 'school-'.$scope->id || $input->tenant !== 'school:'.$scope->id
            || $input->space->value !== 'default'
            || $context->session->value !== 'edufy:chatom:channel:'.$input->source->channel
            || $context->identity->subjectRef?->value !== $account) {
            throw new ContractViolation(ErrorCode::AccessDenied);
        }
        $references = OwnerReference::batch($this->selections[$input->source->channel ?? ''] ?? []);
        $knowledge = $artifacts = [];
        foreach ($references as $reference) {
            if ($reference->source->owner === 'knowledge') {
                $knowledge[] = $reference->source->id;
            } elseif ($reference->source->owner === 'artifacts') {
                $artifacts[] = $reference->source->id;
            } else {
                throw new ContractViolation(ErrorCode::PolicyConflict);
            }
        }
        $sections = $knowledge === [] ? [] : $this->content->read($account, $knowledge, 'transcript.export');
        $published = $artifacts === [] ? [] : $this->artifacts->visible($account, $artifacts);
        $this->tenant->assertKey($scope);
        foreach ($references as $reference) {
            $id = $reference->source->id;

            if ($reference->source->owner === 'knowledge') {
                $section = $sections[$id] ?? [];

                if (($section['visible'] ?? false) !== true || $section['revision'] !== $reference->revision
                    || ! is_string($section['passage']) || ! is_string($section['section_hash'])
                    || ! hash_equals($section['section_hash'], 'sha-256:'.hash('sha256', $section['passage']))) {
                    throw new ContractViolation(ErrorCode::AccessDenied);
                }
            } elseif (($published[$id] ?? false) !== true) {
                throw new ContractViolation(ErrorCode::AccessDenied);
            }
        }

        // No owner passage is persisted in the transcript or supplied by model output.
        return $references;
    }
}
