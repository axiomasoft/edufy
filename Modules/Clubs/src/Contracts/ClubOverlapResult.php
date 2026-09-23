<?php

declare(strict_types=1);

namespace Clubs\Contracts;

final readonly class ClubOverlapResult
{
    /** @param list<array{student_id:string,class_subject_id:string,session_id:?string,starts_at:\DateTimeImmutable,ends_at:\DateTimeImmutable}> $lessons */
    public function __construct(
        public string $mode,
        public string $outcome,
        public ?string $reason = null,
        public array $lessons = [],
    ) {}

    public function blocksWrite(): bool
    {
        return $this->mode === 'enforce' && in_array($this->outcome, ['conflict', 'unavailable'], true);
    }
}
