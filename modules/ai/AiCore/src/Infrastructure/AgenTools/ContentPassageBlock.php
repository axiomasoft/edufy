<?php

declare(strict_types=1);

namespace AiCore\Infrastructure\AgenTools;

use AgenToolsPlatform\Core\Common\CanonicalHasher;
use AgenToolsPlatform\Core\Common\Ref;
use AgenToolsPlatform\Core\Common\UtcInstant;
use AgenToolsPlatform\Core\Context\ContextBlock;
use AgenToolsPlatform\Core\Context\Provenance;
use AgenToolsPlatform\Core\Context\SourceKind;
use AgenToolsPlatform\Core\Security\ExecutionContext;
use AiCore\Contracts\MaterialPassageRead;
use AiCore\Contracts\MaterialPassageStatus;
use DateTimeImmutable;
use DateTimeZone;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Runtime\CapabilityUnavailable;

/** Maps fresh Content evidence; the compiler's current ContextAccess must still authorize disclosure. */
final readonly class ContentPassageBlock
{
    public function __construct(private TenantContext $tenant, private CanonicalHasher $hasher) {}

    public function from(MaterialPassageRead $read, ExecutionContext $context, string $classId, UtcInstant $expires): ?ContextBlock
    {
        $scope = $this->tenant->key();
        if ($scope->type !== 'school' || $scope->id !== $context->identity->tenant->value || $context->purpose !== 'lesson.read') {
            throw $this->denied();
        }
        if ($read->status !== MaterialPassageStatus::Available) {
            return null;
        }
        $p = $read->passage;
        $rights = $p['rights'];
        if ($rights['decision'] !== 'allowed' || $rights['actor_id'] !== $context->identity->actorRef->value
            || $context->identity->actingAs !== null
            || ($context->identity->subjectRef !== null && $context->identity->subjectRef->value !== $rights['actor_id'])
            || $rights['school_id'] !== $scope->id || $rights['class_id'] !== $classId || $rights['purpose'] !== $context->purpose
            || $p['section_hash'] !== 'sha-256:'.hash('sha256', $p['text'])) {
            throw $this->denied();
        }
        $tenant = $context->identity->tenant;
        $locator = 'kb:'.$p['entry_id'].':'.$p['material_revision'].':'.$p['section_index'];

        return new ContextBlock(
            ref: new Ref($tenant, $locator), kind: 'evidence', source: new Ref($tenant, $p['entry_id']),
            sourceVersion: (string) $p['material_revision'], owner: new Ref($tenant, 'content'),
            trust: 'untrusted', classification: 'restricted', purpose: $context->purpose,
            contentRef: new Ref($tenant, $locator), modelView: $p['text'], expiresAt: $expires,
            mandatory: false, priority: 10, hasher: $this->hasher,
            evidenceRefs: [new Ref($tenant, $p['publication_basis_id'])],
            provenance: new Provenance(sourceKind: SourceKind::Retrieval,
                freshAt: new UtcInstant((new DateTimeImmutable($p['observed_at']))->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.u\Z'))),
        );
    }

    private function denied(): CapabilityUnavailable
    {
        return new CapabilityUnavailable('ai.agentools.context', 'ai', 'passage_context_mismatch');
    }
}
