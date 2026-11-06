<?php

declare(strict_types=1);

namespace AiCore\Infrastructure\AgenTools;

use AgenToolsPlatform\Core\Common\CanonicalHasher;
use AgenToolsPlatform\Core\Context\ContextAccess;
use AgenToolsPlatform\Core\Context\ContextBlock;
use AgenToolsPlatform\Core\Security\ExecutionContext;
use AiCore\Contracts\MaterialPassageRead;
use AiCore\Contracts\MaterialPassageReader;
use AiCore\Contracts\MaterialPassageStatus;
use Edufy\Runtime\CapabilityUnavailable;

/** One pinned passage, in addition to explicit host policy. Every compiler/reuse check reads its current owner. */
final readonly class ContentPassageAccess implements ContextAccess
{
    public function __construct(
        private ContextAccess $host,
        private MaterialPassageReader $reader,
        private MaterialPassageRead $passage,
        private string $classId,
        private ContentPassageBlock $mapper,
        private CanonicalHasher $hasher,
    ) {}

    public function permits(ExecutionContext $context, ContextBlock $block): bool
    {
        if (! $this->host->permits($context, $block)) {
            return false;
        }
        $p = $this->passage->passage;
        // A source cannot evade its owner check by changing only owner/kind while retaining the KB locator.
        $content = $block->owner->value === 'content' || str_starts_with($block->ref->value, 'kb:')
            || str_starts_with($block->contentRef->value, 'kb:') || ($p !== null && $block->source->value === $p['entry_id']);
        if (! $content) {
            return true; // Other sources still depend solely on the supplied host policy.
        }
        if ($this->passage->status !== MaterialPassageStatus::Available) {
            return false;
        }
        try {
            $expected = $this->mapper->from($this->passage, $context, $this->classId, $block->expiresAt);
        } catch (CapabilityUnavailable) {
            return false; // Mapper rejects actor/subject/acting_as/class/school/purpose mismatches before IO.
        }
        if ($expected === null || $block->manifest() !== $expected->manifest()) {
            return false;
        }
        // No cached positive authority, retry, replacement text or fallback on an unanswered owner query.
        $current = $this->reader->read($context->identity->actorRef->value, $this->classId, $p['topic_id'],
            $p['entry_id'], $p['section_index'], $p['material_revision']);
        if ($current->status !== MaterialPassageStatus::Available) {
            return false;
        }
        $fresh = $current->passage;
        unset($p['observed_at'], $fresh['observed_at']);

        return $this->hasher->hash($context->identity->tenant, 'content-passage-access', $p)->value
            === $this->hasher->hash($context->identity->tenant, 'content-passage-access', $fresh)->value;
    }
}
