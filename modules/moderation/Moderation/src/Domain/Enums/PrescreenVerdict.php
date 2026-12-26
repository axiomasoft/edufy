<?php

declare(strict_types=1);

namespace Moderation\Domain\Enums;

/** Canonical synchronous prescreen outcome. */
enum PrescreenVerdict: string
{
    case Allowed = 'allowed';
    case Held = 'held';
    case Rejected = 'rejected';

    #[\NoDiscard]
    public function isComplete(): bool
    {
        return $this !== self::Held;
    }

    #[\NoDiscard]
    public static function fromGateState(string $state): self
    {
        return match ($state) {
            'published' => self::Allowed,
            'rejected' => self::Rejected,
            default => self::Held,
        };
    }
}
