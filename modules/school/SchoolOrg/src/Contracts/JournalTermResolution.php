<?php

declare(strict_types=1);

namespace SchoolOrg\Contracts;

final readonly class JournalTermResolution
{
    /** @param list<JournalTermData> $terms */
    public function __construct(public array $terms) {}

    public function isUnambiguous(): bool
    {
        return count($this->terms) === 1;
    }

    public function term(): ?JournalTermData
    {
        return $this->isUnambiguous() ? $this->terms[0] : null;
    }
}
