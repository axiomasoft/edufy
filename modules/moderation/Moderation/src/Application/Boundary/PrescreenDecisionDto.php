<?php

declare(strict_types=1);

namespace Moderation\Application\Boundary;

use Moderation\Domain\Enums\PrescreenVerdict;

/** Typed view DTO returned by prescreen decision operations. */
final readonly class PrescreenDecisionDto
{
    /** @param list<string> $reasons */
    public function __construct(
        public string $prescreenId,
        public PrescreenVerdict $verdict,
        public string $status,
        public bool $current,
        public int $objectRevision,
        public int $policyVersion,
        public int $revision,
        public ?string $heldId,
        public array $reasons = [],
        public ?string $contentOut = null,
    ) {}

    /** @return array<string, mixed> */
    #[\NoDiscard]
    public function toArray(): array
    {
        $out = [
            'prescreen_id' => $this->prescreenId,
            'verdict' => $this->verdict->value,
            'status' => $this->status,
            'complete' => $this->verdict->isComplete(),
            'current' => $this->current,
            'object_revision' => $this->objectRevision,
            'policy_version' => $this->policyVersion,
            'revision' => $this->revision,
            'held_id' => $this->heldId,
            'reasons' => $this->reasons,
        ];
        if ($this->contentOut !== null) {
            $out['content_out'] = $this->contentOut;
        }

        return $out;
    }
}
