<?php

declare(strict_types=1);

namespace AiCore\Infrastructure\AgenTools;

use AgenToolsPlatform\Core\Common\Ref;
use AgenToolsPlatform\Core\Common\SessionId;
use AgenToolsPlatform\Core\Context\ContextAccess;
use AgenToolsPlatform\Core\Context\ContextBlock;
use AgenToolsPlatform\Core\Security\ExecutionContext;
use AgenToolsPlatform\Core\Security\HostAuthorization;
use AgenToolsPlatform\Core\Security\HostIdentity;
use AiCore\Application\ChatTranscript\TranscriptAuthority;
use DomainException;

/** Reauthorize the transcript subject before ContentPassageAccess rechecks the pinned passage. */
final readonly class TranscriptLessonAccess implements ContextAccess, HostAuthorization
{
    public function __construct(
        private TranscriptAuthority $authority,
        private string $channel,
        private string $learner,
        private string $consent,
    ) {}

    public function authorize(SessionId $session, string $purpose): HostIdentity
    {
        if ($purpose !== 'lesson.read' || $session->value !== 'edufy:chatom:channel:'.$this->channel) {
            throw new DomainException('TEXT_ACTOR_MISMATCH');
        }
        $tenant = $session->tenant;
        $facts = $this->authority->current($this->channel, $this->learner, 'chatom.display', null);
        if ($facts['tenant'] !== 'school:'.$tenant->value || $facts['session_ref'] !== $session->value
            || $facts['subject_ref'] !== $this->learner || $facts['consent_ref'] !== $this->consent) {
            throw new DomainException('TEXT_ACTOR_MISMATCH');
        }

        return new HostIdentity($tenant, new Ref($tenant, $this->learner), null,
            new Ref($tenant, $facts['authorization_ref']), $facts['policy_revision'],
            consentRef: new Ref($tenant, $this->consent));
    }

    public function permits(ExecutionContext $context, ContextBlock $block): bool
    {
        $context->assertCurrent($this);

        return $block->owner->value === 'content' && $block->kind === 'evidence'
            && $block->purpose === $context->purpose && $block->source->tenant->value === $context->identity->tenant->value;
    }
}
