<?php

declare(strict_types=1);

namespace ContentStudio\Application\Knowledge\Publication;

use ContentStudio\Domain\Knowledge\Enums\KbEntryStatus;

final readonly class KbPrescreenOutcome
{
    /** @param list<string>|null $reasons */
    public function __construct(
        public string $verdict,
        public string $targetStatus,
        public ?string $heldId = null,
        public ?array $reasons = null,
        public bool $unconfigured = false,
    ) {}

    public static function pending(): self
    {
        return new self(
            verdict: 'allow',
            targetStatus: KbEntryStatus::PendingModeration->value,
        );
    }

    /** @param list<string> $reasons */
    public static function reject(array $reasons): self
    {
        return new self(
            verdict: 'reject',
            targetStatus: KbEntryStatus::Draft->value,
            reasons: $reasons,
        );
    }

    public static function hold(?string $heldId, bool $unconfigured = false): self
    {
        return new self(
            verdict: 'hold',
            targetStatus: KbEntryStatus::PendingModeration->value,
            heldId: $heldId,
            unconfigured: $unconfigured,
        );
    }
}
